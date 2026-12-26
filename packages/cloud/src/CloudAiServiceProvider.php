<?php

declare(strict_types=1);

namespace Vaulter\Ai\Cloud;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Override;
use Vaulter\Ai\Cloud\Commands\CreateCloudFolder;
use Vaulter\Ai\Cloud\Commands\RenameCloudNode;
use Vaulter\Ai\Cloud\Contracts\CloudCommandExecutor;
use Vaulter\Ai\Cloud\Contracts\CloudSource;
use Vaulter\Ai\Cloud\Read\CloudCitations;
use Vaulter\Ai\Cloud\Read\CloudReader;
use Vaulter\Ai\Cloud\Workspace\CloudProposalDiffRenderer;
use Vaulter\Ai\Cloud\Writing\CloudCommandOwner;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Protocol\SchemaPatch;
use Vaulter\Ai\Core\Protocol\SchemaPatchRegistry;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Core\Registry\ProposalDiffRendererRegistry;

final class CloudAiServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->scoped(CloudReader::class, static fn (Container $app): CloudReader => new CloudReader(
            $app->bound(CloudSource::class) ? $app->make(CloudSource::class) : null,
        ));
        $this->app->scoped(CloudCitations::class, static fn (Container $app): CloudCitations => new CloudCitations(
            $app->bound(CloudSource::class) ? $app->make(CloudSource::class) : null,
        ));
        $this->app->tag([CloudCitations::class], 'office.search_citation_provider');

        $this->app->scoped(CreateCloudFolder::class);
        $this->app->scoped(RenameCloudNode::class);
        $this->app->scoped(CloudCommandOwner::class, static fn (Container $app): CloudCommandOwner => new CloudCommandOwner(
            $app->bound(CloudCommandExecutor::class) ? $app->make(CloudCommandExecutor::class) : null,
        ));
        $this->app->scoped(CloudProposalDiffRenderer::class);
        $this->app->tag([CloudProposalDiffRenderer::class], 'office.proposal_diff_renderer');
    }

    public function boot(): void
    {
        $this->callAfterResolving(SchemaPatchRegistry::class, static function (SchemaPatchRegistry $patches): void {
            $patches->register(new SchemaPatch(
                feature: 'cloud',
                path: __DIR__.'/../resources/contracts/office-cloud.patch.json',
                resourceType: ResourceType::Cloud,
                selectors: ['cloud_folder_tree', 'cloud_node_meta'],
                commands: [CreateCloudFolder::COMMAND, RenameCloudNode::COMMAND],
                searchCitationsPath: __DIR__.'/../resources/contracts/office-cloud-citations.patch.json',
            ));
        });

        $this->callAfterResolving(ProposalDiffRendererRegistry::class, static function (ProposalDiffRendererRegistry $renderers, Container $app): void {
            $renderers->register($app->make(CloudProposalDiffRenderer::class));
        });

        $this->callAfterResolving(OfficeRegistry::class, static function (OfficeRegistry $registry, Container $app): void {
            $registry->registerReader($app->make(CloudReader::class));
            $registry->registerCommand($app->make(CreateCloudFolder::class));
            $registry->registerCommand($app->make(RenameCloudNode::class));

            if ($app->bound(CloudCommandExecutor::class)) {
                $owner = $app->make(CloudCommandOwner::class);
                foreach ([CreateCloudFolder::COMMAND, RenameCloudNode::COMMAND] as $cmd) {
                    $registry->registerOwner($cmd, 'snapshot', $owner);
                }
            }
        });
    }
}
