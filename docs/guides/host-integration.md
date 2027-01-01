# Host integration

Core binds a default for every contract. Defaults that would grant access are
fail-closed; replace them in an application service provider (application
providers register after package providers, so a plain `singleton()` wins).

| Contract | Default | Replace when |
| --- | --- | --- |
| `CallContextResolver` | `NullCallContextResolver` — nobody is authenticated | Always |
| `HostPolicy` | `ConfigHostPolicy` — profiles from `vaulter-ai.profiles` | Commands or approval mode depend on the resource or the user |
| `ProposalApprovalPolicy` | `DefaultProposalApprovalPolicy` | Reviewers are not the initiators, or approval needs a role |
| `ApprovedCommandContextResolver` | unbound | Reviewers approve proposals that someone else initiated |
| `RunContextResolver` | unbound | Someone other than the initiator resumes runs or approves run steps |
| `CommandWriteCapability` | registry-based; documents binds its own | Writes depend on host state (for example a strict collaboration profile) |
| `ProviderSecretStore` | `DatabaseProviderSecretStore` (per-tenant, encrypted) | Secrets come from a vault |
| `ProposalSuggestionPort` | documents: tracked-change suggestions | Proposals should appear somewhere else in the editor |
| `TransactionRunner` | Documents and Sheets share `VaulterTransactionRunner` on the Vaulter connection. Standalone Office connections use `DefaultTransactionRunner`. | You replace the database layer |
| `Clock` | `SystemClock` | Tests |

## Call context

`CallContext` is the server's statement of who is calling:

| Field | Meaning |
| --- | --- |
| `tenantId` | Tenant; every query and every encrypted payload is bound to it |
| `projectScope` | Project or workspace inside the tenant |
| `effectiveSubject` | The user (or service principal) on whose behalf the call runs |
| `profile` | Key into `vaulter-ai.profiles` |
| `policyRevision` | Revision of the host policy the context was resolved under |
| `driveId` | Optional Vaulter Drive scope |
| `actor` | The authenticated user object, for host policies |
| `attributes` | Free-form data for host policies |

Never derive these values from the request body. Agents send only resource
ids and arguments; authority comes exclusively from the resolver.

## Approval

`ProposalApprovalPolicy` separates three questions:

- `canView($viewer, …)` — may this person see the proposal and its diff?
- `canApprove($approver, …)` — may this person decide it?
- `isApprovalStillValidForCommit($initiator, …)` — is the approval still
  valid at commit time (for example the initiator has not lost write access)?

Approval is recorded against the proposal digest and checked again at commit.

## Acting for the initiator

A commit always runs with the authority of the person who initiated the
proposal or run, never with the reviewer's. When the reviewer is the
initiator nothing else is needed. When they differ, core asks
`ApprovedCommandContextResolver` (by tenant and proposal id) and then
`RunContextResolver` (by tenant and run id) to rebuild the initiator's
`CallContext`; the result is only accepted if tenant, project scope and
subject match the stored initiator. With neither bound, cross-user approval
is refused.

Each profile can carry a `revision`. A proposal remembers the revision it was
prepared under, and commit fails with `precondition_failed` when the profile
revision or its approval mode changed in between — bump it when you tighten a
profile.

## Owners and resources

`axiomasoft/vaulter-ai-documents` binds `ResourceDirectory` to Vaulter Drive:
search and reads are filtered through Drive access checks page by page.
Text is read from an addressable projection that is indexed on Documents
events; it can lag behind a commit, in which case reads with `after_receipt`
return `projection_pending` (or read the live document when
`read.live_fallback_on_lag` is enabled).

`axiomasoft/vaulter-ai-collaboration` must be installed next to documents for
documents that are edited live; it routes `text.replace_exact@1` through the
collaboration journal so concurrent editors see the change.

`axiomasoft/vaulter-ai-sheets` exposes Vaulter Sheets tables. Formula fills
are verified after recalculation; until then verification returns
`calculation_pending`.

## Connect Laravel AI to a text resource

Follow [Installation](../getting-started/installation.md) for Core, Documents,
Laravel AI, the model connection and the queue worker. Add this entry under
`profiles` in `config/vaulter-ai.php`.

```php
'memo' => [
    'executor' => 'laravel-ai',
    'provider_connection' => 'office_model',
    'commands' => ['text.add_comment@1', 'text.replace_exact@1'],
    'approval' => 'human',
    'revision' => 'memo-1',
],
```

Choose `memo` in the host's authenticated `CallContextResolver`. For a known
document, use the same context as the executor to inspect the available tools.

```php
use Vaulter\Ai\Core\Protocol\OfficeCapabilities;

$caps = app(OfficeCapabilities::class)->forResource($context, $documentId);
$canComment = in_array('text.add_comment@1', $caps['commands'], true);
```

A snapshot writer with both permissions can suggest a replacement or a
comment. A commenter can suggest only a comment. A live journal also needs a
ready collaboration owner for replacements. With only Documents installed,
comments still work there. A resource in `read_only` mode allows neither.
Review buttons use the proposal's own `can_approve` and `can_reject` flags.
A lock applied after preparation also stops a new commit. Previously recorded
receipts remain available to authorized callers.

For `text.add_comment@1`, read the target block and pass the returned token to
`office_prepare` with `arguments` set to `{"block_id":"p42","body":"Hello"}`.
In the `json-string` model schema, serialize the entire operation input
(including `resource_id`, `command`, `read_token` and `arguments`) into
`input_json`. The chat waits for the human decision before writing.

## Discover actions in clients

Request `GET /api/vaulter-ai/v1/capabilities?resource_id=memo-1` for the
current actor. The v1 response adds two optional fields. When commands are
available, `approval` is `human` or `automatic`. For an empty command list,
`unavailable_reason` explains why.

| Reason | What to show |
| --- | --- |
| `permission_required` | Additional rights are required. |
| `read_only` | Changes are disabled for this resource. |
| `no_supported_commands` | No supported action is available. |
| `draft_unavailable` | MCP cannot draft with this token or approval policy. |

Use `command_permissions` for each returned version, `selectors` for reads
and `limits` to bound row, byte and range requests. Request
`&schema_for=office.prepare` only when listed under `operations`. The schema
includes only command versions available on this resource. Recheck after a
resource, profile or access change. Each call checks authorization again.

- In Vue, use `availableCommands(caps, ['text.add_comment@1'])` from
  `@vaulter/ai-vue`. ChatPanel checks the first selected resource. Keep the
  client instance stable within a session. Replacing it starts a fresh panel
  and discards the old draft, stream and cached proposals. After redaction or
  session loss, pass fresh `resourceCapabilities` to restore action hints.
- In Python, use `client.available_commands(caps, ['text.add_comment@1'])`.
  Both helpers intersect exact command versions. Ignore unfamiliar optional
  fields and keep reading supported selectors if no command matches.
- For MCP `tools/list`, add `"com.axiomasoft/officeResourceId": "memo-1"` to
  the usual `params._meta`. Read `result._meta["com.axiomasoft/officeCapabilities"]`
  and the filtered tools. Drafts require `office.read`, `office.draft` and
  human approval. MCP never offers direct commit. Omit the resource key for
  the profile-wide catalog. A legacy server can omit the result metadata.

Upgrade Core before MCP, then roll out clients. Older servers can omit the
new fields. Never infer automatic approval from their absence. To roll back,
remove unsupported command versions from the profile, increment its revision,
use the profile-wide catalog and roll back MCP before Core. No migration is
needed. The shared [contract cases](../../tests/Fixtures/resource-capabilities-v1.json)
cover all three roles and modes without Sheets.

### Comparing executors and protocol clients

Install one executor for each worker. The two isolated text profiles use
`tests/consumers/office/tests/executor-parity-v1.json` and a scripted provider.
Both request one block, `p42`, and prepare `text.replace_exact@1` under
`edit` permission. A rejection leaves the document intact. Approval by a
reviewer binds a single owner command. Read the resulting receipt and verify
it with `mode=at_commit` before reporting a successful change.

| Client | Schema and execution |
| --- | --- |
| Laravel AI | Native typed properties or the optional JSON string envelope. A resource-bound tool excludes search and checks each target. |
| AgenTools | Versioned descriptors and a scoped ToolPort. Replay checks the current resource and permission before returning a stored result. |
| MCP | Read and draft scopes, human-only decisions through the host, no direct commit tool. Follow the proposal status for the assigned command ID. |
| Python | HTTP discovery and Office operations. After a human decision, resume with the command ID assigned by the server. |

The prepare fields are `resource_id`, `command`, `read_token` and `arguments`.
Use discovery and describe for command-specific arguments. The text profiles
enable only the replacement command. Comments require a host-enabled
`text.add_comment@1` and comment permission. Formula commands require the
Sheets adapter, and the chosen version must be in the local client and
the resource catalog. Use the JSON string adapter for richer model schemas
that cannot be expressed in the native tool format.

If the provider disconnects before preparation, a scoped
`assistant.interrupted` event carries `reason=provider_unavailable`.
Cancel the pending request before continuing manually in the editor.
Credentials and provider messages stay outside the event. When removing an
executor, keep the Office SDK available for status, verification and review.

### Review an estimate before posting a comment

Use a human-approval profile with `text.add_comment@1`, the Documents adapter
with `lockForRelatedWrite` and the Sheets adapter with checkpoint-aware semantic references. Supply the
IDs of two Documents checkpoints for the same workbook and generation. Keep
both revisions available under the host's retention policy. The newer revision
must still match the calculated workbook head. The reader needs permission to
read both checkpoints and to comment on the target paragraph.

```php
use Vaulter\Ai\Core\Workspace\EstimateComment;

$draft = app(EstimateComment::class)->prepare(
    context: $context,
    documentId: $contractId,
    blockId: 'p42',
    resourceId: $workbookId,
    sheetId: 'detail',
    tableId: 'estimate',
    rowIds: ['apples', 'pears'],
    changedRowId: 'pears',
    quantityColumnId: 'quantity',
    priceColumnId: 'price',
    beforeRevisionId: $initial->id,
    revisionId: $revised->id,
);
```

The service reads the target block and two columns of the selected rows.
Supply whole non-negative quantities and prices in a common unit, for example
cents. It totals quantity times unit price over exactly those rows. If any
quantity or another line's price changed, the one-price explanation is refused.
For 2 × 10 and 3 × 5, increasing the second price to 7 changes 35 to 41.
An unrelated inserted row never becomes a member of this selection.

Inspect the proposal through the existing workspace after a successful
response. The human decides whether to post. Handle `OfficeException` during
comparison and an unsuccessful Office response by refreshing the source and
block. A changed price, deleted block or missing checkpoint requires review.
A delegated context needs both the named source and the comment target,
and budget for the paragraph, two checkpoint reads and preparation.

The v1 command input remains unchanged. The host attaches the comparison
before the proposal digest is calculated. The proposal and comment anchor
preserve both value digests and revision IDs. The Vue `navigate-ref` event
carries the exact selection and a stable row and column for focus. Resolve it
under the viewer's current permissions, rechecking the checkpoint and digest.
The target event carries the block ID. The normal comment body is shared
with document readers once approved, so confirm that the selected totals
may be disclosed to that audience.

### Recover after approval in a different tab

Read the saved chat session on focus, reconnect and cursor reset. Resume the
stream at its `last_seq`. A changed receipt can be visible even when the cursor
did not advance. The snapshot joins an authorized owner route to its original
call by subject, proposal and resource. It does not enqueue a turn or call the
provider. The stored run can still be waiting for its worker to resume.

Treat human approval, owner settlement and historical verification as three
separate facts. A committed receipt can be shown before verification. Vue
refreshes unresolved cards and makes at most five delayed snapshot reads per
approval window. Operators can refresh again. MCP callers read
`workspace_proposal_status` for the same `command_id` and `receipt_id`, then use
`office_verify` in `at_commit` mode when proof is needed. Never retry a decision
or send a new prompt to recover a missing notification.

### Run limits and manager reports

Apply the additive AI migration `000711_add_office_run_controls` before updating
queue workers or enabling limits. This also adds a nullable historical verification
flag to steps. Restart long-running workers before admitting metered runs. Existing
runs keep their original policy. Finish them or start a fresh run when limits are
mandatory. Rolling back the application requires draining metered work first.
The down migration preserves columns with evidence or active controls.

The pilot profile sets these example limits. Other host profiles may opt in
independently. Values are integers. Only the read allowance may be zero.

| Profile key | Pilot | Meaning |
| --- | ---: | --- |
| `max_run_steps` | 32 | New search, read, describe, prepare and commit actions |
| `max_run_reads` | 20 | Search and read actions within that allowance |
| `max_run_seconds` | 3600 | Wall time since creation, including retry and approval delays |
| `run_context_ttl_seconds` | 86400 | Upper bound for the encrypted run input, temporary step payloads and chat session |

Admission uses the locked run row and persists counters before calling tools.
A failed attempt can consume a slot. Settlement of previously admitted writes,
status and receipt verification remain available. A replay resolved from its
durable step does not reserve a second action. Direct, unbound Office calls do
not represent a run. For subagents also require a scoped run delegation.

Use the PHP service from a trusted host endpoint. Resolve `$viewer` through the
normal authenticated workspace context. A manager needs a host binding for
`RunReportAccess::canView($viewer, $runId, $initiator)` that checks the current
assignment on every call. Without a binding only the initiator can read the
summary. The service enforces tenant, project and current resource access
separately. Do not cache the response across viewers or assignments.

```php
use Vaulter\Ai\Core\Workspace\RunReport;

$summary = app(RunReport::class)->show($viewer, $runId);
```

`state` is the worker state. `outcome` reports `partially_applied` when a limit
stops further work after an accepted write. Use `next_action` to offer a fresh
assignment or to direct a reviewer to the approval. `executor` records the
configured adapter key and falls back to the channel for legacy runs. The
summary counts persisted steps separately from admitted actions. Results
contain only authorized owner identifiers and evidence of a matching passed
`at_commit` verification. A legacy null proof is unconfirmed. Verify the
receipt through the owner under the normal subject policy when necessary.

Preview each batch with `office:prune-data --dry-run --limit=100` and schedule
`office:prune-data --limit=100` at the host's retention interval. Each pass
backfills missing deadlines from run creation using
`vaulter-ai.retention.run_context_seconds` (7 days). New runs use the profile
TTL when set. A shorter explicit input or session lifetime still applies.

Packages can tag a `PrunesOfficeData` implementation with `PrunesOfficeData::TAG`.
The command protects proposals and payloads selected by `protectedProposalIds()`
before pruning. It then calls `prune()` in the same transaction with a query for
the surviving proposals. During a dry run this query excludes the proposed
deletions. Use `PruneBatch::delete()` for the shared preview and per-table limit.
Documents uses these hooks to retain pending reviews and remove orphaned
review checkpoints and expired command evidence.

Expired, unleased runs discard encrypted inputs and step payloads. Deleting a
chat removes its run inputs immediately. Unresolved dispatches and retryable
waiting commits retain step payloads until settlement. Schedule
`office:recover-runs` every minute and reconcile unknown writes before pruning.
After `vaulter-ai.retention.run_ledger_seconds` (90 days) since the last update,
pruning removes settled terminal runs and detaches surviving chat messages.
Owner routes survive through their deduplication window and while referenced
by other runs. Keep prompts, message bodies, cell values and full report payloads
out of operational logs.
