<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail\Workspace;

use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;

/**
 * Reconstructs structured human-review diff payloads for Mail draft commands.
 */
final readonly class MailProposalDiffRenderer implements ProposalDiffRenderer
{
    public function supports(StoredProposal $proposal): bool
    {
        return in_array($proposal->plan->command, [
            CreateMailDraft::COMMAND,
            DraftMailReply::COMMAND,
        ], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function render(StoredProposal $proposal): array
    {
        $plan = $proposal->plan;
        $pre = $plan->preconditions;

        if ($plan->command === CreateMailDraft::COMMAND) {
            return [
                'kind' => 'mail_create_draft',
                'command' => $plan->command,
                'to' => is_array($pre['to'] ?? null) ? array_values($pre['to']) : [],
                'cc' => is_array($pre['cc'] ?? null) ? array_values($pre['cc']) : [],
                'subject' => is_string($pre['subject'] ?? null) ? $pre['subject'] : '',
                'body' => is_string($pre['body'] ?? null) ? $pre['body'] : '',
                'folder_id' => is_string($pre['folder_id'] ?? null) ? $pre['folder_id'] : null,
                'send' => false,
                'summary' => $plan->summary,
            ];
        }

        return [
            'kind' => 'mail_draft_reply',
            'command' => $plan->command,
            'message_id' => is_string($pre['message_id'] ?? null) ? $pre['message_id'] : '',
            'thread_id' => is_string($pre['thread_id'] ?? null) ? $pre['thread_id'] : null,
            'reply_all' => (bool) ($pre['reply_all'] ?? false),
            'resolved_to' => is_array($pre['resolved_to'] ?? null) ? array_values($pre['resolved_to']) : [],
            'resolved_cc' => is_array($pre['resolved_cc'] ?? null) ? array_values($pre['resolved_cc']) : [],
            'subject' => is_string($pre['subject'] ?? null) ? $pre['subject'] : null,
            'body' => is_string($pre['body'] ?? null) ? $pre['body'] : '',
            'send' => false,
            'summary' => $plan->summary,
        ];
    }
}
