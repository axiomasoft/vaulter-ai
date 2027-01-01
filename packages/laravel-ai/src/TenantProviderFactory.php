<?php

declare(strict_types=1);

namespace Vaulter\Ai\LaravelAi;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Throwable;
use Vaulter\Ai\Core\Data\ProviderSecret;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class TenantProviderFactory
{
    public function __construct(
        private AiManager $ai,
        private ConfigRepository $config,
    ) {}

    /** @return array{TextProvider, StepTextGateway, string, Closure(): void} */
    public function build(ProviderSecret $secret): array
    {
        $name = 'vaulter_'.Str::uuid7();
        $providerConfig = [
            'name' => $name,
            'driver' => $secret->driver,
            'key' => $secret->apiKey(),
        ];
        // Only inherit retention settings, never platform credentials or routing.
        $settings = $this->config->get('ai.providers.'.$secret->driver);
        if (is_array($settings)) {
            $providerConfig += array_intersect_key($settings, array_flip(['store', 'stateless']));
        }
        if ($secret->baseUrl !== null) {
            $providerConfig['url'] = $secret->baseUrl;
        }
        if ($secret->headers !== []) {
            $providerConfig['headers'] = $secret->headers;
        }

        // forgetInstance clears the cache but leaves the secret registered for re-resolution.
        $cleanup = Closure::bind(function () use ($name): void {
            /** @var AiManager $this */
            $this->forgetInstance($name);
            unset($this->onDemandProviders[$name]);
        }, $this->ai, AiManager::class) ?? throw OfficeException::temporarilyUnavailable();

        try {
            $provider = $this->ai->build($providerConfig);
            if (! $provider instanceof TextProvider) {
                throw OfficeException::temporarilyUnavailable();
            }

            $gateway = is_callable([$provider, 'textGateway']) ? $provider->textGateway() : null;
            if (! $gateway instanceof StepTextGateway) {
                throw OfficeException::temporarilyUnavailable();
            }

            $model = $secret->model ?? $this->defaultModel($provider);

            return [$provider, $gateway, $model, $cleanup];
        } catch (Throwable $failure) {
            // AiManager registers the config before it constructs the provider.
            $cleanup();

            throw $failure;
        }
    }

    public function defaultModel(TextProvider $provider): string
    {
        $configured = $this->config->get('vaulter-ai-laravel-ai.default_model');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return $provider->defaultTextModel();
    }
}
