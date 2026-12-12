<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Workspace;

use Vaulter\Ai\Core\Contracts\EstimateSource;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\EstimateEvidence;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\RunAuthority;

/** Host entry point for a scoped, human-reviewed estimate comparison. Never executes a write. */
final readonly class EstimateComment
{
    private const string COMMAND = 'text.add_comment@1';

    public function __construct(
        private Office $office,
        private ResourceDirectory $directory,
        private HostPolicy $policy,
        private RunAuthority $authority,
        private ?EstimateSource $source = null,
    ) {}

    /**
     * @param  list<string>  $rowIds
     */
    public function prepare(
        CallContext $context,
        string $documentId,
        string $blockId,
        string $resourceId,
        string $sheetId,
        string $tableId,
        array $rowIds,
        string $changedRowId,
        string $quantityColumnId,
        string $priceColumnId,
        string $beforeRevisionId,
        string $revisionId,
    ): OfficeResponse {
        $resource = $this->directory->findAccessible($context, $documentId, 'comment');
        if ($resource === null || ! $this->policy->allowsCommand($context, $resource, self::COMMAND)) {
            throw OfficeException::resourceUnavailable();
        }
        if ($this->source === null || $this->policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent('Estimate review requires Sheets checkpoints and human approval.');
        }
        $mandate = $this->authority->current($context);
        if ($mandate !== null && (! isset($mandate->sources[$resourceId]) || ! in_array(self::COMMAND, $mandate->commands($documentId), true))) {
            throw OfficeException::resourceUnavailable();
        }
        $block = $this->office->handle($context, new OfficeRequest(1, OfficeOperation::Read, (object) [
            'resource_id' => $documentId, 'selector' => (object) ['kind' => 'text_block', 'block_id' => $blockId],
        ]));
        if (! $block->ok) {
            return $block;
        }

        // Each checkpoint is a distinct source read under the delegated call budget.
        foreach ([$beforeRevisionId, $revisionId] as $revision) {
            $this->authority->authorize($context, new OfficeRequest(1, OfficeOperation::Read, (object) [
                'resource_id' => $resourceId, 'revision_id' => $revision,
            ]));
        }
        $evidence = $this->source->compare($context, [
            'resource_id' => $resourceId, 'sheet_id' => $sheetId, 'table_id' => $tableId,
            'row_ids' => $rowIds, 'row_id' => $changedRowId, 'column_id' => $priceColumnId,
            'quantity_column_id' => $quantityColumnId, 'before_revision_id' => $beforeRevisionId, 'revision_id' => $revisionId,
        ]);
        $trusted = new CallContext(
            $context->tenantId, $context->projectScope, $context->effectiveSubject, $context->profile,
            $context->policyRevision, $context->driveId, $context->actor,
            [EstimateEvidence::class => $evidence] + $context->attributes,
        );
        $citation = $evidence->wireCitation();
        $citation['revision_marker'] = (object) $citation['revision_marker'];

        return $this->office->handle($trusted, new OfficeRequest(1, OfficeOperation::Prepare, (object) [
            'resource_id' => $documentId, 'command' => self::COMMAND, 'read_token' => $block->result?->read_token,
            'arguments' => (object) ['block_id' => $blockId, 'body' => $evidence->body, 'citation' => (object) $citation],
        ]));
    }
}
