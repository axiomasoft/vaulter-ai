<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mail;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\SchemaPatch;
use Vaulter\Ai\Core\Protocol\SchemaPatchRegistry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Registry\ProposalDiffRendererRegistry;
use Vaulter\Ai\Mail\Commands\CreateMailDraft;
use Vaulter\Ai\Mail\Commands\DraftMailReply;
use Vaulter\Ai\Mail\Contracts\MailCommandExecutor;
use Vaulter\Ai\Mail\Contracts\MailSource;
use Vaulter\Ai\Mail\Read\MailCitations;
use Vaulter\Ai\Mail\Read\MailReader;
use Vaulter\Ai\Mail\Workspace\MailProposalDiffRenderer;
use Vaulter\Ai\Mail\Writing\MailCommandOwner;

final class MailAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(MailReader::class, static fn (Container $app): MailReader => new MailReader(
            $app->bound(MailSource::class) ? $app->make(MailSource::class) : null,
        ));
        $this->app->scoped(MailCitations::class, static fn (Container $app): MailCitations => new MailCitations(
            $app->bound(MailSource::class) ? $app->make(MailSource::class) : null,
        ));
        $this->app->tag([MailCitations::class], 'office.search_citation_provider');

        $this->app->scoped(CreateMailDraft::class);
        $this->app->scoped(DraftMailReply::class);
        $this->app->scoped(MailCommandOwner::class, static fn (Container $app): MailCommandOwner => new MailCommandOwner(
            $app->bound(MailCommandExecutor::class) ? $app->make(MailCommandExecutor::class) : null,
            $app->make(MailReader::class),
            $app->bound(ResourceDirectory::class) ? $app->make(ResourceDirectory::class) : null,
        ));
        $this->app->scoped(MailProposalDiffRenderer::class);
        $this->app->tag([MailProposalDiffRenderer::class], 'office.proposal_diff_renderer');
    }

    public function boot(): void
    {
        $this->callAfterResolving(SchemaPatchRegistry::class, static function (SchemaPatchRegistry $patches): void {
            $patches->register(new SchemaPatch(
                feature: 'mail',
                path: __DIR__.'/../resources/contracts/office-mail.patch.json',
                resourceType: ResourceType::Mail,
                selectors: ['mail_folder_list', 'mail_thread', 'mail_message'],
                commands: [CreateMailDraft::COMMAND, DraftMailReply::COMMAND],
                searchCitationsPath: __DIR__.'/../resources/contracts/office-mail-citations.patch.json',
            ));
        });

        $this->callAfterResolving(ProposalDiffRendererRegistry::class, static function (ProposalDiffRendererRegistry $renderers, Container $app): void {
            $renderers->register($app->make(MailProposalDiffRenderer::class));
        });

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(MailReader::class));
            $registry->registerCommand($app->make(CreateMailDraft::class));
            $registry->registerCommand($app->make(DraftMailReply::class));

            if ($app->bound(MailCommandExecutor::class)) {
                $owner = $app->make(MailCommandOwner::class);
                foreach ([CreateMailDraft::COMMAND, DraftMailReply::COMMAND] as $cmd) {
                    $registry->registerOwner($cmd, 'snapshot', $owner);
                }
            }
        });
    }
}
