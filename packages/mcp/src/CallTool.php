<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Routing\UrlGenerator;
use stdClass;
use Throwable;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\NextAction;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\BoundOfficePrepare;
use Vaulter\Ai\Core\Operations\ManualPrepare;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Workspace\OfficeWorkspaceService;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;

/**
 * Executes MCP tools/call for Office operations and workspace_proposal_status (P5.3, P5.4).
 */
final readonly class CallTool
{
    private const array OFFICE_TOOLS = [
        'office_search' => OfficeOperation::Search,
        'office_read' => OfficeOperation::Read,
        'office_describe' => OfficeOperation::Describe,
        'office_prepare' => OfficeOperation::Prepare,
        'office_status' => OfficeOperation::Status,
        'office_verify' => OfficeOperation::Verify,
    ];

    public function __construct(
        private Office $office,
        private ToolCatalog $catalog,
        private OfficeWorkspaceService $workspace,
        private ManualPrepare $manualPrepare,
        private BoundOfficePrepare $boundPrepare,
        private OwnerRoutes $routes,
        private Runs $runs,
        private HostPolicy $policy,
        private WireErrorMapper $errorMapper,
        private ConfigRepository $config,
        private UrlGenerator $url,
        private WireValidator $validator = new WireValidator,
    ) {}

    public function handle(McpPrincipal $principal, string $toolName, mixed $arguments, ?stdClass $meta = null): stdClass
    {
        $descriptor = $this->catalog->findForPrincipal($principal, $toolName);
        if ($descriptor === null) {
            throw OfficeException::invalidInput('Unknown or unavailable tool.');
        }

        if (! $arguments instanceof stdClass) {
            return $this->invalidToolInput($toolName);
        }

        $inputSchema = $descriptor->inputSchema ?? null;
        if (! $inputSchema instanceof stdClass) {
            throw OfficeException::invalidInput('Unknown or unavailable tool.');
        }

        if ($toolName === 'workspace_proposal_status') {
            return $this->handleWorkspaceStatus($principal, $arguments, $inputSchema);
        }

        $operation = self::OFFICE_TOOLS[$toolName] ?? null;
        if ($operation === null) {
            throw OfficeException::invalidInput('Unknown tool.');
        }

        // Validate arguments against the published inputSchema (rejects wrapper or context override fields).
        if (! $this->validator->isValidToolArguments($arguments, $inputSchema)) {
            return $this->invalidOfficeInput($operation);
        }

        // Validate com.axiomasoft/officeRun metadata if present.
        $officeRun = null;
        if ($meta !== null && property_exists($meta, 'com.axiomasoft/officeRun')) {
            if ($toolName !== 'office_prepare') {
                return $this->invalidOfficeInput($operation);
            }
            $officeRun = $this->parseOfficeRunMeta($meta->{'com.axiomasoft/officeRun'});
            if ($officeRun === null) {
                return $this->invalidOfficeInput($operation);
            }
        }

        $request = new OfficeRequest(version: 1, operation: $operation, input: $arguments);
        $ctx = $principal->context;

        if ($operation === OfficeOperation::Prepare) {
            $response = $officeRun !== null
                ? $this->boundPrepare->handle($ctx, $request, $officeRun['run_id'], $officeRun['step_id'])
                : $this->manualPrepare->persist($ctx, $request);
        } else {
            $response = $this->office->handle($ctx, $request);
            if ($operation === OfficeOperation::Verify && $response->ok && is_object($response->result)) {
                $this->recordVerifiedRunEvidence($ctx, $arguments, $response);
            }
        }

        $wire = $response->toStdClass();

        return (object) [
            'resultType' => 'complete',
            'structuredContent' => $wire,
            'isError' => ($wire->ok ?? false) !== true,
            'content' => [(object) ['type' => 'text', 'text' => $this->summarize($toolName, $wire)]],
        ];
    }

    private function handleWorkspaceStatus(McpPrincipal $principal, stdClass $arguments, stdClass $inputSchema): stdClass
    {
        if (! $this->validator->isValidToolArguments($arguments, $inputSchema)) {
            return $this->workspaceStatusError(ErrorCode::InvalidInput, false, NextAction::Stop);
        }

        $proposalId = is_string($arguments->proposal_id ?? null) ? $arguments->proposal_id : '';
        $profile = $this->policy->profile($principal->context);
        if ($profile->approval->value !== 'human') {
            return $this->workspaceStatusError(ErrorCode::ResourceUnavailable, false, NextAction::Stop);
        }

        try {
            $data = $this->workspace->showProposal($principal->context, $proposalId);
        } catch (OfficeException $e) {
            $mapped = $this->errorMapper->toResponse(OfficeOperation::Status, $e->errorCode)->toStdClass();
            $err = $mapped->error ?? null;
            $errCode = $err instanceof stdClass && is_string($err->code ?? null) ? $err->code : $e->errorCode->value;
            $errRetryable = $err instanceof stdClass && ($err->retryable ?? false) === true;
            $errNext = $err instanceof stdClass && is_string($err->next_action ?? null) ? $err->next_action : 'stop';

            return $this->workspaceStatusError(
                ErrorCode::from($errCode),
                $errRetryable,
                NextAction::from($errNext),
            );
        }

        $approval = is_array($data['approval'] ?? null) ? $data['approval'] : [];
        $execution = is_array($data['execution'] ?? null) ? $data['execution'] : [];
        $resource = is_array($data['resource'] ?? null) ? $data['resource'] : [];

        if (($approval['mode'] ?? null) !== 'human') {
            return $this->workspaceStatusError(ErrorCode::ResourceUnavailable, false, NextAction::Stop);
        }

        $humanStatus = is_string($approval['human_status'] ?? null) ? $approval['human_status'] : 'pending';
        $ownerStatus = is_string($execution['owner_status'] ?? null) ? $execution['owner_status'] : 'not_started';
        $allowedHuman = ['pending', 'approved', 'rejected'];
        $allowedOwner = ['not_started', 'pending_dispatch', 'running', 'committed', 'rejected'];
        if (! in_array($humanStatus, $allowedHuman, true) || ! in_array($ownerStatus, $allowedOwner, true)) {
            return $this->workspaceStatusError(ErrorCode::TemporarilyUnavailable, true, NextAction::RetryRead);
        }

        $hideExecution = in_array($humanStatus, ['pending', 'rejected'], true);
        $commandId = $hideExecution ? null : ($execution['command_id'] ?? null);
        $receiptId = $hideExecution ? null : ($execution['receipt_id'] ?? null);

        $result = (object) [
            'proposal_id' => is_string($data['proposal_id'] ?? null) ? $data['proposal_id'] : $proposalId,
            'resource_id' => is_string($resource['resource_id'] ?? null) ? $resource['resource_id'] : '',
            'human_status' => $humanStatus,
            'owner_status' => $ownerStatus,
            'expires_at' => is_string($approval['expires_at'] ?? null) ? $approval['expires_at'] : '',
            'expired' => ($approval['expired'] ?? false) === true,
            'command_id' => is_string($commandId) && $commandId !== '' ? $commandId : null,
            'receipt_id' => is_string($receiptId) && $receiptId !== '' ? $receiptId : null,
        ];

        $structured = (object) [
            'schema_version' => 1,
            'ok' => true,
            'result' => $result,
        ];

        return (object) [
            'resultType' => 'complete',
            'structuredContent' => $structured,
            'isError' => false,
            'content' => [(object) ['type' => 'text', 'text' => "workspace_proposal_status: human={$humanStatus}, owner={$ownerStatus}."]],
        ];
    }

    private function recordVerifiedRunEvidence(CallContext $ctx, stdClass $arguments, OfficeResponse $response): void
    {
        $mode = is_string($arguments->mode ?? null) ? $arguments->mode : '';
        $resourceId = is_string($arguments->resource_id ?? null) ? $arguments->resource_id : '';
        $receiptId = is_string($arguments->receipt_id ?? null) ? $arguments->receipt_id : '';
        $outcome = $response->result instanceof stdClass && is_string($response->result->outcome ?? null)
            ? $response->result->outcome
            : '';

        if ($mode !== 'at_commit' || $outcome !== 'passed' || $resourceId === '' || $receiptId === '') {
            return;
        }

        $route = $this->routes->byReceipt($ctx, $resourceId, $receiptId);
        if ($route === null || $route->proposalId === '') {
            return;
        }

        $this->runs->recordVerifyForProposalRuns(
            context: $ctx,
            proposalId: $route->proposalId,
            resourceId: $resourceId,
            receiptId: $receiptId,
            passed: true,
            compactResult: $response->toArray(),
        );
    }

    /**
     * @return array{run_id: string, step_id: int}|null
     */
    private function parseOfficeRunMeta(mixed $raw): ?array
    {
        if (! $raw instanceof stdClass) {
            return null;
        }
        $vars = get_object_vars($raw);
        if (count($vars) !== 2 || ! array_key_exists('run_id', $vars) || ! array_key_exists('step_id', $vars)) {
            return null;
        }
        $runId = $vars['run_id'];
        $stepId = $vars['step_id'];
        if (! is_string($runId) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $runId) !== 1) {
            return null;
        }
        if (! is_int($stepId) || $stepId < 1) {
            return null;
        }

        return ['run_id' => $runId, 'step_id' => $stepId];
    }

    private function invalidToolInput(string $toolName): stdClass
    {
        if ($toolName === 'workspace_proposal_status') {
            return $this->workspaceStatusError(ErrorCode::InvalidInput, false, NextAction::Stop);
        }

        $operation = self::OFFICE_TOOLS[$toolName] ?? OfficeOperation::Read;

        return $this->invalidOfficeInput($operation);
    }

    private function invalidOfficeInput(OfficeOperation $operation): stdClass
    {
        $wire = $this->errorMapper->toResponse($operation, ErrorCode::InvalidInput)->toStdClass();

        return (object) [
            'resultType' => 'complete',
            'structuredContent' => $wire,
            'isError' => true,
            'content' => [(object) ['type' => 'text', 'text' => "{$operation->value} failed: invalid_input (next: stop)."]],
        ];
    }

    private function workspaceStatusError(ErrorCode $code, bool $retryable, NextAction $nextAction): stdClass
    {
        $structured = (object) [
            'schema_version' => 1,
            'ok' => false,
            'error' => (object) [
                'code' => $code->value,
                'retryable' => $retryable,
                'next_action' => $nextAction->value,
            ],
        ];

        return (object) [
            'resultType' => 'complete',
            'structuredContent' => $structured,
            'isError' => true,
            'content' => [(object) ['type' => 'text', 'text' => "workspace_proposal_status failed: {$code->value} (next: {$nextAction->value})."]],
        ];
    }

    private function summarize(string $toolName, stdClass $wire): string
    {
        if (($wire->ok ?? false) !== true) {
            $err = $wire->error ?? null;
            $code = $err instanceof stdClass && is_string($err->code ?? null) ? $err->code : 'error';
            $next = $err instanceof stdClass && is_string($err->next_action ?? null) ? $err->next_action : 'stop';

            return "{$toolName} failed: {$code} (next: {$next}).";
        }

        $result = $wire->result ?? null;
        if ($toolName === 'office_prepare' && $result instanceof stdClass) {
            $proposalId = is_string($result->proposal_id ?? null) ? $result->proposal_id : '';
            $proposalUrl = $this->proposalUrl($proposalId);

            return $proposalUrl !== ''
                ? "Prepared proposal {$proposalId} for human approval at {$proposalUrl}."
                : "Prepared proposal {$proposalId} for human approval.";
        }

        return "{$toolName} completed.";
    }

    private function proposalUrl(string $proposalId): string
    {
        if ($proposalId === '') {
            return '';
        }
        $configured = $this->config->get('vaulter-ai-mcp.proposal_route_name', 'vaulter-ai.workspace.proposals.show');
        $routeName = is_string($configured) && $configured !== '' ? $configured : 'vaulter-ai.workspace.proposals.show';
        try {
            return $this->url->route($routeName, ['id' => $proposalId]);
        } catch (Throwable) {
            return '';
        }
    }
}
