<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Writing;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ReadTokenRecord;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;

/**
 * Shared guard and PreparedPlan builder for human-gated single-resource commands.
 */
final class HumanGatedCommand
{
    /** @param list<string> $allowedKeys */
    public static function assertHumanAndKeys(
        HostPolicy $policy,
        CallContext $context,
        stdClass $arguments,
        string $command,
        array $allowedKeys,
    ): void {
        if ($policy->profile($context)->approval !== ApprovalMode::Human) {
            throw OfficeException::unsupportedContent("{$command} requires human approval.");
        }
        if (array_diff(array_keys(get_object_vars($arguments)), $allowedKeys) !== []) {
            throw OfficeException::invalidInput("Unexpected argument for {$command}.");
        }
    }

    /**
     * @param  list<string>  $targets
     * @param  array<string, mixed>  $preconditions
     */
    public static function plan(
        OfficeRegistry $registry,
        Clock $clock,
        ConfigRepository $config,
        string $command,
        string $fallbackOwnerKey,
        ResourceEntry $resource,
        ReadTokenRecord $token,
        string $summary,
        array $targets,
        array $preconditions,
    ): PreparedPlan {
        $owner = $registry->ownerFor($command, $resource->writeMode ?? 'snapshot')
            ?? $registry->owner($fallbackOwnerKey)
            ?? throw OfficeException::unsupportedContent();
        $ttl = $config->get('vaulter-ai.limits.proposal_ttl_seconds', 3600);
        $expires = $clock->now()->modify('+'.(is_int($ttl) && $ttl > 0 ? $ttl : 3600).' seconds');

        return new PreparedPlan(
            proposalId: (string) Str::uuid7(),
            command: $command,
            resourceId: $resource->resourceId,
            base: $token->marker,
            approval: ApprovalMode::Human,
            summary: $summary,
            targets: $targets,
            expiresAt: $expires->format('Y-m-d\TH:i:s\Z'),
            digest: '',
            ownerKey: $owner->key(),
            preconditions: $preconditions,
        );
    }
}
