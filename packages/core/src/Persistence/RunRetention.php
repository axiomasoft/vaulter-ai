<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Database\Query\Builder;

final class RunRetention
{
    /** Recheck after locking the runs, before erasing recovery material. */
    public static function settled(OfficeDatabase $db): Builder
    {
        // Never erase the only recovery payload for an unresolved owner dispatch.
        $dispatches = $db->query('ai_dispatches')->select('proposal_id')->whereIn('state', ['ready', 'leased']);
        // Cancelled chat turns cannot resume after erasure. Dispatch recovery still runs by
        // proposal ID, and its terminal outcome is authoritative even without a chat worker.
        $terminal = $db->query('ai_dispatches')->select('proposal_id')->whereIn('state', ['delivered', 'exhausted']);
        $receipts = $db->query('ai_owner_routes')->select('proposal_id')->whereNotNull('receipt_id');
        $unsettled = $db->query('ai_run_steps')->select('run_id')
            ->where('operation', 'office.commit')->whereNull('receipt_id')
            ->where(static function (Builder $states): void {
                $states->whereIn('state', ['pending', 'dispatched'])
                    ->orWhere(static function (Builder $waiting): void {
                        $waiting->where('state', 'waiting')->where(static function (Builder $error): void {
                            $error->whereNull('safe_error')->orWhere('safe_error', '!=', 'approval_required');
                        });
                    });
            })->where(static function (Builder $query) use ($db, $terminal, $receipts): void {
                $query->whereNotIn('run_id', $db->query('ai_runs')->select('run_id')->where('cancel_requested', true))
                    ->orWhereNull('proposal_id')
                    ->orWhere(static function (Builder $unknown) use ($terminal, $receipts): void {
                        $unknown->whereNotIn('proposal_id', $terminal)->whereNotIn('proposal_id', $receipts);
                    });
            })->orWhereIn('proposal_id', $dispatches);
        $candidates = $db->query('ai_runs')->whereNotIn('run_id', $unsettled);
        if ($db->connection()->getSchemaBuilder()->hasTable($db->table('ai_tool_calls'))) {
            $candidates->whereNotIn('run_id', $db->query('ai_tool_calls')->select('run_id')->whereIn('proposal_id', $dispatches));
        }

        return $candidates;
    }

    public static function clearSteps(Builder $steps): void
    {
        $steps->whereNotNull('key_id')->update([
            'key_id' => null, 'encrypted_resume_input' => null, 'encrypted_compact_result' => null,
        ]);
    }
}
