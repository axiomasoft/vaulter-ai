# Vaulter AI

Embeddable Office AI SDK, owner adapters, LLM integrations, MCP server, and Vue 3 review UI for Vaulter (PHP 8.5–8.6, Laravel 13, Node 26).

## Find the owner first

1. Check `git status` and preserve unrelated work.
2. Package ownership (`packages/`):
   - `core` (`Vaulter\Ai\Core\`) — wire protocol v1, JCS digest, runs, proposals, approvals, `CommandOwner` / `ConditionalGuardedCommandOwner`, `BlockIdentitySegments`. Zero host domain or LLM SDK dependencies.
   - `drive` (`Vaulter\Ai\Drive\`) — shared `VaulterDatabase` / Drive resolution.
   - `documents` (`Vaulter\Ai\Documents\`) — text reader, projection, `TextProposalDiffRenderer`, `ReviewMirrorContractTest` (integrates `vaulter-editor-pro-contracts` + `review`).
   - `collaboration` (`Vaulter\Ai\Collaboration\`) — live Yjs journal owner.
   - `sheets` (`Vaulter\Ai\Sheets\`) — `SheetCommandOwner` (guarded commits via `GuardedWorkbookOperations`), `SheetSearchMetadataProvider` (batched via `WorkbookCatalogReader::catalogMany()`).
   - `board`, `slides`, `mail`, `cloud`, `html`, `pdf`, `mcp` — `core`-only SPI adapters.
   - `laravel-ai`, `agentools` — LLM SDK integrations.
   - `vue` (`@vaulter/ai-vue`) — Vue 3 proposal review and run recovery UI.
3. Read [docs/agents/README.md](docs/agents/README.md) for layering rules, ecosystem pins (`ecosystem.lock.json`), and verification commands.
4. Never read generated/lock files whole (`composer.lock`, `package-lock.json`, `ecosystem.lock.json` is fine — small).

## Boundaries

- Enforce `tests/Arch/LayeringTest.php` and `scripts/ci/engineering-rails.py` (no `Helpers`/`Utils`/`Common`/`Misc`/`Traits` dirs, no `@phpstan-ignore`, no `->skip()`, no raw `DB::transaction()`, no `parse_url()`, no `env()` outside `config/*.php`).
- Stay compatible with the sibling refs pinned in `ecosystem.lock.json`. Do not import unreleased symbols from sibling PRs.
- Public DTO fields (`CommandOutcome::$state`, `OfficeRun::$state`, `OfficeRunStep::$state`, `StoredProposal::$decision`, `ResourceEntry::$writeMode`) and `CommandOwner::verify(string $mode)` stay `string` for BC.
- Never commit personal agent state (`.claude/`, `.codex/`, `.cursor/`, `.gemini/`, `CLAUDE.md`).

## Verify

Always invoke PHP tools with `/usr/bin/php8.5` when system `php` is 8.6 without matching extensions.

```bash
/usr/bin/php8.5 /usr/local/bin/composer validate --strict
python3 scripts/ci/engineering-rails.py --self-test && python3 scripts/ci/engineering-rails.py --root .
python3 scripts/ci/verify-sdk-vectors.py --self-test
/usr/bin/php8.5 vendor/bin/pint --test
/usr/bin/php8.5 vendor/bin/phpstan analyse -c phpstan.neon.dist --memory-limit=1G --no-progress
/usr/bin/php8.5 vendor/bin/rector process --dry-run
VAULTER_SKIP_PREPARE=1 /usr/bin/php8.5 vendor/bin/pest -c phpunit.xml.dist
```
