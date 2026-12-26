<?php

declare(strict_types=1);

namespace Vaulter\Ai\Pdf;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Pdf\Contracts\PdfPageSource;
use Vaulter\Ai\Pdf\Read\PdfCitations;
use Vaulter\Ai\Pdf\Read\PdfPageReader;

final class PdfAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(PdfPageReader::class, static fn (Container $app): PdfPageReader => new PdfPageReader(
            $app->bound(PdfPageSource::class) ? $app->make(PdfPageSource::class) : null,
        ));
        $this->app->scoped(PdfCitations::class, static fn (Container $app): PdfCitations => new PdfCitations(
            $app->bound(PdfPageSource::class) ? $app->make(PdfPageSource::class) : null,
        ));
        $this->app->tag([PdfCitations::class], 'office.search_citation_provider');
    }

    public function boot(): void
    {
        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(PdfPageReader::class));
        });
    }
}
