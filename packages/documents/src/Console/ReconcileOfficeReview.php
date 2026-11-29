<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Console;

use Illuminate\Console\Command;
use Vaulter\Ai\Documents\Suggestions\ReviewReconciler;

final class ReconcileOfficeReview extends Command
{
    protected $signature = 'vaulter-ai:review-reconcile
        {--tenant= : Limit work to this tenant}
        {--backfill : Attach legacy suggestions and enqueue historical Office proposals}
        {--retry-failed : Resume deliveries that reached their retry limit}
        {--limit=100 : Delivery and settlement batch size}';

    protected $description = 'Recover Office owner settlements and deliver desired versions to Editor Pro Review';

    public function handle(ReviewReconciler $reconciler): int
    {
        $tenant = $this->option('tenant');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        if ($limit === false || (($this->option('backfill') || $this->option('retry-failed')) && (! is_string($tenant) || $tenant === ''))) {
            $this->error('Use a limit between 1 and 200 and specify a tenant for backfill or retry.');

            return self::INVALID;
        }
        $processed = $reconciler->run(is_string($tenant) ? $tenant : null, $limit, $this->option('backfill'), $this->option('retry-failed'));
        $this->info("Processed {$processed} Office Review deliveries.");

        return self::SUCCESS;
    }
}
