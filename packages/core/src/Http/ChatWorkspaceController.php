<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Http;

use Generator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use PDOException;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Protocol\WireErrorMapper;
use Vaulter\Ai\Core\Protocol\WireValidator;
use Vaulter\Ai\Core\Workspace\ChatEventWakeup;
use Vaulter\Ai\Core\Workspace\ChatWorkspace;

final readonly class ChatWorkspaceController
{
    public function __construct(
        private WireErrorMapper $errors,
        private ?ConfigRepository $config = null,
    ) {}

    public function open(Request $request, CallContextResolver $resolver, Container $container): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            $retention = 259200;
            $resourceId = null;
            $title = null;
            $clientRequestId = null;
            $provider = null;
            $model = null;
            $consentedRecipient = null;
            if ($request->isJson() && trim($rawContent) !== '') {
                $body = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
                if (! $body instanceof stdClass) {
                    throw OfficeException::invalidInput();
                }
                if (property_exists($body, 'retention_seconds')) {
                    if (! is_int($body->retention_seconds) || $body->retention_seconds < 1 || $body->retention_seconds > 604800) {
                        throw OfficeException::invalidInput();
                    }
                    $retention = $body->retention_seconds;
                }
                if (property_exists($body, 'resource_id') && $body->resource_id !== null) {
                    if (! is_string($body->resource_id)) {
                        throw OfficeException::invalidInput();
                    }
                    $resourceId = $body->resource_id;
                }
                if (property_exists($body, 'title') && $body->title !== null) {
                    if (! is_string($body->title)) {
                        throw OfficeException::invalidInput();
                    }
                    $title = $body->title;
                }
                if (property_exists($body, 'client_request_id') && $body->client_request_id !== null) {
                    if (! is_string($body->client_request_id)) {
                        throw OfficeException::invalidInput();
                    }
                    $clientRequestId = $body->client_request_id;
                }
                if (property_exists($body, 'provider') && is_string($body->provider)) {
                    $provider = $body->provider;
                }
                if (property_exists($body, 'model') && is_string($body->model)) {
                    $model = $body->model;
                }
                if (property_exists($body, 'consented_recipient') && is_string($body->consented_recipient)) {
                    $consentedRecipient = $body->consented_recipient;
                }
            }
            $chat = $container->make(ChatWorkspace::class);
            $sessionId = $chat->open($context, $retention, $resourceId, $title, $clientRequestId, $provider, $model, $consentedRecipient);

            return new JsonResponse(['data' => $chat->show($context, $sessionId)], 201);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function show(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $before = $request->query('before');
            if ($before !== null && ! is_string($before)) {
                throw OfficeException::invalidInput();
            }

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->show($context, $id, $before)]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function index(Request $request, CallContextResolver $resolver, Container $container): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $cursor = $request->query('cursor');
            // TrimStrings removes significant whitespace and trailing NULs from the query bag.
            parse_str($request->server->getString('QUERY_STRING'), $query);
            $resourceId = $query['resource_id'] ?? null;
            $state = $request->query('state');
            if (($cursor !== null && ! is_string($cursor))
                || ($resourceId !== null && ! is_string($resourceId))
                || ($state !== null && ! is_string($state))) {
                throw OfficeException::invalidInput();
            }

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->sessions($context, $cursor, $resourceId, $state)]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function update(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            $body = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $body instanceof stdClass) {
                throw OfficeException::invalidInput();
            }
            $chat = $container->make(ChatWorkspace::class);
            if (property_exists($body, 'title')) {
                if (! is_string($body->title)) {
                    throw OfficeException::invalidInput();
                }
                $chat->rename($context, $id, $body->title);
            }
            if (property_exists($body, 'provider') || property_exists($body, 'model') || property_exists($body, 'recipient') || property_exists($body, 'consented_recipient')) {
                $chat->updatePreferences(
                    $context,
                    $id,
                    isset($body->provider) && is_string($body->provider) ? $body->provider : null,
                    isset($body->model) && is_string($body->model) ? $body->model : null,
                    isset($body->recipient) && is_string($body->recipient) ? $body->recipient : null,
                    isset($body->consented_recipient) && is_string($body->consented_recipient) ? $body->consented_recipient : null,
                );
            }

            return new JsonResponse(['data' => $chat->show($context, $id)]);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function unarchive(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->unarchive($context, $id)]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function destroy(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->deleteSession($context, $id)]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function rulesIndex(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);

            return new JsonResponse(['data' => ['rules' => $container->make(ChatWorkspace::class)->listRules($context, $id)]]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function rulesStore(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            $body = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $body instanceof stdClass || ! isset($body->body) || ! is_string($body->body)) {
                throw OfficeException::invalidInput();
            }
            $pinned = ! property_exists($body, 'pinned') || (bool) $body->pinned;

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->addRule($context, $id, $body->body, $pinned)], 201);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function rulesUpdate(Request $request, CallContextResolver $resolver, Container $container, string $id, string $ruleId): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            $body = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $body instanceof stdClass) {
                throw OfficeException::invalidInput();
            }
            $text = property_exists($body, 'body') && is_string($body->body) ? $body->body : null;
            $pinned = property_exists($body, 'pinned') ? (bool) $body->pinned : null;

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->updateRule($context, $id, $ruleId, $text, $pinned)]);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function rulesDestroy(Request $request, CallContextResolver $resolver, Container $container, string $id, string $ruleId): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $container->make(ChatWorkspace::class)->deleteRule($context, $id, $ruleId);

            return new JsonResponse(null, 204);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function confirmProposal(Request $request, CallContextResolver $resolver, Container $container, string $id, string $proposalId): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            $body = json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR);
            if (! $body instanceof stdClass || ! isset($body->applied_revision_id) || ! is_string($body->applied_revision_id)) {
                throw OfficeException::invalidInput();
            }
            $blockId = isset($body->applied_block_id) && is_string($body->applied_block_id) ? $body->applied_block_id : null;
            $commandId = isset($body->command_id) && is_string($body->command_id) ? $body->command_id : null;

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->confirmProposal($context, $id, $proposalId, $body->applied_revision_id, $blockId, $commandId)]);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function rejectProposal(Request $request, CallContextResolver $resolver, Container $container, string $id, string $proposalId): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);

            return new JsonResponse(['data' => $container->make(ChatWorkspace::class)->rejectProposal($context, $id, $proposalId)]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function archive(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $container->make(ChatWorkspace::class)->archive($context, $id);

            return new JsonResponse(['data' => ['session_id' => $id, 'state' => 'archived']]);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function cancel(Request $request, CallContextResolver $resolver, Container $container, string $id, string $runId): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $state = $container->make(ChatWorkspace::class)->cancel($context, $id, $runId);

            return new JsonResponse(['data' => ['run_id' => $runId, 'state' => $state]], $state === 'cancelling' ? 202 : 200);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function retry(Request $request, CallContextResolver $resolver, Container $container, string $id, string $runId): JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $retry = $container->make(ChatWorkspace::class)->retry($context, $id, $runId);

            return new JsonResponse(['data' => ['run_id' => $retry]], 202);
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function post(Request $request, CallContextResolver $resolver, Container $container, string $id): JsonResponse
    {
        try {
            $rawContent = $this->readBoundedBody($request);
            if ($rawContent === null) {
                return $this->payloadTooLarge();
            }
            $context = $this->context($request, $resolver);
            // Workspace middleware normalizes the parsed copy of the request body.
            $body = $request->isJson()
                ? json_decode($rawContent, false, 512, JSON_THROW_ON_ERROR)
                : (object) $request->request->all();
            if (! $body instanceof stdClass) {
                throw OfficeException::invalidInput();
            }
            $message = $body->message_id ?? null;
            $content = $body->content ?? null;
            $resources = property_exists($body, 'resource_ids') ? $body->resource_ids : [];
            if (! is_string($message) || ! is_string($content) || ! is_array($resources) || ! array_is_list($resources)
                || array_filter($resources, is_string(...)) !== $resources) {
                throw OfficeException::invalidInput();
            }

            $selection = null;
            if (property_exists($body, 'selection') && $body->selection !== null) {
                if (! $body->selection instanceof stdClass) {
                    throw OfficeException::invalidInput();
                }
                $decoded = json_decode(json_encode($body->selection, JSON_THROW_ON_ERROR), true, 16, JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    throw OfficeException::invalidInput();
                }
                /** @var array<string, mixed> $decoded */
                $selection = $decoded;
            }

            $runId = $container->make(ChatWorkspace::class)->post($context, $id, $message, $content, $resources, $selection);

            return new JsonResponse(['data' => ['message_id' => $message, 'run_id' => $runId]], 202);
        } catch (JsonException) {
            return $this->error(OfficeException::invalidInput());
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }
    }

    public function events(Request $request, CallContextResolver $resolver, Container $container, ChatEventWakeup $wakeup, ResponseFactory $responses, string $id): StreamedResponse|JsonResponse
    {
        try {
            $context = $this->context($request, $resolver);
            $raw = $request->headers->get('Last-Event-ID') ?? $request->query('cursor', '0');
            $cursor = is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $raw) === 1
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
            if (! is_int($cursor)) {
                throw OfficeException::invalidInput();
            }
            $chat = $container->make(ChatWorkspace::class);
            $page = $chat->events($context, $id, $cursor);
            if ($request->wantsJson()) {
                $next = $page === [] ? $cursor : array_last($page)['seq'];

                return new JsonResponse(['data' => $page, 'next_cursor' => $next]);
            }
        } catch (OfficeException $exception) {
            return $this->error($exception);
        }

        /** @return Generator<int, string> */
        $frames = function () use ($request, $resolver, $chat, $wakeup, $id, $cursor): Generator {
            $start = hrtime(true);
            $deadline = $start + 25_000_000_000;
            $keepAlive = $start + 12_000_000_000;
            // Subscribe before the first read so a commit between that read and the wait cannot be lost.
            try {
                $wait = $wakeup->subscribe($id);
            } catch (OfficeException|PDOException) {
                return;
            }
            yield ": connected\n\n";
            while (hrtime(true) < $deadline && connection_aborted() === 0) {
                try {
                    $batch = $chat->events($this->context($request, $resolver), $id, $cursor);
                } catch (OfficeException $exception) {
                    if ($exception->errorCode === ErrorCode::CursorExpired) {
                        yield "event: reset\ndata: {}\n\n";
                    }

                    return;
                }
                foreach ($batch as $event) {
                    if (hrtime(true) >= $deadline || connection_aborted() !== 0) {
                        return;
                    }
                    $cursor = $event['seq'];
                    $data = json_encode((object) $event['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    yield "id: {$cursor}\nevent: {$event['type']}\ndata: {$data}\n\n";
                }
                if (hrtime(true) >= $keepAlive) {
                    yield ": keep-alive\n\n";
                    $keepAlive += 12_000_000_000;
                }
                if ($batch !== []) {
                    continue;
                }
                while (hrtime(true) < $deadline && connection_aborted() === 0) {
                    $delay = (int) ceil(max(1, min($keepAlive, $deadline) - hrtime(true)) / 1_000_000);
                    try {
                        if ($wait($delay)) {
                            break;
                        }
                    } catch (OfficeException|PDOException) {
                        return;
                    }
                    if (hrtime(true) >= $keepAlive && hrtime(true) < $deadline) {
                        yield ": keep-alive\n\n";
                        $keepAlive += 12_000_000_000;
                    }
                }
            }
        };

        return $responses->stream($frames, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'private, no-cache, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
            'Content-Encoding' => 'identity',
        ]);
    }

    private function context(Request $request, CallContextResolver $resolver): CallContext
    {
        return $resolver->resolve($request)
            ?? throw new OfficeException(ErrorCode::AuthenticationRequired);
    }

    private function maxBodyBytes(): int
    {
        $configured = $this->config?->get('vaulter-ai.chat.max_body_bytes', WireValidator::MAX_HTTP_BODY_BYTES);

        return is_int($configured) && $configured > 0 ? $configured : WireValidator::MAX_HTTP_BODY_BYTES;
    }

    private function readBoundedBody(Request $request): ?string
    {
        $maxBytes = $this->maxBodyBytes();
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && ctype_digit($declared) && (int) $declared > $maxBytes) {
            return null;
        }

        if ($request->isJson()) {
            $body = $request->getContent();
        } else {
            $stream = $request->getContent(asResource: true);
            $body = stream_get_contents($stream, $maxBytes + 1);
            if ($body === false) {
                $body = $request->getContent();
            }
        }

        if (strlen($body) > $maxBytes) {
            return null;
        }

        return $body;
    }

    private function payloadTooLarge(): JsonResponse
    {
        return new JsonResponse([
            'type' => 'https://vaulter.axiomasoft.dev/problems/payload-too-large',
            'title' => 'Payload Too Large',
            'status' => 413,
            'code' => 'payload_too_large',
            'detail' => 'Request body exceeds the maximum allowed byte size.',
            'retryable' => false,
            'error' => [
                'code' => 'payload_too_large',
                'retryable' => false,
                'next_action' => 'narrow',
            ],
        ], 413, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function error(OfficeException $exception): JsonResponse
    {
        $code = $exception->errorCode;
        $spec = $this->errors->describe($code);

        return new JsonResponse(['error' => [
            'code' => $code->value,
            'retryable' => $spec['retryable'],
            'next_action' => $spec['next_action']->value,
        ]], $spec['status']);
    }
}
