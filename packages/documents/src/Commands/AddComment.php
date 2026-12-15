<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Commands;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;
use JsonException;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\OfficeCommand;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\CommandDescriptor;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\EstimateEvidence;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Host\TextDocumentAccess;
use Vaulter\Ai\Documents\Projection\RichTextBlockExtractor;
use Vaulter\Ai\Documents\Writing\TextReplacement;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Rules\CommentAnchorBounds;
use Vaulter\Support\Identity;

/**
 * Prepares anchored comment additions (`text.add_comment@1`) with optional cross-resource sheet or block citations.
 */
final readonly class AddComment implements OfficeCommand
{
    public const string COMMAND = 'text.add_comment@1';

    private const int MAX_BODY_BYTES = 8192;

    private const int MAX_EXCERPT_BYTES = 2048;

    private const int MAX_ID_BYTES = 255;

    private const int MAX_DISPLAY_VALUE_BYTES = 512;

    /** @var list<string> */
    private const array ALLOWED_KEYS = ['block_id', 'body', 'parent_id', 'excerpt', 'citation'];

    public function __construct(
        private TextDocumentAccess $access,
        private ResourceDirectory $directory,
        private OfficeRegistry $registry,
        private HostPolicy $policy,
        private Clock $clock,
        private Config $config,
    ) {}

    public function descriptor(): CommandDescriptor
    {
        return new CommandDescriptor(
            command: self::COMMAND,
            name: 'text.add_comment',
            version: 1,
            resourceType: ResourceType::Text,
            effect: 'single_resource_write',
            inputSchema: (object) [
                'type' => 'object',
                'required' => ['block_id', 'body'],
                'properties' => (object) [
                    'block_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'body' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_BODY_BYTES],
                    'parent_id' => (object) ['type' => 'string', 'minLength' => 1],
                    'excerpt' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_EXCERPT_BYTES],
                    'citation' => (object) ['type' => 'object'],
                ],
                'additionalProperties' => false,
            ],
            verification: 'comment_persisted',
            requiredPermission: 'comment',
        );
    }

    public function prepare(
        CallContext $context,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        stdClass $arguments,
    ): PreparedPlan {
        foreach (array_keys(get_object_vars($arguments)) as $key) {
            if (! in_array($key, self::ALLOWED_KEYS, true)) {
                throw OfficeException::invalidInput('Unexpected comment argument key.');
            }
        }

        $blockId = $this->requireUtf8String($arguments->block_id ?? null, self::MAX_ID_BYTES, 'block_id');
        $body = $this->requireUtf8String($arguments->body ?? null, self::MAX_BODY_BYTES, 'body');
        $parentId = property_exists($arguments, 'parent_id') && $arguments->parent_id !== null
            ? $this->requireUtf8String($arguments->parent_id, self::MAX_ID_BYTES, 'parent_id')
            : null;
        $excerpt = property_exists($arguments, 'excerpt') && $arguments->excerpt !== null
            ? $this->requireUtf8String($arguments->excerpt, self::MAX_EXCERPT_BYTES, 'excerpt')
            : null;
        $citation = property_exists($arguments, 'citation') && $arguments->citation !== null
            ? $this->parseCitation($context, $arguments->citation)
            : null;

        $validBlockToken = $token->completeScope && $token->selectorKind === 'text_block'
            && ($token->dependencies['block_id'] ?? null) === $blockId;
        $validOutlineToken = $token->completeScope && $token->selectorKind === 'text_outline'
            && ($token->dependencies['query'] ?? null) === null;
        if (! $validBlockToken && ! $validOutlineToken) {
            throw OfficeException::preconditionFailed('Read the target block or complete outline first.');
        }

        $estimate = $context->attributes[EstimateEvidence::class] ?? null;
        if ($estimate instanceof EstimateEvidence) {
            if (! $validBlockToken || $parentId !== null || $estimate->body !== $body || $estimate->wireCitation() !== $citation
                || $this->policy->profile($context)->approval !== ApprovalMode::Human) {
                throw OfficeException::scopeChanged();
            }
            $citation = $estimate->citation;
        }

        $meta = $this->access->metadata($context, $resource);
        $snapshot = $this->access->content($context, $resource);
        if ($meta->generation !== $token->marker->generation) {
            throw OfficeException::generationChanged();
        }
        if ((string) $meta->schemaVersion !== $token->schemaRevision) {
            throw OfficeException::schemaChanged();
        }
        if ($snapshot->type !== 'vaulter/rich-text' || ! $snapshot->content instanceof TipTapContent) {
            throw OfficeException::unsupportedContent();
        }
        $marker = $this->access->commentMarker($context, $resource, $meta);
        if ($snapshot->epoch !== $meta->generation || $snapshot->stateVersion !== $meta->stateVersion
            || $marker->position < $token->marker->position) {
            throw OfficeException::projectionPending();
        }

        if ($estimate instanceof EstimateEvidence && ! $marker->equals($token->marker)) {
            throw OfficeException::scopeChanged();
        }

        $owner = $this->registry->ownerFor(self::COMMAND, $meta->writeMode) ?? throw OfficeException::unsupportedContent();
        $docArray = $snapshot->content->toArray();

        $protection = ContentProtectionPolicy::resolve($context, $resource);
        if (! $protection->isEmpty()) {
            $found = RichTextBlockExtractor::findBlockWithAncestors($docArray, $blockId);
            if ($found !== null && $protection->modeForPath([...$found['ancestors'], $found['rawBlock']]) === 'hidden') {
                throw OfficeException::resourceUnavailable();
            }
        }

        [, $block] = TextReplacement::find($docArray, $blockId);
        $sectionPath = $this->sectionPathFor($docArray, $blockId);

        $anchorBase = array_filter([
            'block_id' => $blockId,
            'excerpt' => $excerpt,
            'citation' => $citation,
        ], static fn (mixed $v): bool => $v !== null);

        try {
            $encodedBase = json_encode($anchorBase, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw OfficeException::invalidInput('Comment anchor must be valid JSON.');
        }
        $anchorDigest = hash('sha256', $encodedBase);

        $anchorCandidate = $anchorBase + [
            'command_id' => str_repeat('a', 64),
            'anchor_digest' => $anchorDigest,
        ];
        if (CommentAnchorBounds::error($anchorCandidate) !== null) {
            throw OfficeException::invalidInput('Comment anchor exceeds bounds.');
        }

        $ttl = $this->config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $this->clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: self::COMMAND,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: $this->policy->profile($context)->approval,
            summary: $estimate instanceof EstimateEvidence
                ? "Review estimate on {$blockId} [{$anchorDigest}]"
                : ($citation !== null ? "Add comment with citation on {$blockId}" : "Add comment on {$blockId}"),
            targets: [$blockId],
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: [
                'document_id' => Identity::key($meta->documentId) ?? $meta->documentId,
                'type' => $snapshot->type,
                'schema' => $meta->schemaVersion,
                'write_mode' => $meta->writeMode,
                'block_id' => $blockId,
                'block_identity' => TextReplacement::identity($block),
                'section_path' => $sectionPath,
                'body' => $body,
                'parent_id' => $parentId,
                'excerpt' => $excerpt,
                'citation' => $citation,
                'anchor_digest' => $anchorDigest,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseCitation(CallContext $context, mixed $raw): array
    {
        if (! $raw instanceof stdClass) {
            throw OfficeException::invalidInput('citation must be an object.');
        }
        $vars = get_object_vars($raw);
        $kind = $vars['kind'] ?? null;
        if (! is_string($kind)) {
            throw OfficeException::invalidInput('citation.kind must be a string.');
        }

        if ($kind === 'sheet_ref') {
            $allowed = ['kind', 'resource_id', 'sheet_id', 'table_id', 'row_id', 'column_id', 'revision_marker', 'display_value'];
            foreach (array_keys($vars) as $key) {
                if (! in_array($key, $allowed, true)) {
                    throw OfficeException::invalidInput('Unexpected sheet_ref citation key.');
                }
            }
            $resourceId = $this->requireUtf8String($vars['resource_id'] ?? null, self::MAX_ID_BYTES, 'citation.resource_id');
            $sheetId = $this->requireUtf8String($vars['sheet_id'] ?? null, self::MAX_ID_BYTES, 'citation.sheet_id');
            $tableId = $this->requireUtf8String($vars['table_id'] ?? null, self::MAX_ID_BYTES, 'citation.table_id');
            $rowId = $this->requireUtf8String($vars['row_id'] ?? null, self::MAX_ID_BYTES, 'citation.row_id');
            $columnId = $this->requireUtf8String($vars['column_id'] ?? null, self::MAX_ID_BYTES, 'citation.column_id');
            $marker = $this->parseMarker($vars['revision_marker'] ?? null, required: true);
            $displayValue = array_key_exists('display_value', $vars) && $vars['display_value'] !== null
                ? $this->requireUtf8String($vars['display_value'], self::MAX_DISPLAY_VALUE_BYTES, 'citation.display_value', allowEmpty: true)
                : null;

            $cited = $this->directory->findAccessible($context, $resourceId, 'view');
            if ($cited === null || $cited->resourceType !== ResourceType::Sheet) {
                throw OfficeException::resourceUnavailable();
            }

            $out = [
                'kind' => 'sheet_ref',
                'resource_id' => $resourceId,
                'sheet_id' => $sheetId,
                'table_id' => $tableId,
                'row_id' => $rowId,
                'column_id' => $columnId,
                'revision_marker' => $marker,
            ];
            if ($displayValue !== null) {
                $out['display_value'] = $displayValue;
            }

            return $out;
        }

        if ($kind === 'document_block') {
            $allowed = ['kind', 'resource_id', 'block_id', 'revision_marker'];
            foreach (array_keys($vars) as $key) {
                if (! in_array($key, $allowed, true)) {
                    throw OfficeException::invalidInput('Unexpected document_block citation key.');
                }
            }
            $resourceId = $this->requireUtf8String($vars['resource_id'] ?? null, self::MAX_ID_BYTES, 'citation.resource_id');
            $citBlockId = $this->requireUtf8String($vars['block_id'] ?? null, self::MAX_ID_BYTES, 'citation.block_id');
            $marker = array_key_exists('revision_marker', $vars) && $vars['revision_marker'] !== null
                ? $this->parseMarker($vars['revision_marker'], required: true)
                : null;

            $cited = $this->directory->findAccessible($context, $resourceId, 'view');
            if ($cited === null || $cited->resourceType !== ResourceType::Text) {
                throw OfficeException::resourceUnavailable();
            }

            $out = [
                'kind' => 'document_block',
                'resource_id' => $resourceId,
                'block_id' => $citBlockId,
            ];
            if ($marker !== null) {
                $out['revision_marker'] = $marker;
            }

            return $out;
        }

        throw OfficeException::invalidInput('Unsupported citation.kind.');
    }

    /**
     * @return array{generation: int, position: int}|null
     */
    private function parseMarker(mixed $raw, bool $required): ?array
    {
        if ($raw === null && ! $required) {
            return null;
        }
        if (! $raw instanceof stdClass) {
            throw OfficeException::invalidInput('revision_marker must be an object.');
        }
        $vars = get_object_vars($raw);
        foreach (array_keys($vars) as $key) {
            if (! in_array($key, ['generation', 'position'], true)) {
                throw OfficeException::invalidInput('Unexpected revision_marker key.');
            }
        }
        $gen = $vars['generation'] ?? null;
        $pos = $vars['position'] ?? null;
        if (! is_int($gen) || $gen < 0 || ! is_int($pos) || $pos < 0) {
            throw OfficeException::invalidInput('revision_marker generation and position must be non-negative integers.');
        }

        return ['generation' => $gen, 'position' => $pos];
    }

    private function requireUtf8String(mixed $value, int $maxBytes, string $field, bool $allowEmpty = false): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || strlen($value) > $maxBytes) {
            throw OfficeException::invalidInput("{$field} must be valid UTF-8 within {$maxBytes} bytes.");
        }
        if (! $allowEmpty && $value === '') {
            throw OfficeException::invalidInput("{$field} must not be empty.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $docArray
     * @return list<string>
     */
    private function sectionPathFor(array $docArray, string $blockId): array
    {
        foreach ((new RichTextBlockExtractor)->extract($docArray) as $extracted) {
            if ($extracted->blockId === $blockId) {
                return $extracted->headingPath;
            }
        }

        return [];
    }
}
