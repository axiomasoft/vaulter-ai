<?php

declare(strict_types=1);

use Vaulter\Ai\Collaboration\Tests\Support\LiveJournalTestCase;
use Vaulter\Ai\Core\Contracts\CommandWriteCapability;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\PublishedRevision;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Persistence\CompositeResourceDirectory;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Documents\Commands\ReplaceExact;
use Vaulter\Ai\Documents\Host\DocumentsCommandWriteCapability;
use Vaulter\Ai\Documents\Host\VaulterResourceDirectory;
use Vaulter\Ai\Tests\Support\InMemoryResourceDirectory;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;

abstract class CompositeDirectoryTestCase extends LiveJournalTestCase
{
    protected bool $strictProfile = false;

    protected bool $verifyThroughHubHttp = false;
}

uses(CompositeDirectoryTestCase::class);

test('tagged directories preserve journal checks and restrict published profiles to released copies', function (): void {
    config()->set('vaulter-ai.profiles.reader.publication', 'published');
    $policy = $this->mock(PublishedRevisionPolicy::class);
    $this->app->instance(PublicationVisibilityPolicy::class, $policy);
    $fixture = new TextCommandFixture($this->app);
    $context = $fixture->context;
    $node = $fixture->node->id;
    $release = new PublishedRevision($node, $fixture->snapshot()->headRevisionId, 'Release');
    $policy->shouldReceive('publicationCandidates')->andReturn([$node]);
    $policy->shouldReceive('publication')->andReturnUsing(fn ($ctx, $drive, $id) => $id === $node ? $release : null);
    $policy->shouldReceive('allows')->andReturnTrue();
    Documents::in($fixture->drive->actingAs($fixture->actor))->collaborationSession($fixture->node);

    $mail = new InMemoryResourceDirectory;
    $thread = new ResourceEntry('mail-1', ResourceType::Mail, 'Private thread');
    $mail->put($context->tenantId, $context->projectScope, $context->effectiveSubject, $thread);
    $this->app->instance(InMemoryResourceDirectory::class, $mail);
    $this->app->tag(InMemoryResourceDirectory::class, 'office.resource_directory');

    $directory = app(ResourceDirectory::class);
    expect($directory)->toBe(app(CompositeResourceDirectory::class))
        ->and($directory->directories())->toBe([app(VaulterResourceDirectory::class), $mail])
        ->and($directory->findAccessible($context, $thread->resourceId))->toBe($thread);
    $entry = $directory->findAccessible($context, $node, 'edit');
    $registry = app(OfficeRegistry::class);
    $capability = app(CommandWriteCapability::class);
    expect(app(DocumentsCommandWriteCapability::class)->writeMode($context, $entry))->toBe('journal')
        ->and($capability->canWrite($context, $entry, $registry->command(ReplaceExact::COMMAND)->descriptor()))->toBeFalse()
        ->and($capability->canWrite($context, $entry, $registry->command(AddComment::COMMAND)->descriptor()))->toBeTrue();

    $reader = new CallContext('61', 'default', $context->effectiveSubject, 'reader', driveId: $context->driveId, actor: $context->actor);
    expect(app(PublicationProfiles::class)->requiresPublishedCopy($reader->profile, $directory))->toBeTrue()
        ->and($directory->filterPublished($reader, [$node], 'Release')[$node]->title)->toBe('Release')
        ->and($directory->searchCandidates($reader, 'Private', null, 1))->toBe([])
        ->and($directory->findAccessible($reader, $thread->resourceId))->toBeNull();
});
