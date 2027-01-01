<?php

declare(strict_types=1);

namespace Vaulter\Ai\LaravelAi;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;

/**
 * Shared typed JSON Schema definitions for the seven Office SDK v1 operations.
 */
final class OfficeToolSchema
{
    /** @var list<string> */
    private const array ALL_SELECTORS = [
        'text_outline',
        'text_block',
        'sheet_catalog',
        'sheet_table',
        'sheet_range',
        'pdf_page',
        'html_section',
        'slides_outline',
        'slide_detail',
        'slide_notes',
        'board_outline',
        'board_frame',
        'mail_folder_list',
        'mail_thread',
        'mail_message',
        'cloud_folder_tree',
        'cloud_node_meta',
    ];

    /**
     * @param  list<string>|null  $commands
     * @param  list<string>|null  $resourceTypes
     * @param  list<string>|null  $selectors
     * @return array<string, Type>
     */
    public static function forOperation(
        OfficeOperation $operation,
        JsonSchema $schema,
        ?ContentProtectionPolicy $protection = null,
        string $modelToolSchema = 'native',
        ?array $commands = null,
        ?array $resourceTypes = null,
        ?array $selectors = null,
    ): array {
        $comments = $operation === OfficeOperation::Prepare
            && ($commands === null || in_array('text.add_comment@1', $commands, true));
        $commentOnly = $commands === ['text.add_comment@1'];
        $commentHint = $comments ? ' For text.add_comment@1 supply arguments.block_id and arguments.body.' : '';
        if ($modelToolSchema === 'json-string' && in_array($operation, [OfficeOperation::Read, OfficeOperation::Prepare], true)) {
            return [
                'input_json' => $schema->string()
                    ->description('One JSON object matching the Office input schema for this operation.'.$commentHint)
                    ->required(),
            ];
        }

        $allowedResourceTypes = $resourceTypes !== null && $resourceTypes !== []
            ? array_values(array_unique($resourceTypes))
            : array_map(static fn (ResourceType $type): string => $type->value, ResourceType::cases());

        $allowedSelectors = $selectors !== null && $selectors !== []
            ? array_values(array_unique($selectors))
            : self::ALL_SELECTORS;

        $policy = $protection ?? ContentProtectionPolicy::resolve(null, null);
        $fields = match ($operation) {
            OfficeOperation::Search => [
                'query' => $schema->string()->description('Search query string.')->required(),
                'resource_type' => $schema->string()->enum($allowedResourceTypes)->description('Optional resource type filter.'),
                'limit' => $schema->integer()->min(1)->description('Maximum number of items per page.'),
                'cursor' => $schema->string()->description('Opaque pagination cursor from a previous search page.'),
            ],
            OfficeOperation::Read => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'selector' => $schema->object([
                    'kind' => $schema->string()->enum($allowedSelectors)->required(),
                    'query' => $schema->string(),
                    'block_id' => $schema->string()->min(1),
                    'sheet_id' => $schema->string()->min(1),
                    'table_id' => $schema->string()->min(1),
                    'range' => $schema->string()->min(2),
                    'fields' => $schema->array()->items($schema->string()->min(1)),
                    'columns' => $schema->array()->items($schema->string()->min(1)),
                    'row_ids' => $schema->array()->items($schema->string()->min(1)),
                    'page' => $schema->integer()->min(1),
                    'section_id' => $schema->string()->min(1),
                    'revision_id' => $schema->string()->min(1),
                    'selection_id' => $schema->string()->min(1),
                    'byte_start' => $schema->integer()->min(0),
                    'byte_end' => $schema->integer()->min(0),
                    'slide_id' => $schema->string()->min(1),
                    'frame_id' => $schema->string()->min(1),
                    'folder_id' => $schema->string()->min(1),
                    'thread_id' => $schema->string()->min(1),
                    'message_id' => $schema->string()->min(1),
                    'node_id' => $schema->string()->min(1),
                    'depth' => $schema->integer()->min(1)->max(5),
                ])->description('Typed selector matching the target resource kind.')->required(),
                'limit' => $schema->integer()->min(1),
                'cursor' => $schema->string()->min(1),
                'after_receipt' => $schema->string()->min(1),
            ],
            OfficeOperation::Describe => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'command' => $schema->string()->min(1)->description('Versioned command name.')->required(),
            ],
            OfficeOperation::Prepare => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'command' => $schema->string()->min(1)->description('Versioned command name.')->required(),
                'read_token' => $schema->string()->min(1)->description('Complete-scope read_token from office_read.')->required(),
                'arguments' => $schema->object([
                    'block_id' => $schema->string()->min(1)->required($commentOnly),
                    ...($comments ? self::commentFields($schema, $commentOnly) : []),
                    'expected' => $schema->string()->min(1),
                    'replacement' => $schema->string(),
                    'anchor_block_id' => $schema->string()->min(1),
                    'position' => $schema->string()->enum(['before', 'after']),
                    'block_type' => $schema->string()->enum(['paragraph', 'heading']),
                    'text' => $schema->string(),
                    'level' => $schema->integer()->min(1)->max(6),
                    'marks' => $schema->array()->items($schema->string()->enum(['bold', 'italic', 'strike', 'code', 'underline'])),
                    'sheet_id' => $schema->string()->min(1),
                    'table_id' => $schema->string()->min(1),
                    'scope' => $schema->string()->enum(['fixed_members', 'current_rows']),
                    'destination_column_id' => $schema->string()->min(1),
                    'expression' => $schema->object([
                        'op' => $schema->string()->enum(['subtract', 'add'])->required(),
                        'left_column_id' => $schema->string()->min(1)->required(),
                        'right_column_id' => $schema->string()->min(1)->required(),
                    ]),
                    'slide_id' => $schema->string()->min(1),
                    'shape_id' => $schema->string()->min(1),
                    'notes' => $schema->string(),
                    'title' => $schema->string(),
                    'layout' => $schema->string(),
                    'after_slide_id' => $schema->string()->min(1),
                    'frame_id' => $schema->string()->min(1),
                    'node_id' => $schema->string()->min(1),
                    'node_type' => $schema->string()->enum(['sticky', 'shape', 'text', 'frame']),
                    'label' => $schema->string(),
                    'x' => $schema->integer(),
                    'y' => $schema->integer(),
                    'width' => $schema->integer(),
                    'height' => $schema->integer(),
                    'from_node_id' => $schema->string()->min(1),
                    'to_node_id' => $schema->string()->min(1),
                    'to' => $schema->array()->items($schema->string()->min(1)),
                    'cc' => $schema->array()->items($schema->string()->min(1)),
                    'subject' => $schema->string(),
                    'folder_id' => $schema->string()->min(1),
                    'message_id' => $schema->string()->min(1),
                    'reply_all' => $schema->boolean(),
                    'name' => $schema->string()->min(1),
                    'new_name' => $schema->string()->min(1),
                    ...(! $comments ? [
                        'body' => $schema->string()->min(1)->max(65536),
                        'parent_id' => $schema->string()->min(1),
                    ] : []),
                ])->description('Command arguments matching office_describe input_schema.'.$commentHint)->required(),
            ],
            OfficeOperation::Commit => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'proposal_id' => $schema->string()->min(1)->description('Prepared proposal_id.')->required(),
                'digest' => $schema->string()->min(64)->max(64)->description('64-hex SHA-256 JCS proposal digest.')->required(),
            ],
            OfficeOperation::Status => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'command_id' => $schema->string()->min(1)->description('Host command_id for the submitted command.')->required(),
            ],
            OfficeOperation::Verify => [
                'resource_id' => $schema->string()->min(1)->description('Target resource identifier.')->required(),
                'receipt_id' => $schema->string()->min(1)->description('Committed receipt_id.')->required(),
                'mode' => $schema->string()->enum(['at_commit', 'current'])->description('Verification mode.')->required(),
            ],
        };

        if (isset($fields['command']) && $commands !== null && $commands !== []) {
            $fields['command']->enum($commands);
        }
        if (! $policy->isEmpty() && in_array($operation, [OfficeOperation::Read, OfficeOperation::Prepare, OfficeOperation::Commit], true)) {
            $fields['content_protection_note'] = $schema->string()
                ->description('Server-enforced content protection policy: '.$policy->describe()['summary']);
        }

        return $fields;
    }

    /** @return array<string, Type> */
    private static function commentFields(JsonSchema $schema, bool $required): array
    {
        return [
            'body' => $schema->string()->min(1)->max(8192)->required($required),
            'parent_id' => $schema->string()->min(1),
            'excerpt' => $schema->string()->min(1)->max(2048),
            'citation' => $schema->object([
                'kind' => $schema->string()->enum(['document_block', 'sheet_ref'])->required(),
                'resource_id' => $schema->string()->min(1)->required(),
                'block_id' => $schema->string()->min(1),
                'sheet_id' => $schema->string()->min(1),
                'table_id' => $schema->string()->min(1),
                'row_id' => $schema->string()->min(1),
                'column_id' => $schema->string()->min(1),
                'revision_marker' => $schema->object([
                    'generation' => $schema->integer()->min(0)->required(),
                    'position' => $schema->integer()->min(0)->required(),
                ]),
                'display_value' => $schema->string()->max(512),
            ]),
        ];
    }

    public static function descriptionFor(
        OfficeOperation $operation,
        string $commandsSummary,
        ?ContentProtectionPolicy $protection = null,
    ): string {
        $base = match ($operation) {
            OfficeOperation::Search => 'Search authorized Office resources by query, optional resource_type, limit, and cursor.',
            OfficeOperation::Read => 'Read an authorized Office resource outline, block, table slice, page, section, slide, frame, mail thread/message, or cloud node.',
            OfficeOperation::Describe => "Describe input schema and verification profile for an allowed command ({$commandsSummary}).",
            OfficeOperation::Prepare => "Prepare a validated mutation proposal for an allowed command ({$commandsSummary}) using a read_token.",
            OfficeOperation::Commit => 'Commit a prepared proposal by proposal_id and digest using the host-managed idempotency step key.',
            OfficeOperation::Status => 'Inspect the authoritative status of a submitted Office command by resource_id and command_id.',
            OfficeOperation::Verify => 'Verify a committed Office receipt in at_commit or current mode.',
        };

        $policy = $protection ?? ContentProtectionPolicy::resolve(null, null);
        if (! $policy->isEmpty() && in_array($operation, [OfficeOperation::Read, OfficeOperation::Prepare, OfficeOperation::Commit, OfficeOperation::Describe], true)) {
            return $base.' Content protection: '.$policy->describe()['summary'];
        }

        return $base;
    }
}
