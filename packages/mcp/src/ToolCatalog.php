<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp;

use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;

/**
 * Builds the MCP tool catalog for an authenticated principal & Office profile (P5.3).
 */
final readonly class ToolCatalog
{
    private const array READ_TOOLS = [
        'office_search' => OfficeOperation::Search,
        'office_read' => OfficeOperation::Read,
        'office_describe' => OfficeOperation::Describe,
    ];

    private const array DRAFT_OFFICE_TOOLS = [
        'office_prepare' => OfficeOperation::Prepare,
        'office_status' => OfficeOperation::Status,
        'office_verify' => OfficeOperation::Verify,
    ];

    public function __construct(
        private OfficeCapabilities $capabilities,
        private HostPolicy $policy,
        private Clock $clock,
    ) {}

    /**
     * @return list<stdClass>
     */
    public function forPrincipal(McpPrincipal $principal): array
    {
        return $this->forContext($principal->context, $principal->scopes);
    }

    /**
     * @param  list<string>  $scopes
     * @return list<stdClass>
     */
    public function forContext(CallContext $context, array $scopes): array
    {
        $hasRead = in_array('office.read', $scopes, true);
        if (! $hasRead) {
            return [];
        }

        $profile = $this->policy->profile($context);
        $caps = $this->capabilities->forProfile($context);
        $features = array_values(array_unique(array_merge(
            $caps['selectors'],
            $caps['commands'],
            $profile->additionalReadSelectors,
        )));
        $validator = (new WireValidator)->withFeatures($features);

        $tools = [];
        foreach (self::READ_TOOLS as $name => $operation) {
            $tools[$name] = $this->buildOfficeDescriptor($name, $operation, $validator, $features);
        }

        $hasDraft = in_array('office.draft', $scopes, true);
        if ($hasDraft && $profile->approval->value === 'human') {
            foreach (self::DRAFT_OFFICE_TOOLS as $name => $operation) {
                $tools[$name] = $this->buildOfficeDescriptor($name, $operation, $validator, $features);
            }
            $tools['workspace_proposal_status'] = $this->buildWorkspaceStatusDescriptor();
        }

        ksort($tools, SORT_STRING);

        return array_values($tools);
    }

    public function findForPrincipal(McpPrincipal $principal, string $toolName): ?stdClass
    {
        foreach ($this->forPrincipal($principal) as $tool) {
            if (($tool->name ?? null) === $toolName) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $features
     */
    private function buildOfficeDescriptor(string $name, OfficeOperation $operation, WireValidator $validator, array $features): stdClass
    {
        $patched = $validator->withFeatures($features);
        $inputSchema = $patched->operationInputSchema($operation, $features);
        $outputSchema = $this->buildOfficeOutputSchema($operation, $patched);

        return (object) [
            'name' => $name,
            'inputSchema' => $inputSchema,
            'outputSchema' => $outputSchema,
        ];
    }

    private function buildOfficeOutputSchema(OfficeOperation $operation, WireValidator $validator): stdClass
    {
        $rootSchema = $validator->schema();
        $allDefs = $rootSchema->{'$defs'} instanceof stdClass ? get_object_vars($rootSchema->{'$defs'}) : [];

        $resultRef = match ($operation) {
            OfficeOperation::Search => '#/$defs/searchResult',
            OfficeOperation::Read => '#/$defs/readResult',
            OfficeOperation::Describe => '#/$defs/describeResult',
            OfficeOperation::Prepare => '#/$defs/prepareResult',
            OfficeOperation::Commit => '#/$defs/commitResult',
            OfficeOperation::Status => '#/$defs/statusResult',
            OfficeOperation::Verify => '#/$defs/verifyResult',
        };

        $successBranch = (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => (object) [
                'version' => (object) ['const' => 1],
                'ok' => (object) ['const' => true],
                'operation' => (object) ['const' => $operation->value],
                'result' => (object) ['$ref' => $resultRef],
            ],
            'required' => ['version', 'ok', 'operation', 'result'],
        ];

        $errorBranch = (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => (object) [
                'version' => (object) ['const' => 1],
                'ok' => (object) ['const' => false],
                'operation' => (object) ['const' => $operation->value],
                'error' => (object) ['$ref' => '#/$defs/error'],
            ],
            'required' => ['version', 'ok', 'operation', 'error'],
        ];

        $schema = (object) [
            'type' => 'object',
            'oneOf' => [$successBranch, $errorBranch],
        ];

        $needed = $this->collectReachableDefs($schema, $allDefs);
        if ($needed !== []) {
            $defsObj = new stdClass;
            foreach ($needed as $k => $v) {
                $defsObj->{$k} = $v;
            }
            $schema->{'$defs'} = $defsObj;
        }

        return $schema;
    }

    private function buildWorkspaceStatusDescriptor(): stdClass
    {
        $raw = (string) file_get_contents(__DIR__.'/../resources/contracts/status.schema.json');
        /** @var stdClass $outputSchema */
        $outputSchema = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        unset($outputSchema->{'$schema'});

        $inputSchema = (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['proposal_id'],
            'properties' => (object) [
                'proposal_id' => (object) [
                    'type' => 'string',
                    'pattern' => '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$',
                ],
            ],
        ];

        return (object) [
            'name' => 'workspace_proposal_status',
            'inputSchema' => $inputSchema,
            'outputSchema' => $outputSchema,
        ];
    }

    /**
     * @param  array<string, mixed>  $allDefs
     * @return array<string, mixed>
     */
    private function collectReachableDefs(mixed $node, array $allDefs, array $visited = []): array
    {
        $refs = [];
        $walk = function (mixed $cur) use (&$walk, &$refs): void {
            if ($cur instanceof stdClass) {
                foreach (get_object_vars($cur) as $k => $v) {
                    if ($k === '$ref' && is_string($v) && str_starts_with($v, '#/$defs/')) {
                        $refs[] = substr($v, 8);
                    } else {
                        $walk($v);
                    }
                }
            } elseif (is_array($cur)) {
                foreach ($cur as $item) {
                    $walk($item);
                }
            }
        };
        $walk($node);

        foreach ($refs as $defName) {
            if (isset($visited[$defName]) || ! array_key_exists($defName, $allDefs)) {
                continue;
            }
            $visited[$defName] = $allDefs[$defName];
            $visited = $this->collectReachableDefs($allDefs[$defName], $allDefs, $visited);
        }

        return $visited;
    }
}
