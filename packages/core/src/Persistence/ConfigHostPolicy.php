<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Exceptions\OfficeException;

/**
 * Config-backed HostPolicy evaluating allowed commands and approval mode per CallContext profile.
 */
final readonly class ConfigHostPolicy implements HostPolicy
{
    public function __construct(
        private ConfigRepository $config,
        private ?RunAuthority $authority = null,
    ) {}

    public function profile(CallContext $context): HostProfile
    {
        $profiles = $this->config->get('vaulter-ai.profiles', []);
        $raw = is_array($profiles) && isset($profiles[$context->profile]) && is_array($profiles[$context->profile])
            ? $profiles[$context->profile]
            : [];

        $executor = is_string($raw['executor'] ?? null) && $raw['executor'] !== '' ? $raw['executor'] : 'laravel-ai';
        $connection = is_string($raw['provider_connection'] ?? null) && $raw['provider_connection'] !== ''
            ? $raw['provider_connection']
            : null;

        $commands = [];
        if (is_array($raw['commands'] ?? null)) {
            foreach ($raw['commands'] as $cmd) {
                if (is_string($cmd) && $cmd !== '') {
                    $commands[] = $cmd;
                }
            }
        }

        $mandate = $this->authority?->current($context);
        if ($mandate !== null) {
            $commands = array_values(array_intersect($commands, $mandate->commands()));
        }
        $rawApproval = is_string($raw['approval'] ?? null) ? $raw['approval'] : 'human';
        $approval = match ($mandate === null ? $rawApproval : 'human') {
            'automatic' => ApprovalMode::Automatic,
            default => ApprovalMode::Human,
        };

        $revision = is_string($raw['revision'] ?? null) && $raw['revision'] !== ''
            ? $raw['revision']
            : $context->policyRevision;

        $maxTokens = $raw['max_tokens'] ?? null;
        $maxOutputTokens = $raw['max_output_tokens'] ?? null;
        $maxCost = $raw['max_cost_micros'] ?? null;
        $inputRate = $raw['input_cost_micros_per_million'] ?? null;
        $outputRate = $raw['output_cost_micros_per_million'] ?? null;
        if (($maxTokens !== null && (! is_int($maxTokens) || $maxTokens < 1))
            || ($maxOutputTokens !== null && (! is_int($maxOutputTokens) || $maxOutputTokens < 1))
            || ($maxCost !== null && (! is_int($maxCost) || $maxCost < 0
                || ! is_int($inputRate) || $inputRate < 0 || ! is_int($outputRate) || $outputRate < 0))) {
            throw OfficeException::invalidInput('Invalid chat profile budget.');
        }

        $additionalReadSelectors = [];
        if (is_array($raw['additional_read_selectors'] ?? null)) {
            foreach ($raw['additional_read_selectors'] as $selector) {
                if (is_string($selector) && $selector !== '') {
                    $additionalReadSelectors[] = $selector;
                }
            }
        }

        $modelToolSchema = $raw['model_tool_schema'] ?? 'native';
        if (! is_string($modelToolSchema) || ! in_array($modelToolSchema, ['native', 'json-string'], true)) {
            throw OfficeException::invalidInput('Invalid model_tool_schema in host profile.');
        }

        $consentRequired = $raw['consent_required'] ?? false;
        $allowedConnections = $raw['allowed_connections'] ?? [];
        $connectionRecipients = $raw['connection_recipients'] ?? [];
        if (! is_bool($consentRequired) || ! is_array($allowedConnections) || ! array_is_list($allowedConnections) || ! is_array($connectionRecipients)) {
            throw OfficeException::invalidInput('Invalid chat provider policy.');
        }
        foreach ($allowedConnections as $name) {
            if (! is_string($name) || $name === '') {
                throw OfficeException::invalidInput('Invalid chat provider connection.');
            }
        }
        $normalizedRecipients = [];
        foreach ($connectionRecipients as $conn => $recipient) {
            if (! is_string($conn) || $conn === '' || ! is_string($recipient) || $recipient === '') {
                throw OfficeException::invalidInput('Invalid chat provider recipient mapping.');
            }
            $normalizedRecipients[$conn] = $recipient;
        }

        return new HostProfile(
            name: $context->profile,
            executor: $executor,
            providerConnection: $connection,
            commands: array_values(array_unique($commands)),
            approval: $approval,
            revision: $revision,
            maxTokens: $maxTokens,
            maxCostMicros: $maxCost,
            inputCostMicrosPerMillion: is_int($inputRate) ? $inputRate : 0,
            outputCostMicrosPerMillion: is_int($outputRate) ? $outputRate : 0,
            requireHostRevision: ($raw['require_host_revision'] ?? false) === true,
            additionalReadSelectors: array_values(array_unique($additionalReadSelectors)),
            modelToolSchema: $modelToolSchema,
            consentRequired: $consentRequired,
            allowedConnections: $allowedConnections,
            connectionRecipients: $normalizedRecipients,
            maxOutputTokens: $maxOutputTokens,
        );
    }

    /** @return list<string> */
    public function allowedCommands(CallContext $context, ResourceEntry $resource): array
    {
        $commands = $this->profile($context)->commands;
        $allowed = $this->authority?->current($context)?->commands($resource->resourceId);

        return $allowed === null ? $commands : array_values(array_intersect($commands, $allowed));
    }

    public function allowsCommand(CallContext $context, ResourceEntry $resource, string $command): bool
    {
        return in_array($command, $this->allowedCommands($context, $resource), true);
    }
}
