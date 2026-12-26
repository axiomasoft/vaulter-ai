<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Registry;

use Vaulter\Ai\Core\Contracts\ProposalDiffRenderer;
use Vaulter\Ai\Core\Data\StoredProposal;

/**
 * Scoped registry of pluggable ProposalDiffRenderer implementations.
 */
final class ProposalDiffRendererRegistry
{
    /** @var list<ProposalDiffRenderer> */
    private array $renderers = [];

    /**
     * @param  iterable<ProposalDiffRenderer>  $renderers
     */
    public function __construct(iterable $renderers = [])
    {
        foreach ($renderers as $renderer) {
            $this->register($renderer);
        }
    }

    public function register(ProposalDiffRenderer $renderer): void
    {
        foreach ($this->renderers as $existing) {
            if ($existing === $renderer || $existing::class === $renderer::class) {
                return;
            }
        }

        $this->renderers[] = $renderer;
    }

    /**
     * @return list<ProposalDiffRenderer>
     */
    public function all(): array
    {
        return $this->renderers;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function render(StoredProposal $proposal): ?array
    {
        foreach ($this->renderers as $renderer) {
            if ($renderer->supports($proposal)) {
                return $renderer->render($proposal);
            }
        }

        return null;
    }
}
