<?php

declare(strict_types=1);

namespace Vaulter\Ai\Sheets\Host;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Throwable;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Drive\DriveResourceResolver;
use Vaulter\Configuration\IdsOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\SearchOptions;
use Vaulter\Drive\Data\Snapshots\NodeSnapshot;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Vaulter;

/**
 * Standalone ResourceDirectory resolving authorized Vaulter spreadsheet resources when vaulter-ai-sheets
 * is installed without vaulter-ai-documents (ADR-0030 compliant).
 */
final class SheetResourceDirectory implements ResourceDirectory
{
    /** @var array<string, array{tenant_id: string, project_scope: string}> */
    private array $driveScopes = [];

    public function __construct(
        private readonly Vaulter $vaulter,
        private readonly VaulterDatabase $vaulterDb,
        private readonly IdsOptions $ids,
        private readonly ConfigRepository $config,
    ) {}

    public function bindDriveScope(string $driveId, int|string $tenantId, string $projectScope): void
    {
        $this->driveScopes[$driveId] = [
            'tenant_id' => $this->normalizeTenantString((string) $tenantId),
            'project_scope' => $projectScope,
        ];
    }

    /** @return list<ResourceEntry> */
    public function searchCandidates(
        CallContext $context,
        string $query,
        ?ResourceType $resourceType,
        int $maxCandidates,
    ): array {
        if ($resourceType !== null && $resourceType !== ResourceType::Sheet) {
            return [];
        }

        $actor = $context->actor;
        if (! $actor instanceof Authorizable) {
            return [];
        }

        /** @var array<string, ResourceEntry> $found */
        $found = [];
        $trimmed = trim($query);
        $isPgsql = $this->vaulterDb->driver() === 'pgsql';

        foreach ($this->driveResolver()->candidateDrives($context, $actor) as $drive) {
            $acting = $drive->actingAs($actor);

            $cursor = null;
            do {
                try {
                    $page = $acting->nodes()->search(
                        $query,
                        SearchOptions::make()->perPage(min(200, max(20, $maxCandidates)))->cursor($cursor),
                    );
                } catch (Throwable) {
                    break;
                }

                foreach ($page->items as $node) {
                    /** @var NodeSnapshot $node */
                    $entry = $this->toEntry($node);
                    if ($entry !== null) {
                        $found[$entry->resourceId] = $entry;
                        if (count($found) >= $maxCandidates) {
                            return array_values($found);
                        }
                    }
                }
                $cursor = $page->nextCursor;
            } while ($cursor !== null);

            if ($trimmed !== '' && ! $isPgsql) {
                $queryLower = mb_strtolower($trimmed);
                foreach (DriveResourceResolver::visibleDocuments($acting) as $node) {
                    if (isset($found[$node->id])) {
                        continue;
                    }
                    if (! str_contains(mb_strtolower($node->name), $queryLower)) {
                        continue;
                    }
                    $entry = $this->toEntry($node);
                    if ($entry !== null) {
                        $found[$entry->resourceId] = $entry;
                        if (count($found) >= $maxCandidates) {
                            return array_values($found);
                        }
                    }
                }
            }
        }

        return array_values($found);
    }

    public function findAccessible(
        CallContext $context,
        string $resourceId,
        string $permission = 'view',
    ): ?ResourceEntry {
        $actor = $context->actor;
        if (! $actor instanceof Authorizable) {
            return null;
        }

        return $this->driveResolver()->findAccessible($context, $actor, $resourceId, $permission);
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, ResourceEntry>
     */
    public function filterAccessible(
        CallContext $context,
        array $resourceIds,
        string $permission = 'view',
    ): array {
        $actor = $context->actor;
        if (! $actor instanceof Authorizable || $resourceIds === []) {
            return [];
        }

        return $this->driveResolver()->filterAccessible($context, $actor, $resourceIds, $permission);
    }

    private function driveResolver(): DriveResourceResolver
    {
        return new DriveResourceResolver(
            $this->vaulter,
            $this->matchesScope(...),
            $this->toEntry(...),
            scanLargeViewBatches: false,
        );
    }

    private function matchesScope(CallContext $context, DriveHandle $drive): bool
    {
        $snapshot = $drive->snapshot();
        $callerTenant = $this->normalizeTenantString($context->tenantId);
        if (isset($this->driveScopes[$snapshot->id])) {
            $bound = $this->driveScopes[$snapshot->id];

            return $bound['tenant_id'] === $callerTenant && $bound['project_scope'] === $context->projectScope;
        }

        $driveTenant = $snapshot->tenantId !== null
            ? $this->normalizeTenantString($snapshot->tenantId)
            : $this->defaultTenantString();

        return $driveTenant === $callerTenant && $this->defaultProjectScope() === $context->projectScope;
    }

    private function normalizeTenantString(string $raw): string
    {
        return DriveResourceResolver::normalizeTenantKey($this->ids, $raw, preserveString: true);
    }

    private function defaultTenantString(): string
    {
        $configured = $this->config->get('vaulter-ai-sheets.default_tenant_id')
            ?? $this->config->get('vaulter-ai-documents.default_tenant_id');
        if (is_int($configured) || (is_string($configured) && $configured !== '')) {
            return (string) $configured;
        }

        return $this->ids->hostKeys === 'bigint' ? '0' : 'default';
    }

    private function defaultProjectScope(): string
    {
        $configured = $this->config->get('vaulter-ai-sheets.default_project_scope')
            ?? $this->config->get('vaulter-ai-documents.default_project_scope', 'default');

        return is_string($configured) && $configured !== '' ? $configured : 'default';
    }

    private function toEntry(NodeSnapshot $node): ?ResourceEntry
    {
        if ($node->kind !== NodeKind::Document || $node->document === null || $node->trashedAt !== null) {
            return null;
        }
        if ($node->document->type !== 'vaulter/spreadsheet') {
            return null;
        }

        return new ResourceEntry(
            resourceId: $node->id,
            resourceType: ResourceType::Sheet,
            title: $node->name,
            schemaRevision: (string) $node->document->schemaVersion,
            driveId: $node->driveId,
        );
    }
}
