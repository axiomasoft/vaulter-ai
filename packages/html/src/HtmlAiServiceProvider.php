<?php

declare(strict_types=1);

namespace Vaulter\Ai\Html;

use Illuminate\Support\ServiceProvider;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Html\Read\HtmlCitations;
use Vaulter\Ai\Html\Read\HtmlSectionReader;

final class HtmlAiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HtmlSectionReader::class);
        $this->app->singleton(HtmlCitations::class);
        $this->app->tag([HtmlCitations::class], 'office.search_citation_provider');
    }

    public function boot(): void
    {
        if ($this->app->bound(OfficeRegistry::class)) {
            $registry = $this->app->make(OfficeRegistry::class);
            $registry->registerReader($this->app->make(HtmlSectionReader::class));
        }
    }
}
