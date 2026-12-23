<?php

declare(strict_types=1);

namespace Vaulter\Ai\Pdf;

use Illuminate\Support\ServiceProvider;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Pdf\Read\PdfPageReader;

final class PdfAiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PdfPageReader::class);
    }

    public function boot(): void
    {
        if ($this->app->bound(OfficeRegistry::class)) {
            $registry = $this->app->make(OfficeRegistry::class);
            $registry->registerReader($this->app->make(PdfPageReader::class));
        }
    }
}
