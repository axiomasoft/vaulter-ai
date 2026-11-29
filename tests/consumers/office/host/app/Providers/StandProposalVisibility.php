<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\StandActor;
use Illuminate\Support\Facades\DB;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy;

final readonly class StandProposalVisibility implements ProposalVisibilityPolicy
{
    public function __construct(private OfficeDatabase $db, private ResourceDirectory $directory) {}

    public function canRead(DriveContext $viewer, string $documentId, string $proposalId, string $blockId): bool
    {
        $actor = $viewer->actor->authorizable();
        if (! $actor instanceof StandActor || (string) $viewer->operation->tenant->id !== '61'
            || ($blockId === 'p42' && str_starts_with((string) $actor->email, 'protected-reader-'))) {
            return false;
        }
        $member = DB::table('stand_tokens')->where('user_id', $actor->getKey())->where('tenant_id', '61')
            ->where('project_scope', 'default')->where('drive_id', $viewer->driveId())->first();
        if ($member === null) {
            return false;
        }
        $resource = DB::table('v_documents')->where('tenant_id', 61)->where('id', $documentId)->value('node_id');
        if (! is_string($resource) || ! $this->db->query('ai_proposals')->where('tenant_id', '61')
            ->where('project_scope', 'default')->where('proposal_id', $proposalId)->where('resource_id', $resource)->exists()) {
            return false;
        }

        return $this->directory->findAccessible(new CallContext(
            '61', 'default', 'user/'.$actor->getKey(), (string) $member->profile, (string) $member->policy_revision,
            (string) $member->drive_id, $actor,
        ), $resource, 'view') !== null;
    }
}
