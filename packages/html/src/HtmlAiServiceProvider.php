<?php

declare(strict_types=1);

namespace Vaulter\Ai\Html;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Html\Contracts\HtmlSectionSource;
use Vaulter\Ai\Html\Read\HtmlCitations;
use Vaulter\Ai\Html\Read\HtmlSectionReader;

final class HtmlAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(HtmlSectionReader::class, static fn (Container $app): HtmlSectionReader => new HtmlSectionReader(
            $app->bound(HtmlSectionSource::class) ? $app->make(HtmlSectionSource::class) : null,
        ));
        $this->app->scoped(HtmlCitations::class, static fn (Container $app): HtmlCitations => new HtmlCitations(
            $app->bound(HtmlSectionSource::class) ? $app->make(HtmlSectionSource::class) : null,
        ));
        $this->app->tag([HtmlCitations::class], 'office.search_citation_provider');
    }

    public function boot(): void
    {
        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(HtmlSectionReader::class));
        });
    }
}
