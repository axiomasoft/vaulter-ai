<?php

declare(strict_types=1);

namespace Vaulter\Ai\Slides;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\SchemaPatch;
use Vaulter\Ai\Core\Protocol\SchemaPatchRegistry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Registry\ProposalDiffRendererRegistry;
use Vaulter\Ai\Slides\Commands\AddSlide;
use Vaulter\Ai\Slides\Commands\ReplaceSlideText;
use Vaulter\Ai\Slides\Commands\UpdateSlideNotes;
use Vaulter\Ai\Slides\Contracts\SlidesCommandExecutor;
use Vaulter\Ai\Slides\Contracts\SlidesSource;
use Vaulter\Ai\Slides\Read\SlidesCitations;
use Vaulter\Ai\Slides\Read\SlidesReader;
use Vaulter\Ai\Slides\Workspace\SlidesProposalDiffRenderer;
use Vaulter\Ai\Slides\Writing\SlidesCommandOwner;

final class SlidesAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(SlidesReader::class, static fn (Container $app): SlidesReader => new SlidesReader(
            $app->bound(SlidesSource::class) ? $app->make(SlidesSource::class) : null,
        ));
        $this->app->scoped(SlidesCitations::class, static fn (Container $app): SlidesCitations => new SlidesCitations(
            $app->bound(SlidesSource::class) ? $app->make(SlidesSource::class) : null,
        ));
        $this->app->tag([SlidesCitations::class], 'office.search_citation_provider');

        $this->app->scoped(ReplaceSlideText::class);
        $this->app->scoped(UpdateSlideNotes::class);
        $this->app->scoped(AddSlide::class);
        $this->app->scoped(SlidesCommandOwner::class, static fn (Container $app): SlidesCommandOwner => new SlidesCommandOwner(
            $app->bound(SlidesCommandExecutor::class) ? $app->make(SlidesCommandExecutor::class) : null,
        ));
        $this->app->scoped(SlidesProposalDiffRenderer::class);
        $this->app->tag([SlidesProposalDiffRenderer::class], 'office.proposal_diff_renderer');
    }

    public function boot(): void
    {
        $this->callAfterResolving(SchemaPatchRegistry::class, static function (SchemaPatchRegistry $patches): void {
            $patches->register(new SchemaPatch(
                feature: 'slides',
                path: __DIR__.'/../resources/contracts/office-slides.patch.json',
                resourceType: ResourceType::Slides,
                selectors: ['slides_outline', 'slide_detail', 'slide_notes'],
                commands: [ReplaceSlideText::COMMAND, UpdateSlideNotes::COMMAND, AddSlide::COMMAND],
                searchCitationsPath: __DIR__.'/../resources/contracts/office-slides-citations.patch.json',
            ));
        });

        $this->callAfterResolving(ProposalDiffRendererRegistry::class, static function (ProposalDiffRendererRegistry $renderers, Container $app): void {
            $renderers->register($app->make(SlidesProposalDiffRenderer::class));
        });

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(SlidesReader::class));
            $registry->registerCommand($app->make(ReplaceSlideText::class));
            $registry->registerCommand($app->make(UpdateSlideNotes::class));
            $registry->registerCommand($app->make(AddSlide::class));

            if ($app->bound(SlidesCommandExecutor::class)) {
                $owner = $app->make(SlidesCommandOwner::class);
                foreach ([ReplaceSlideText::COMMAND, UpdateSlideNotes::COMMAND, AddSlide::COMMAND] as $cmd) {
                    $registry->registerOwner($cmd, 'snapshot', $owner);
                    $registry->registerOwner($cmd, 'journal', $owner);
                }
            }
        });
    }
}
