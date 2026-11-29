<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Ai\Mcp\Auth\McpAuthException;
use Vaulter\Ai\Mcp\Auth\McpPrincipal;
use Vaulter\Ai\Mcp\Auth\OfficeMcpPrincipalResolver;
use Vaulter\Ai\Mcp\McpServiceProvider;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

final class McpTestFixture
{
    public TextCommandFixture $office;

    /** @var array<string, McpPrincipal> */
    public array $principals = [];

    /** @var array<string, array<string, mixed>> */
    public array $tokens = [];

    public function __construct(public readonly Application $app, bool $enableRoutes = true)
    {
        $this->office = new TextCommandFixture($app, automatic: false);
        Config::set('vaulter-ai-mcp.enabled', $enableRoutes);
        Config::set('vaulter-ai-mcp.resource_uri', 'https://office.example.test/mcp/office');
        Config::set('vaulter-ai-mcp.issuer', 'https://id.example.test');
        Config::set('vaulter-ai-mcp.introspection_endpoint', 'https://id.example.test/oauth/introspect');
        Config::set('vaulter-ai-mcp.introspection_client_id', 'mcp-srv');
        Config::set('vaulter-ai-mcp.introspection_client_secret', 'mcp-secret');
        Config::set('vaulter-ai-mcp.allowed_origins', ['https://app.example.test']);
        Config::set('vaulter-ai.profiles.documents_human', [
            'executor' => 'agentools',
            'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'],
            'approval' => 'human',
            'revision' => 'rev-1',
        ]);
        Config::set('vaulter-ai.profiles.documents_read', [
            'executor' => 'agentools',
            'commands' => [],
            'approval' => 'human',
            'revision' => 'rev-1',
        ]);

        if ($enableRoutes) {
            $app->register(McpServiceProvider::class);
            if (! Route::has('vaulter-ai-mcp.endpoint')) {
                require __DIR__.'/../../routes/mcp.php';
            }
        }

        if (! Route::has('vaulter-ai.office.proposals.show')) {
            Route::get('/office/proposals/{proposal}', static fn (string $proposal): string => $proposal)
                ->name('vaulter-ai.office.proposals.show');
        }

        $reader = TestActor::query()->create(['name' => 'Reader', 'email' => 'reader@example.test']);
        $this->office->drive->access()->grant(
            $this->office->drive->root()->id,
            new GrantInput(Subject::ofModel($reader), RoleRegistry::READER),
        );
        $readerContext = new CallContext(
            '61',
            'default',
            'user/'.$reader->getKey(),
            driveId: $this->office->drive->snapshot()->id,
            actor: $reader,
        );

        $this->registerPrincipal('tok-a', 'grant-a', $this->office->context, ['office.read', 'office.draft'], 'user-a');
        $this->registerPrincipal('tok-c', 'grant-c', $readerContext, ['office.read'], 'user-c');

        $this->bindResolver();
        $this->bindApprovedContextResolver();
        $this->fakeIntrospection();
    }

    public function bindApprovedContextResolver(): void
    {
        $initiator = $this->office->context;
        $this->app->instance(ApprovedCommandContextResolver::class, new class($initiator) implements ApprovedCommandContextResolver
        {
            public function __construct(private readonly CallContext $initiator) {}

            public function resolve(string $tenantId, string $proposalId): ?CallContext
            {
                return $this->initiator->tenantId === $tenantId ? $this->initiator : null;
            }
        });
    }

    /**
     * @param  list<string>  $scopes
     */
    public function registerPrincipal(
        string $token,
        string $grantId,
        CallContext $context,
        array $scopes,
        string $sub = 'user-a',
        string $clientId = 'office-pilot-client',
        ?array $overrideClaims = null,
    ): void {
        $this->principals[$grantId] = new McpPrincipal(
            context: $context,
            scopes: $scopes,
            issuer: 'https://id.example.test',
            subject: $sub,
            clientId: $clientId,
            grantId: $grantId,
        );

        $now = $this->app->make(\Vaulter\Ai\Core\Contracts\Clock::class)->now()->getTimestamp();

        $this->tokens[$token] = $overrideClaims ?? [
            'active' => true,
            'iss' => 'https://id.example.test',
            'sub' => $sub,
            'client_id' => $clientId,
            'office_grant_id' => $grantId,
            'aud' => 'https://office.example.test/mcp/office',
            'exp' => $now + 3600,
            'nbf' => $now - 60,
            'scope' => implode(' ', $scopes),
        ];
    }

    public function bindResolver(): void
    {
        $fixture = $this;
        $this->app->singleton(OfficeMcpPrincipalResolver::class, static fn (): OfficeMcpPrincipalResolver => new class($fixture) implements OfficeMcpPrincipalResolver
        {
            public function __construct(private readonly McpTestFixture $fixture) {}

            public function resolve(array $claims): McpPrincipal
            {
                $grantId = $claims['office_grant_id'];
                $principal = $this->fixture->principals[$grantId] ?? null;
                if ($principal === null) {
                    throw new McpAuthException(403, 'Grant not registered.');
                }
                if ($principal->subject !== $claims['sub'] || $principal->clientId !== $claims['client_id']) {
                    throw new McpAuthException(403, 'Grant subject mismatch.');
                }

                return new McpPrincipal(
                    context: $principal->context,
                    scopes: $claims['scopes'],
                    issuer: $claims['issuer'],
                    subject: $claims['sub'],
                    clientId: $claims['client_id'],
                    grantId: $grantId,
                );
            }
        });
    }

    public function fakeIntrospection(): void
    {
        $tokens = &$this->tokens;
        Http::fake([
            'https://id.example.test/oauth/introspect' => static function (\Illuminate\Http\Client\Request $req) use (&$tokens) {
                $tok = (string) ($req->data()['token'] ?? '');
                if (! isset($tokens[$tok])) {
                    return Http::response(['active' => false], 200);
                }

                return Http::response($tokens[$tok], 200);
            },
        ]);
    }
}
