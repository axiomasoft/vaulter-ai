# Agent Guide — Vaulter AI

Lean map for developing `axiomasoft/vaulter-ai`.

## Architecture & Layering

`tests/Arch/LayeringTest.php` enforces strict dependency boundaries:

- `core` → no Vaulter host domain, no LLM SDK, no other AI package.
- `drive` → `core`, `Vaulter\Drive`, `Vaulter\Configuration`.
- `documents` → `core`, `drive`, `Vaulter\Documents`, `Vaulter\Drive`, `Vaulter\Support`.
- `sheets` → `core`, `drive`, `Vaulter\Sheets`, `Vaulter\Documents`, `Vaulter\Drive`, `Vaulter\Support`.
- `collaboration` → `core`, `documents`, `Vaulter\Collaboration`.
- `board`, `slides`, `mail`, `cloud`, `html`, `pdf`, `mcp` → `core` only.
- `laravel-ai` → `core`, `Laravel\Ai`.
- `agentools` → `core`, `AgenTools`.

## Key Ecosystem Seams

- **Sheets guarded commits (`SheetCommandOwner`)**: implements `ConditionalGuardedCommandOwner` and calls `GuardedWorkbookOperations::commitGuarded()` with the exact `OfficeDatabase::connection()`. The guard closure MUST return `true` (never `void`) and MUST let Core `OfficeException` propagate untouched so transient lease failures abort instead of recording terminal vetoes. Both `findRecordedOutcome()` and `status()` use `guardedStatus()` with `WorkbookCommand::fingerprint()` (never `CommandScope::$requestFingerprint`).
- **Sheets batched search (`SheetSearchMetadataProvider`)**: groups deduplicated sheet node IDs across drives into batches of `<= 50` total nodes for `WorkbookCatalogReader::catalogMany()`. Falls back to `catalog()` only when `WorkbookCatalogReader` is unbound; never re-fetches omitted nodes individually. Subdivides on `limit_exceeded`.
- **Editor Pro contracts (`ReviewMirrorContractTest`, `phpstan.neon.dist`, `build-artifacts.php`)**: loads both `vaulter-editor-pro/packages/contracts` and `packages/review`.
- **Shared diff parsing**: `Vaulter\Ai\Core\Workspace\BlockIdentitySegments` is shared by `ProposalDiffBuilder` and `TextProposalDiffRenderer`.

## Verification Matrix

| Change scope | Required checks |
| --- | --- |
| PHP packages | `composer validate --strict` (root + touched `packages/*`), `engineering-rails.py --root .`, Pint, PHPStan, Rector `--dry-run`, `VAULTER_SKIP_PREPARE=1 /usr/bin/php8.5 vendor/bin/pest -c phpunit.xml.dist` |
| Wire protocol / vectors | `python3 scripts/ci/verify-sdk-vectors.py --self-test` |
| `packages/vue` | `npm --prefix packages/vue run typecheck && npm --prefix packages/vue run test && npm --prefix packages/vue run build` |
