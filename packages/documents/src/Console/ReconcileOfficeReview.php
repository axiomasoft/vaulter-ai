<?php

declare(strict_types=1);

namespace Vaulter\Ai\Documents\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Override;
use Vaulter\Ai\Documents\Suggestions\ReviewReconciler;

final class ReconcileOfficeReview extends Command
{
    #[Override]
    protected $signature = 'vaulter-ai:review-reconcile
        {--tenant= : Limit work to this tenant}
        {--backfill : Attach legacy suggestions and enqueue historical Office proposals}
        {--refresh-proposal= : Replay one acknowledged decision into Review without invoking its owner}
        {--retry-failed : Resume deliveries that reached their retry limit}
        {--limit=100 : Delivery and settlement batch size}';

    #[Override]
    protected $description = 'Recover Office owner settlements and deliver desired versions to Editor Pro Review';

    public function handle(ReviewReconciler $reconciler): int
    {
        $backfill = $this->option('backfill') === true;
        $retryFailed = $this->option('retry-failed') === true;
        $tenant = $this->option('tenant');
        $refresh = $this->option('refresh-proposal');
        if ($refresh !== null || $this->input->hasParameterOption('--refresh-proposal')) {
            if (! is_string($tenant) || trim($tenant) === '' || ! is_string($refresh)
                || ! Str::isUuid($refresh) || strtolower($refresh) !== $refresh
                || $backfill || $retryFailed) {
                $this->error('Specify a tenant and one lowercase proposal UUID without other recovery modes.');

                return self::INVALID;
            }
            $result = $reconciler->refreshHistory($tenant, $refresh);
            $this->line($result->value ?? 'unavailable');

            return in_array($result?->value, ['projected', 'already_applied'], true) ? self::SUCCESS : self::FAILURE;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        if ($limit === false || (($backfill || $retryFailed) && (! is_string($tenant) || $tenant === ''))) {
            $this->error('Use a limit between 1 and 200 and specify a tenant for backfill or retry.');

            return self::INVALID;
        }
        $processed = $reconciler->run(is_string($tenant) ? $tenant : null, $limit, $backfill, $retryFailed);
        $this->info("Processed {$processed} Office Review deliveries.");

        return self::SUCCESS;
    }
}
