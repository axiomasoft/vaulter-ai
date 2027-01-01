# Configuration

Each package merges its own file; publish one with
`php artisan vendor:publish --tag=<tag>` to override it.

## `vaulter-ai` (core, tag `vaulter-ai-config`)

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `database.connection` | `VAULTER_AI_DB_CONNECTION` | default connection | Connection for every Vaulter AI table |
| `database.table_prefix` | `VAULTER_AI_TABLE_PREFIX` | `v_` | Table prefix |
| `route_prefix` | `VAULTER_AI_ROUTE_PREFIX` | `api/vaulter-ai/v1` | Prefix of `POST /operations` |
| `middleware` | — | `['api']` | Middleware of the operation endpoint |
| `workspace_prefix` | `VAULTER_AI_WORKSPACE_PREFIX` | `office` | Prefix of the workspace (review, runs, chat) routes |
| `workspace_middleware` | — | `['web']` | Middleware of the workspace routes |
| `approved_command_queue` | `VAULTER_AI_APPROVED_COMMAND_QUEUE` | `office-agent` | Queue for approved writes and their recovery jobs |
| `profiles.*` | — | `documents`, `sheets` | See [Profiles](#profiles) |
| `limits.search_default_limit` / `search_max_limit` | — | 5 / 50 | Search page size |
| `limits.search_max_candidates` | — | 500 | Candidates fetched from the directory before ACL filtering |
| `limits.read_default_limit` / `read_max_rows` / `read_max_bytes` | — | 20 / 20 / 16384 | Read slice bounds |
| `limits.prepare_max_targets` | — | 20 | Targets per proposal |
| `limits.read_token_ttl_seconds` | — | 900 | Read token lifetime |
| `limits.search_page_ttl_seconds` | — | 900 | Search cursor lifetime |
| `limits.proposal_ttl_seconds` | — | 3600 | Proposal lifetime |
| `encryption.key_id` | `VAULTER_AI_KEY_ID` | `app-key-v1` | Identifier stored with encrypted payloads |
| `secret_store.default_model` | `VAULTER_AI_MODEL` | — | Model when a connection names none |
| `secret_store.key_version` | `VAULTER_AI_SECRET_KEY_VERSION` | 1 | Active key version for stored provider secrets |
| `secret_store.keys` | — | `[]` | Additional key versions, used by `vaulter-ai:secrets:rotate` |
| `secret_store.connections.office_model.driver` | `VAULTER_AI_PROVIDER` | `openai` | Provider driver |
| `secret_store.connections.office_model.key` | `VAULTER_AI_PROVIDER_KEY`, then `OPENAI_API_KEY` | — | Provider API key |
| `secret_store.connections.office_model.model` | `VAULTER_AI_MODEL` | — | Model |
| `secret_store.connections.office_model.url` | `VAULTER_AI_PROVIDER_URL`, then `OPENAI_BASE_URL` | — | Custom endpoint |
| `chat.max_tool_calls` | — | 32 | Tool calls per chat run, clamped to 1–32 |
| `chat.max_output_bytes` | — | 65536 | Assistant output per run, clamped to 1024–65536 bytes |
| `chat.delta_batch_bytes` / `chat.delta_batch_ms` | — | 512 / 100 (not in the published file) | How assistant text is batched into `assistant.delta` events |

AI tables currently rely on explicit `tenant_id` filters. For additional isolation,
we recommend PostgreSQL row-level security (RLS) policies using the transaction-local
`vaulter.tenant_id`. Set the same tenant on any outer transaction before reading
provider secrets. If your host enables RLS, run maintenance commands per tenant,
for example `php artisan vaulter-ai:secrets:rotate --tenant=acme`.

Retries and request timeouts of model calls are executor settings; see the
`chat.*` keys of the executor packages below. The published core file also
carries `chat.max_retries`, `chat.retry_backoff_ms`,
`chat.request_timeout_seconds` and `default_profile`
(`VAULTER_AI_DEFAULT_PROFILE`); no code reads them, so changing them has no
effect. The profile comes from
`CallContext::$profile`, which your `CallContextResolver` sets.

### Profiles

A profile is what a caller may do. `ConfigHostPolicy` reads it from
`profiles.<CallContext::$profile>`:

```php
'documents' => [
    'executor' => 'laravel-ai',            // registry key of the executor
    'provider_connection' => 'office_model',
    'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'],
    'approval' => 'human',                 // or 'automatic'
    'revision' => '1',                     // optional; bump to invalidate open proposals
],
```

Bind your own `HostPolicy` to decide per resource instead.

### Delegating an Office run

Select a dedicated worker profile with `require_run_delegation => true`. Existing
non-delegated profiles remain usable by the authenticated host. The server
chooses the profile and resource IDs. The user's text, workbook values and
model arguments must never supply grants.

Bind `Vaulter\Ai\Core\Contracts\RunDelegationStoreInterface` to
`Vaulter\Ai\Core\Persistence\CacheRunDelegations` or a host implementation of
`MeteredRunDelegationStore`. The cache adapter needs a shared cache with
distributed locks, private to the application, supporting serialized
`RunDelegation` values. On revocation call `revoke($tenantId, $runId)`.

Create a run for the authenticated human. Obtain each source marker from a
fresh authorized read. Issue the grant outside the model request and keep its
identifier in trusted storage separate from the run input.

```php
$grant = $store->issue($human->tenantId, $run->runId, $human, 600, [
    'max_calls' => 8,
    'sources' => [$budgetNodeId => ['generation' => $generation, 'position' => $position]],
    'targets' => [$noteNodeId => ['text.add_comment@1']],
]);
```

For a summary pass an empty `targets` array. The budget counts accepted Office
tool requests. Provider token and cost limits still belong to the chat profile.
The default policy intersects commands with current permissions and enforces
human approval for delegated proposals. The agent can read named resources
and can describe and prepare named commands. It cannot search across the
workspace, approve or commit. Keep a separate authenticated reviewer context.

Both `RunContextResolver` and `ApprovedCommandContextResolver` must resolve
the human's current context with `attributes['office_run_id']` and
`attributes['office_delegation_id']` set to the trusted run and grant IDs.
Keep the same tenant, subject, project, drive, profile, role and policy revision.
A grant lives at most 900 seconds. The proposal expires with it or earlier.
Source ACLs, source markers, target permission, target base and the grant are
checked on preparation, decision and before a new owner effect. Changes require
a fresh grant and preview. Existing receipts remain owner records.
Returning to a read-only profile and revoking outstanding grants stops new
work. No schema change is required.

### Published text

Existing profiles continue to use `publication = workspace` and the existing
`PublicationVisibilityPolicy` binding. The workspace projection tracks the working
state. Its `published` flag describes a checkpoint and cannot establish a release
to a particular audience.

For readers, add a separate server-selected profile to `vaulter-ai.profiles`.

```php
'reader' => [
    'publication' => 'published',
    'commands' => [],
    'additional_read_selectors' => ['search_citations'],
],
```

Register the host policy in your application service provider.

```php
$this->app->scoped(
    \Vaulter\Ai\Core\Contracts\PublicationVisibilityPolicy::class,
    \App\Office\AudiencePolicy::class,
);
```

Implement `Vaulter\Ai\Core\Contracts\PublishedRevisionPolicy` on that class.

- `publicationCandidates($context, $driveId, $query)` yields node ID strings
  from the audience's release index. Include public titles and released text
  in this index. For a small collection it may yield all released IDs. Each
  candidate costs an authoritative lookup and a Documents read. A lagging index
  may omit a match until it catches up.
- `publication($context, $driveId, $nodeId)` checks the current tenant, project,
  audience and grants in the host's source of truth on every call. Return
  `new \Vaulter\Ai\Core\Data\PublishedRevision($nodeId, $approvedRevisionId, $publicTitle)`
  or `null` on withdrawal. Keep the approved revision for the release lifetime.
- `allows($context, $resource, $state)` also runs for private workspace calls.
  Keep their existing policy. A published entry carries the pinned resource ID
  and `metadata['node_id']` for the working node.

For a private Drive workspace the Documents directory reads the named
checkpoint under the current actor. This mode requires both Drive view and
the host release. Restrict any separate Drive or Documents routes in the host.

For a separate publication audience, implement
`Vaulter\Ai\Core\Contracts\PublishedEditionPolicy`. Set the trusted
`CallContext::driveId` to the publication drive. Use the **public edition ID**
as `PublishedRevision::nodeId`, with the pinned copy revision and public title.
Yield only edition IDs from the candidate index. In the V09 host example
`OfficePublications`, the policy can forward the selected edition as follows.

```php
public function readEdition(CallContext $context, string $driveId, PublishedRevision $edition): ?array
{
    if (! $context->actor instanceof \Illuminate\Contracts\Auth\Access\Authorizable) {
        return null;
    }
    $publisher = $this->publishers->forTenantDrive($context->tenantId, $driveId);

    return $this->publications->read($publisher, $context->actor, $edition->nodeId);
}
```

The host resolves an authenticated publisher, checks the viewer's current
audience, expiry, withdrawal and the integrity of the exact source and copy.
There is no Drive grant to the viewer. Every lookup, including a cursor page,
passes through this service. A missing or mismatched edition is unavailable.
The immutable edition has its own marker `1/1` and a new release must get a
new public ID. Attachment access remains with the host. Both modes recompute
all matches from visible blocks.

Only Office search and read are enabled for this profile. A direct node ID
opens today's release. Follow a citation with the returned opaque
`resource_id` and its `block_id` unchanged. The ID expires on replacement or
withdrawal. Working receipts and workspace search cursors cannot select a copy.

Upgrade core and documents together, refresh cached configuration, restart
workers and run `php artisan office:check-publications`. A missing policy or
unsupported directory fails the check and Office dispatch. No database changes
are needed. To suspend discovery, have the policy yield no candidates and keep
authoritative direct reads enabled. Keep the reader profile in published mode.

## `vaulter-ai-documents` (tag `vaulter-ai-documents-config`)

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `projector_version` | — | 2 | Minimum text projection version. Increase it to rebuild on the next indexing pass. |
| `default_tenant_id` | `VAULTER_AI_DOCUMENTS_DEFAULT_TENANT_ID` | — | Tenant for projections built outside a request |
| `default_project_scope` | `VAULTER_AI_DOCUMENTS_DEFAULT_PROJECT_SCOPE` | `default` | Project scope for the same |
| `read.live_fallback_on_lag` | `VAULTER_AI_DOCUMENTS_LIVE_FALLBACK_ON_LAG` | `false` | When the projection lags behind the working state or `after_receipt`, read the live document (authorized) instead of failing with `projection_pending` |
| `read.snippet_max_chars` | — | 140 | Search snippet length |
| `read.default_outline_limit` | — | 20 | Outline entries per read |
| `review_mirror.enabled` | `VAULTER_AI_REVIEW_MIRROR` | `false` | Mirror proposals through Editor Pro Review's `ProposalMirrorPort`. Takes precedence over legacy mode. |
| `review_mirror.legacy` | `VAULTER_AI_REVIEW_LEGACY` | `false` | **Deprecated**. The direct suggestion bridge will be removed in the next major release. |
| `projection.auto_index` | `VAULTER_AI_DOCUMENTS_AUTO_INDEX` | `true` | Index text automatically on Vaulter Documents events |

To migrate, run the AI and Editor Pro Review migrations, set
`VAULTER_AI_REVIEW_MIRROR=true`, and remove `VAULTER_AI_REVIEW_LEGACY`.
Run `php artisan vaulter-ai:review-reconcile --tenant=<id> --backfill`
for each tenant to attach existing suggestions.

Rebuild projections with
`php artisan vaulter-ai:documents:rebuild-text-index <drive> [--node=] [--tenant=] [--project=]`.

## `vaulter-ai-sheets` (tag `vaulter-ai-sheets-config`)

| Key | Env | Default |
| --- | --- | --- |
| `default_tenant_id` | `VAULTER_AI_SHEETS_DEFAULT_TENANT_ID`, then the documents variable | — |
| `default_project_scope` | `VAULTER_AI_SHEETS_DEFAULT_PROJECT_SCOPE`, then the documents variable | `default` |

## `vaulter-ai-laravel-ai` (tag `vaulter-ai-laravel-ai-config`)

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `queue` | `VAULTER_AI_AGENT_QUEUE` | `office-agent` | Queue of executor runs |
| `worker_timeout_seconds` | `VAULTER_AI_WORKER_TIMEOUT` | 75 | Upper bound of one run attempt |
| `queue_retry_after_seconds` | `VAULTER_AI_QUEUE_RETRY_AFTER` | 100 | Reference value: set the queue connection's `retry_after` to it; it must exceed the worker timeout |
| `stop_grace_period_seconds` | `VAULTER_AI_STOP_GRACE_PERIOD` | 90 | Reference value for the container's stop grace period (above the worker timeout); not read by the package |
| `tool_timeout_seconds` | `VAULTER_AI_TOOL_TIMEOUT` | 30 | Upper bound of one tool call |
| `tries` | `VAULTER_AI_JOB_TRIES` | 3 | Job attempts |
| `backoff_seconds` | — | `[5, 15, 30]` | Delay between attempts |
| `default_model` | `VAULTER_AI_MODEL` | — | Model |
| `provider_connections.office_model` | `VAULTER_AI_PROVIDER` | `openai` | Laravel AI provider per connection |
| `chat.max_retries` | `VAULTER_AI_CHAT_MAX_RETRIES` | 2 | Retries of a failed model call, clamped to 0–5 |
| `chat.retry_backoff_ms` | `VAULTER_AI_CHAT_RETRY_BACKOFF_MS` | 100 | Base delay between retries, clamped to 0–5000 ms |
| `chat.request_timeout_seconds` | `VAULTER_AI_CHAT_REQUEST_TIMEOUT` | 30 | Timeout of one model call, clamped to 1–120 s |
| `chat.max_output_bytes` / `chat.max_tool_calls` | `VAULTER_AI_CHAT_MAX_OUTPUT_BYTES` / `VAULTER_AI_CHAT_MAX_TOOL_CALLS` | 65536 / 32 | Limits this executor enforces itself (clamped to 1024–262144 / 1–64); the core per-run limits above also apply |

## `vaulter-ai-agentools` (tag `vaulter-ai-agentools-config`)

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `channel` | `VAULTER_AI_AGENTOOLS_CHANNEL` | `agentools` | Run channel when the dispatch payload names none |
| `lease_seconds` | `VAULTER_AI_AGENTOOLS_LEASE_SECONDS` | 90 | Renewed before each tool call. Allow time for the slowest step and its persistence. |
| `chat.*` | same variables, defaults and bounds as laravel-ai | — | Chat limits for this executor |
| `chat.max_tokens` | — | 4096 (not in the published file) | Output token cap per model call, clamped to 1–65536 |
| `providers.<connection>.format` | — | inferred | Wire format of a provider connection: `responses`, `chat_completions` or `anthropic`. Without it the format is inferred from the connection URL, then defaults to `responses` |

`APP_KEY` is not needed to boot the providers; it is needed as soon as a
provider secret is decrypted or a payload is encrypted.

## Office HTTP request size

The operations endpoint accepts up to 1,048,576 bytes. A larger request receives HTTP 413 with
`{"error":"request_too_large"}`. The limit applies to the entire encoded envelope, including inserted
text. Laravel materializes a JSON request before route middleware and the controller run. Enforce the limit at ingress to bound memory at that point, including for chunked transfer. The controller checks both the declared length and the actual encoded body size.
For Nginx set `client_max_body_size 1m;` in the location serving the operations route. Configure
its 413 error response if clients require the Office JSON error body at that boundary.

## Recovering an interrupted Office run

Schedule `php artisan office:recover-runs --limit=100` **every minute** and run
a worker for `office-agent`. If you change `approved_command_queue`, run a worker
for that queue too. Use a shared default cache with atomic locks across web
processes and workers so duplicate chat jobs collapse while queued.

Chats waiting for approval resume on a decision. The command wakes chats
after a missed decision or proposal expiry. It also recovers expired leases,
retries due worker-managed queued and reconcile runs, and republishes ready
dispatches after a 60-second grace period. Each pass processes up to the specified limit.
The migration marks existing chat runs for recovery. Existing non-chat runs
need explicit resumption because their channels may also contain caller-managed drafts.
The worker checks for an existing owner outcome before exhausting an expired
proposal or one over `vaulter-ai.limits.max_dispatch_attempts` (default 5).

Each new commit step keeps the original command ID, owner key, proposal,
digest and expected generation and position in its encrypted resume input.
Existing steps remain readable. A worker checks the owner outcome under the
original ID before it considers a retry. A late timeout cannot demote an
accepted receipt. Cancellation stops scheduling new work.

Keep the historical `at_commit` verification when inspecting a later
`current` result. The run resource reports `current_verification` separately
when one has been recorded. Changed cited data can invalidate the current
comment check without undoing an accepted comment. New comment receipts
retain the accepted body and anchor digest. Older receipts still need the
live comment to verify those fields.

On a changed basis review the remaining resource, refresh its read and pass
the reviewed arguments for that resource. Leave completed resources alone.
To suspend automatic recovery, stop scheduling the recovery command and
pause affected workers. Inspect owner status with the saved command ID.
