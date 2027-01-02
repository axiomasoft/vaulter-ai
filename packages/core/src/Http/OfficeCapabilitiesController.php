<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\ReportsModelConfiguration;
use Vaulter\Ai\Core\Data\OfficeResponse;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;

/**
 * HTTP discovery endpoint (`GET /capabilities`) returning per-resource capabilities and optional
 * resource-filtered JSON Schema (`schema_for`).
 */
final readonly class OfficeCapabilitiesController
{
    /** @var list<string> */
    private const array RESOURCE_OPERATIONS = [
        'office.read',
        'office.describe',
        'office.prepare',
        'office.commit',
        'office.status',
        'office.verify',
    ];

    public function __construct(
        private WireErrorMapper $errorMapper,
    ) {}

    public function __invoke(
        Request $request,
        Container $container,
        OfficeCapabilities $capabilities,
        WireValidator $validator,
    ): JsonResponse {
        $rawQuery = $request->server->get('QUERY_STRING', '');
        if (is_string($rawQuery) && $rawQuery !== '' && $this->hasDuplicateQueryKeys($rawQuery, ['resource_id', 'schema_for'])) {
            return $this->error(400, ErrorCode::InvalidInput);
        }

        $query = $request->query->all();
        $resourceId = $query['resource_id'] ?? null;
        if (! is_string($resourceId) || $resourceId === '') {
            return $this->error(400, ErrorCode::InvalidInput);
        }

        $schemaFor = null;
        if (array_key_exists('schema_for', $query)) {
            $rawSchemaFor = $query['schema_for'];
            if (! is_string($rawSchemaFor) || $rawSchemaFor === '' || ! in_array($rawSchemaFor, self::RESOURCE_OPERATIONS, true)) {
                return $this->error(400, ErrorCode::InvalidInput);
            }
            $schemaFor = $rawSchemaFor;
        }

        $resolver = $container->make(CallContextResolver::class);
        $context = $resolver->resolve($request);
        if ($context === null) {
            return $this->error(401, ErrorCode::AuthenticationRequired);
        }

        try {
            $data = $capabilities->forResource($context, $resourceId);
        } catch (OfficeException $e) {
            $resp = $this->errorMapper->toResponse(OfficeOperation::Read, $e->errorCode);

            return $this->respond(['error' => $resp->toArray()['error']], $this->errorMapper->httpStatus($resp));
        }

        if ($schemaFor !== null) {
            if (! in_array($schemaFor, $data['operations'], true)) {
                return $this->error(404, ErrorCode::ResourceUnavailable);
            }
            $data['input_schema'] = $validator->forDiscovery($data['selectors'], $data['commands'])
                ->operationInputSchema(OfficeOperation::from($schemaFor));
        }

        $port = $container->bound(LlmPort::class) ? $container->make(LlmPort::class) : null;
        if ($port instanceof ReportsModelConfiguration) {
            $profile = $container->make(HostPolicy::class)->profile($context);
            $configured = Context::scope(
                static fn (): ?bool => $port->modelConfigured($profile),
                ['vaulter.ai.tenant_id' => $context->tenantId],
            );
            if ($configured !== null) {
                $data['chat'] = ['model_configured' => $configured];
            }
        }

        $data['command_permissions'] = (object) $data['command_permissions'];

        return $this->respond(['data' => $data], 200);
    }

    /**
     * @param  list<string>  $names
     */
    private function hasDuplicateQueryKeys(string $rawQuery, array $names): bool
    {
        $seen = [];
        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eq = strpos($pair, '=');
            $rawKey = $eq === false ? $pair : substr($pair, 0, $eq);
            $key = urldecode($rawKey);
            if (! in_array($key, $names, true)) {
                continue;
            }
            if (isset($seen[$key])) {
                return true;
            }
            $seen[$key] = true;
        }

        return false;
    }

    private function error(int $status, ErrorCode $code): JsonResponse
    {
        $error = $this->errorMapper->toResponse(OfficeOperation::Read, $code)->toArray()['error'];

        return $this->respond(['error' => $error], $status);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(array $payload, int $status): JsonResponse
    {
        return new JsonResponse($payload, $status, [
            'Vaulter-Office-Discovery' => '1',
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Authorization, Cookie',
        ], OfficeResponse::WIRE_JSON_OPTIONS);
    }
}
