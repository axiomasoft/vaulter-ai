<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Persistence;

use Illuminate\Contracts\Config\Repository;
use Vaulter\Ai\Core\Contracts\PublicationDirectory;
use Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy;
use Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final readonly class PublicationProfiles
{
    public function __construct(
        private Repository $config,
        private PublicationVisibilityPolicy $visibility,
    ) {}

    public function policy(string $profile): ?PublishedRevisionPolicy
    {
        $profiles = $this->config->get('vaulter-ai.profiles');
        $settings = is_array($profiles) ? ($profiles[$profile] ?? null) : null;
        if (! is_array($settings) || ! array_key_exists('publication', $settings) || $settings['publication'] === 'workspace') {
            return null;
        }
        if ($settings['publication'] !== 'published') {
            throw OfficeException::invalidInput('Expected publication mode workspace or published.');
        }
        if (! $this->visibility instanceof PublishedRevisionPolicy) {
            throw OfficeException::invalidInput('Bind PublicationVisibilityPolicy to a PublishedRevisionPolicy.');
        }

        return $this->visibility;
    }

    public function requiresPublishedCopy(string $profile, ?ResourceDirectory $directory): bool
    {
        if ($this->policy($profile) === null) {
            return false;
        }
        if (! $directory instanceof PublicationDirectory || ! $directory->supportsPublishedCopies()) {
            throw OfficeException::invalidInput('A PublicationDirectory is required for published copies.');
        }

        return true;
    }
}
