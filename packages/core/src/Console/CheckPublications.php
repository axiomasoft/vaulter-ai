<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Override;
use Vaulter\Ai\Core\Contracts\ResourceDirectory;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\PublicationProfiles;

final class CheckPublications extends Command
{
    #[Override]
    protected $signature = 'office:check-publications';

    #[Override]
    protected $description = 'Validate Office publication profiles and host policy bindings';

    public function handle(Repository $config, PublicationProfiles $profiles, Container $app): int
    {
        $settings = $config->get('vaulter-ai.profiles');
        if (! is_array($settings)) {
            $this->error('Invalid Office profiles.');

            return self::FAILURE;
        }
        $directory = $app->bound(ResourceDirectory::class) ? $app->make(ResourceDirectory::class) : null;
        $status = self::SUCCESS;
        foreach (array_keys($settings) as $profile) {
            try {
                $published = $profiles->requiresPublishedCopy((string) $profile, $directory);
                $this->line($profile.' '.($published ? 'published' : 'workspace'));
            } catch (OfficeException $exception) {
                $this->error($profile.' '.$exception->getMessage());
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
