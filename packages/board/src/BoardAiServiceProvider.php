<?php

declare(strict_types=1);

namespace Vaulter\Ai\Board;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Board\Commands\AddBoardNode;
use Vaulter\Ai\Board\Commands\ConnectBoardNodes;
use Vaulter\Ai\Board\Commands\UpdateBoardNode;
use Vaulter\Ai\Board\Contracts\BoardCommandExecutor;
use Vaulter\Ai\Board\Contracts\BoardSource;
use Vaulter\Ai\Board\Read\BoardCitations;
use Vaulter\Ai\Board\Read\BoardReader;
use Vaulter\Ai\Board\Workspace\BoardProposalDiffRenderer;
use Vaulter\Ai\Board\Writing\BoardCommandOwner;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\SchemaPatch;
use Vaulter\Ai\Core\Protocol\SchemaPatchRegistry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Registry\ProposalDiffRendererRegistry;

final class BoardAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(BoardReader::class, static fn (Container $app): BoardReader => new BoardReader(
            $app->bound(BoardSource::class) ? $app->make(BoardSource::class) : null,
        ));
        $this->app->scoped(BoardCitations::class, static fn (Container $app): BoardCitations => new BoardCitations(
            $app->bound(BoardSource::class) ? $app->make(BoardSource::class) : null,
        ));
        $this->app->tag([BoardCitations::class], 'office.search_citation_provider');

        $this->app->scoped(AddBoardNode::class);
        $this->app->scoped(UpdateBoardNode::class);
        $this->app->scoped(ConnectBoardNodes::class);
        $this->app->scoped(BoardCommandOwner::class, static fn (Container $app): BoardCommandOwner => new BoardCommandOwner(
            $app->bound(BoardCommandExecutor::class) ? $app->make(BoardCommandExecutor::class) : null,
        ));
        $this->app->scoped(BoardProposalDiffRenderer::class);
        $this->app->tag([BoardProposalDiffRenderer::class], 'office.proposal_diff_renderer');
    }

    public function boot(): void
    {
        $this->callAfterResolving(SchemaPatchRegistry::class, static function (SchemaPatchRegistry $patches): void {
            $patches->register(new SchemaPatch(
                feature: 'board',
                path: __DIR__.'/../resources/contracts/office-board.patch.json',
                resourceType: ResourceType::Board,
                selectors: ['board_outline', 'board_frame'],
                commands: [AddBoardNode::COMMAND, UpdateBoardNode::COMMAND, ConnectBoardNodes::COMMAND],
                searchCitationsPath: __DIR__.'/../resources/contracts/office-board-citations.patch.json',
            ));
        });

        $this->callAfterResolving(ProposalDiffRendererRegistry::class, static function (ProposalDiffRendererRegistry $renderers, Container $app): void {
            $renderers->register($app->make(BoardProposalDiffRenderer::class));
        });

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(BoardReader::class));
            $registry->registerCommand($app->make(AddBoardNode::class));
            $registry->registerCommand($app->make(UpdateBoardNode::class));
            $registry->registerCommand($app->make(ConnectBoardNodes::class));

            if ($app->bound(BoardCommandExecutor::class)) {
                $owner = $app->make(BoardCommandOwner::class);
                foreach ([AddBoardNode::COMMAND, UpdateBoardNode::COMMAND, ConnectBoardNodes::COMMAND] as $cmd) {
                    $registry->registerOwner($cmd, 'snapshot', $owner);
                    $registry->registerOwner($cmd, 'journal', $owner);
                }
            }
        });
    }
}
