# vaulter-office-client

Thin Python client for the Vaulter AI Office SDK v1 and the workspace
endpoints. Standard library only, fully typed (`py.typed`), sync and async.

```bash
pip install vaulter-office-client     # from the private channel
```

Python 3.12 or newer.

## Usage

```python
from vaulter_office import OfficeClient

client = OfficeClient(
    "https://app.example.com/api/vaulter-ai/v1/operations",
    credentials_provider=lambda: {"Authorization": f"Bearer {token()}"},
    timeout=10.0,
)

hits = client.search("termination clause", resource_type="text")
doc = hits["result"]["items"][0]["resource_id"]
caps = client.capabilities(doc)
commands = client.available_commands(caps, ["text.replace_exact@1"]) if caps else []
block = client.read(doc, {"kind": "text_block", "block_id": "p42"})
if block["ok"] and "text.replace_exact@1" in commands:
    proposal = client.prepare(
        doc,
        "text.replace_exact@1",
        block["result"]["read_token"],
        {"block_id": "p42", "expected": "…", "replacement": "…"},
    )
```

`capabilities()` returns the discovery document or `None` on a legacy host
without discovery. Keep reading supported selectors when a new optional
feature or command version is unfamiliar. Use `command_permissions` and
`limits` from this document. For `approval == "human"`, send the proposal
to review. Only an explicit `"automatic"` profile permits automatic commit.
An empty command list can include an `unavailable_reason`.

Office operation methods return a decoded response envelope with either
`ok: true` and `result`, or `ok: false` and `error`. A structured discovery
error raises `OfficeDiscoveryError`. Transport and malformed response errors
raise `OfficeProtocolError`.

- `credentials_provider` is called for every request, so tokens can rotate.
  It must return headers; the client never stores credentials.
- Only `http` and `https` endpoints are accepted, and redirects are never
  followed, so credentials cannot leak to another host.
- The workspace endpoint (`/office`) is derived from the operations URL; pass
  `workspace_endpoint=` when the host uses another prefix.

### Commit retries

`commit()` generates a `command_id` when none is given and retries transient
failures up to `max_retries` times with exponential backoff. After a failure
that may have reached the server it asks `office.status` with the same
`command_id` first and only re-sends the commit when the server has no record
of it, so a change is never applied twice.

### Async

`AsyncOfficeClient` has the same methods as coroutines. It runs the blocking
transport in a thread and binds the credentials of each call to that call, so
concurrent calls for different tenants never share headers.

### Workspace and chat

`list_proposals`, `get_proposal`, `decide_proposal`, `get_run`, `resume_run`,
`open_chat_session`, `get_chat_session`, `post_chat_message` and
`stream_chat_events` (a generator of decoded SSE events that resumes from a
cursor) cover the `/office/...` endpoints.

## Development

```bash
uv sync --group dev
ruff check . && ruff format --check .
mypy
python -m unittest discover -s tests
```

The tests run against an in-process HTTP server and need no network.
Proprietary. Part of the [Vaulter AI](../../README.md) monorepo.

After a lost approval notification, call
`client.recover_chat_receipt(session_id, proposal_id)` (or await it on
`AsyncOfficeClient`). The helper uses GET on the authorized chat snapshot and
proposal. It returns the cursor as `last_seq`, human and owner statuses, command,
receipt and a separate `verified` flag. Pass that cursor to
`stream_chat_events`. Hidden calls, missing proposals and inconsistent identities
raise `OfficeProtocolError`. No decision, model request or write is retried.
