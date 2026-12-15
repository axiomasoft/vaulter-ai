"""Stdlib-only sync and async clients for Vaulter Office SDK v1 and workspace/chat endpoints."""

from __future__ import annotations

import asyncio
import copy
import http.client
import inspect
import json
import time
import uuid
from contextlib import contextmanager
from http import HTTPStatus
from typing import TYPE_CHECKING, Any, Concatenate, cast, override
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlencode, urlsplit, urlunsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

if TYPE_CHECKING:
    from collections.abc import AsyncIterator, Awaitable, Callable, Collection, Iterator


class _NoRedirectHandler(HTTPRedirectHandler):
    """Refuse all HTTP redirects so Authorization headers never leave the configured origin."""

    @override
    def redirect_request(
        self,
        req: Request,
        fp: Any,
        code: int,
        msg: str,
        headers: Any,
        newurl: str,
    ) -> None:
        return None


class OfficeProtocolError(RuntimeError):
    """Raised when the Office HTTP endpoint returns a non-JSON or malformed transport error."""

    def __init__(self, status: int, body: Any) -> None:
        self.status = status
        self.body = body
        super().__init__(f"Office HTTP error {status}: {body!r}")


class OfficeDiscoveryError(OfficeProtocolError):
    """Raised when the Office discovery endpoint returns a structured Office error envelope."""

    def __init__(
        self,
        status: int,
        code: str,
        retryable: bool,
        next_action: str,
        body: Any,
    ) -> None:
        self.code = code
        self.retryable = retryable
        self.next_action = next_action
        super().__init__(status, body)


class OfficeCommitReply(dict[str, Any]):
    """Dictionary response from commit() carrying the resolved command_id and resource_id."""

    def __init__(self, data: dict[str, Any], *, command_id: str, resource_id: str) -> None:
        super().__init__(data)
        self.office_command_id = command_id
        self.office_resource_id = resource_id


def _classify_status_outcome(status_reply: dict[str, Any]) -> str:
    if status_reply.get("ok") is True:
        return "return"
    error = status_reply.get("error")
    if isinstance(error, dict):
        code = error.get("code")
        next_action = error.get("next_action")
        if code == "operation_unknown" and next_action in ("retry_same", None):
            return "retry_commit"
        if code == "temporarily_unavailable" or next_action == "retry_read":
            return "retry_status"
    return "return"


@contextmanager
def _transport_errors(kind: str) -> Iterator[None]:
    """Map socket/HTTP-library failures to TimeoutError or ConnectionError; HTTP status errors pass through."""
    try:
        yield
    except HTTPError:
        raise
    except TimeoutError as exc:
        raise TimeoutError(f"Office {kind} request timed out: {exc}") from exc
    except URLError as exc:
        if isinstance(exc.reason, TimeoutError):
            raise TimeoutError(f"Office {kind} request timed out: {exc.reason}") from exc
        raise ConnectionError(f"Office {kind} transport error: {exc.reason}") from exc
    except (http.client.HTTPException, OSError) as exc:
        raise ConnectionError(f"Office {kind} transport error: {exc}") from exc


def _drain(exc: HTTPError) -> bytes:
    try:
        return exc.read()
    finally:
        exc.close()


def _json_object(status: int, raw: bytes) -> dict[str, Any]:
    """Decode a JSON object body; anything else (HTML error page, bad UTF-8, a list) is a protocol error."""
    try:
        decoded = json.loads(raw.decode("utf-8"))
    except ValueError as exc:
        raise OfficeProtocolError(status, raw.decode("utf-8", errors="replace")) from exc
    if not isinstance(decoded, dict):
        raise OfficeProtocolError(status, decoded)
    return decoded


def _require_http_url(url: str) -> str:
    """Accept only absolute http(s) URLs: urllib would otherwise also open file:, ftp: and data: URLs."""
    parts = urlsplit(url)
    if parts.scheme not in {"http", "https"} or not parts.netloc:
        msg = f"Office endpoint must be an absolute http(s) URL, got {url!r}"
        raise ValueError(msg)
    return url


def _derive_workspace_endpoint(operations_endpoint: str) -> str:
    parsed = urlsplit(operations_endpoint)
    suffix = "/api/vaulter-ai/v1/operations"
    if parsed.path.endswith(suffix):
        prefix = parsed.path[: -len(suffix)]
        workspace_path = f"{prefix}/office"
    else:
        workspace_path = "/office"
    return urlunsplit((parsed.scheme, parsed.netloc, workspace_path, "", "")).rstrip("/")


def _parse_sse_block(block: str) -> dict[str, Any] | None:
    event_type = "message"
    raw_id: str | None = None
    data_lines: list[str] = []

    for raw_line in block.split("\n"):
        line = raw_line.removesuffix("\r")
        if line == "" or line.startswith(":"):
            continue
        if ":" in line:
            field, value = line.split(":", 1)
            value = value.removeprefix(" ")
        else:
            field, value = line, ""

        if field == "event":
            event_type = value or "message"
        elif field == "data":
            data_lines.append(value)
        elif field == "id":
            raw_id = value

    if not data_lines and event_type == "message" and raw_id is None:
        return None

    seq: int | None = int(raw_id) if raw_id is not None and raw_id.isdigit() else None
    raw_data = "\n".join(data_lines)
    parsed_data: Any = {}
    if raw_data != "":
        try:
            parsed_data = json.loads(raw_data)
        except json.JSONDecodeError:
            parsed_data = raw_data

    return {
        "seq": seq,
        "id": raw_id,
        "event": event_type,
        "type": event_type,
        "data": parsed_data,
    }


class _SseDecoder:
    """Incremental text/event-stream decoder: feed raw lines, get an event at each blank line."""

    def __init__(self) -> None:
        self._lines: list[str] = []

    def feed(self, raw_line: bytes) -> dict[str, Any] | None:
        line = raw_line.decode("utf-8", errors="replace").rstrip("\r\n")
        if line != "":
            self._lines.append(line)
            return None
        return self.finish()

    def finish(self) -> dict[str, Any] | None:
        """Flush a trailing event when the stream ends without its blank line."""
        if not self._lines:
            return None
        block = "\n".join(self._lines)
        self._lines.clear()
        return _parse_sse_block(block)


def _is_error(response: dict[str, Any], code: str) -> bool:
    error = response.get("error")
    return response.get("ok") is False and isinstance(error, dict) and error.get("code") == code


def _retry_delay(backoff: float, attempt: int) -> float:
    return backoff * (1 << attempt)


class OfficeClient:
    """Thin stdlib HTTP client without ORM, DSN, or owner credentials."""

    def __init__(
        self,
        endpoint: str,
        credentials_provider: Callable[[], dict[str, str]],
        timeout: float = 10.0,
        *,
        workspace_endpoint: str | None = None,
        capabilities_endpoint: str | None = None,
        max_retries: int = 2,
        retry_backoff: float = 0.1,
    ) -> None:
        self._endpoint = _require_http_url(endpoint)
        self._workspace_endpoint = (
            _require_http_url(workspace_endpoint).rstrip("/")
            if workspace_endpoint is not None
            else _derive_workspace_endpoint(endpoint)
        )
        if capabilities_endpoint is not None:
            cap_url = _require_http_url(capabilities_endpoint)
            ep_parts = urlsplit(self._endpoint)
            cap_parts = urlsplit(cap_url)
            if (ep_parts.scheme, ep_parts.netloc) != (cap_parts.scheme, cap_parts.netloc):
                raise ValueError("capabilities_endpoint must share scheme, host, and port with endpoint")
            self._capabilities_endpoint: str | None = cap_url
        else:
            ep_parts = urlsplit(self._endpoint)
            path = ep_parts.path.rstrip("/")
            if path.endswith("/operations"):
                cap_path = f"{path[: -len('/operations')]}/capabilities"
                self._capabilities_endpoint = urlunsplit((ep_parts.scheme, ep_parts.netloc, cap_path, "", ""))
            else:
                self._capabilities_endpoint = None
        self._credentials_provider = credentials_provider
        self._timeout = timeout
        self._max_retries = max(0, max_retries)
        self._retry_backoff = max(0.0, retry_backoff)
        self._opener = build_opener(_NoRedirectHandler())

    def _with_credentials(self, headers: dict[str, str]) -> OfficeClient:
        """Return a shallow copy that sends fixed credentials, sharing endpoint, opener and retry settings."""
        bound = copy.copy(self)
        bound._credentials_provider = lambda: headers
        return bound

    def _send_json(
        self,
        url: str,
        method: str = "POST",
        payload: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        headers = {
            "Accept": "application/json",
            **self._credentials_provider(),
        }
        data: bytes | None = None
        if payload is not None:
            headers["Content-Type"] = "application/json"
            data = json.dumps(payload, ensure_ascii=False).encode("utf-8")

        req = Request(url, data=data, headers=headers, method=method)  # noqa: S310 -- http(s) enforced in __init__

        try:
            with _transport_errors("HTTP"), self._opener.open(req, timeout=self._timeout) as resp:
                status: int = resp.status
                return _json_object(status, resp.read())
        except HTTPError as exc:
            raw = _drain(exc)
            if HTTPStatus.MULTIPLE_CHOICES <= exc.code < HTTPStatus.BAD_REQUEST:
                raise OfficeProtocolError(exc.code, raw.decode("utf-8", errors="replace")) from exc
            # The Office endpoint reports domain errors as JSON envelopes with a 4xx/5xx status.
            return _json_object(exc.code, raw)

    def _workspace_url(self, path: str, query: dict[str, str] | None = None) -> str:
        url = f"{self._workspace_endpoint}{path}"
        if query:
            return f"{url}?{urlencode(query)}"
        return url

    def _get_capabilities_response(self, url: str) -> tuple[int, dict[str, str], bytes]:
        headers = {
            "Accept": "application/json",
            **self._credentials_provider(),
        }
        req = Request(url, headers=headers, method="GET")  # noqa: S310 -- http(s) enforced in __init__
        try:
            with _transport_errors("HTTP"), self._opener.open(req, timeout=self._timeout) as resp:
                resp_headers = {str(k).lower(): str(v) for k, v in resp.headers.items()}
                return int(resp.status), resp_headers, resp.read()
        except HTTPError as exc:
            raw = _drain(exc)
            resp_headers = {str(k).lower(): str(v) for k, v in (exc.headers.items() if exc.headers else [])}
            if HTTPStatus.MULTIPLE_CHOICES <= exc.code < HTTPStatus.BAD_REQUEST:
                raise OfficeProtocolError(exc.code, raw.decode("utf-8", errors="replace")) from exc
            return int(exc.code), resp_headers, raw

    def capabilities(
        self,
        resource_id: str,
        *,
        schema_for: str | None = None,
    ) -> dict[str, Any] | None:
        if not isinstance(resource_id, str) or resource_id == "":
            raise ValueError("resource_id must be a non-empty string")
        if self._capabilities_endpoint is None:
            raise ValueError("capabilities_endpoint is required when endpoint does not end with /operations")

        params: dict[str, str] = {"resource_id": resource_id}
        if schema_for is not None:
            params["schema_for"] = schema_for
        url = f"{self._capabilities_endpoint}?{urlencode(params)}"
        status, headers, raw = self._get_capabilities_response(url)
        marked = headers.get("vaulter-office-discovery") == "1"

        decoded: Any = None
        try:
            decoded = json.loads(raw.decode("utf-8"))
        except (UnicodeDecodeError, json.JSONDecodeError):
            decoded = None

        if status == HTTPStatus.OK:
            return self._capabilities_document(status, raw, decoded, resource_id, schema_for)

        error = decoded.get("error") if isinstance(decoded, dict) else None
        if (
            isinstance(error, dict)
            and isinstance(error.get("code"), str)
            and isinstance(error.get("retryable"), bool)
            and isinstance(error.get("next_action"), str)
        ):
            raise OfficeDiscoveryError(status, error["code"], error["retryable"], error["next_action"], decoded)

        if status in (401, 403):
            raise OfficeProtocolError(status, decoded if decoded is not None else raw.decode("utf-8", errors="replace"))

        if status == HTTPStatus.NOT_FOUND and not marked:
            return None

        raise OfficeProtocolError(status, decoded if decoded is not None else raw.decode("utf-8", errors="replace"))

    @staticmethod
    def _capabilities_document(
        status: int,
        raw: bytes,
        decoded: Any,
        resource_id: str,
        schema_for: str | None,
    ) -> dict[str, Any]:
        """Validate a 200 capabilities body; any shape drift is a protocol error, never a partial result."""
        if not isinstance(decoded, dict) or not isinstance(decoded.get("data"), dict):
            raise OfficeProtocolError(status, raw.decode("utf-8", errors="replace"))
        data = decoded["data"]
        required_keys = ("version", "resource_id", "resource_type", "selectors", "commands", "operations", "limits")
        optional_types: tuple[tuple[str, type], ...] = (
            ("write_mode", str),
            ("read_only", bool),
            ("command_permissions", dict),
            ("approval", str),
            ("unavailable_reason", str),
        )
        malformed = (
            any(key not in data for key in required_keys)
            or data["resource_id"] != resource_id
            or type(data["version"]) is not int
            or not isinstance(data["limits"], dict)
            or not isinstance(data["resource_type"], str)
            or any(
                not isinstance(data[key], list) or not all(isinstance(item, str) for item in data[key])
                for key in ("operations", "selectors", "commands")
            )
            or any(key in data and not isinstance(data[key], kind) for key, kind in optional_types)
            or not all(isinstance(permission, str) for permission in data.get("command_permissions", {}).values())
            or (
                schema_for is not None
                and (not isinstance(data.get("input_schema"), dict) or schema_for not in data["operations"])
            )
        )
        if malformed:
            raise OfficeProtocolError(status, decoded)
        return cast("dict[str, Any]", data)

    @staticmethod
    def available_commands(caps: dict[str, Any], supported: Collection[str]) -> list[str]:
        """Only offer exact command versions supported locally and by this resource."""
        if (
            caps.get("version") != 1
            or caps.get("read_only")
            or caps.get("unavailable_reason")
            or caps.get("write_mode", "snapshot") not in {"snapshot", "journal"}
            or caps.get("approval", "human") not in {"human", "automatic"}
            or "office.prepare" not in caps.get("operations", [])
        ):
            return []
        known = frozenset(supported)
        return [name for name in caps.get("commands", []) if name in known]

    def call(self, operation: str, payload_input: dict[str, Any], *, version: int = 1) -> dict[str, Any]:
        envelope = {
            "version": version,
            "operation": operation,
            "input": payload_input,
        }
        return self._send_json(self._endpoint, method="POST", payload=envelope)

    def search(
        self,
        query: str,
        *,
        resource_type: str | None = None,
        limit: int | None = None,
        cursor: str | None = None,
    ) -> dict[str, Any]:
        body: dict[str, Any] = {"query": query}
        if resource_type is not None:
            body["resource_type"] = resource_type
        if limit is not None:
            body["limit"] = limit
        if cursor is not None:
            body["cursor"] = cursor
        return self.call("office.search", body)

    def read(
        self,
        resource_id: str,
        selector: dict[str, Any],
        *,
        limit: int | None = None,
        cursor: str | None = None,
        after_receipt: str | None = None,
    ) -> dict[str, Any]:
        body: dict[str, Any] = {"resource_id": resource_id, "selector": selector}
        if limit is not None:
            body["limit"] = limit
        if cursor is not None:
            body["cursor"] = cursor
        if after_receipt is not None:
            body["after_receipt"] = after_receipt
        return self.call("office.read", body)

    def describe(self, resource_id: str, command: str) -> dict[str, Any]:
        return self.call("office.describe", {"resource_id": resource_id, "command": command})

    def prepare(
        self,
        resource_id: str,
        command: str,
        read_token: str,
        arguments: dict[str, Any],
    ) -> dict[str, Any]:
        return self.call(
            "office.prepare",
            {
                "resource_id": resource_id,
                "command": command,
                "read_token": read_token,
                "arguments": arguments,
            },
        )

    def prepare_comment(
        self,
        resource_id: str,
        read_token: str,
        block_id: str,
        body: str,
        *,
        parent_id: str | None = None,
        excerpt: str | None = None,
        citation: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        """Prepare a `text.add_comment@1` command with optional thread parent, excerpt, and citation."""
        arguments: dict[str, Any] = {
            "block_id": block_id,
            "body": body,
        }
        if parent_id is not None:
            arguments["parent_id"] = parent_id
        if excerpt is not None:
            arguments["excerpt"] = excerpt
        if citation is not None:
            arguments["citation"] = citation
        return self.prepare(resource_id, "text.add_comment@1", read_token, arguments)

    @staticmethod
    def search_citations(reply: dict[str, Any]) -> dict[str, list[dict[str, Any]]]:
        """Extract `search_citations` `matches` per resource_id from an `office.search` response."""
        result = reply.get("result")
        if not isinstance(result, dict):
            return {}
        items = result.get("items")
        if not isinstance(items, list):
            return {}
        extracted: dict[str, list[dict[str, Any]]] = {}
        for item in items:
            if not isinstance(item, dict):
                continue
            resource_id = item.get("resource_id")
            matches = item.get("matches")
            if isinstance(resource_id, str) and resource_id != "" and isinstance(matches, list):
                normalized = [m for m in matches if isinstance(m, dict)]
                if normalized:
                    extracted[resource_id] = normalized
        return extracted

    @staticmethod
    def command_id_for(reply: dict[str, Any]) -> str:
        cmd = getattr(reply, "office_command_id", None)
        if isinstance(cmd, str) and cmd != "":
            return cmd
        result = reply.get("result") if isinstance(reply, dict) else None
        if isinstance(result, dict):
            cmd_id = result.get("command_id")
            if isinstance(cmd_id, str) and cmd_id != "":
                return cmd_id
        raise ValueError("Reply does not carry an Office command_id")

    def commit(
        self,
        resource_id: str,
        proposal_id: str,
        digest: str,
        command_id: str | None = None,
        *,
        max_retries: int | None = None,
        retry_backoff: float | None = None,
    ) -> dict[str, Any]:
        resolved_command_id = command_id if command_id is not None else f"cmd-{uuid.uuid4()}"
        retries = self._max_retries if max_retries is None else max(0, max_retries)
        backoff = self._retry_backoff if retry_backoff is None else max(0.0, retry_backoff)
        payload = {
            "resource_id": resource_id,
            "proposal_id": proposal_id,
            "digest": digest,
            "command_id": resolved_command_id,
        }

        sends_left = 1 + retries
        next_op = "commit"
        last_res: dict[str, Any] | None = None
        last_exc: TimeoutError | ConnectionError | None = None
        attempt = 0

        while sends_left > 0:
            sends_left -= 1
            if next_op == "commit":
                try:
                    res = self.call("office.commit", payload)
                except (TimeoutError, ConnectionError) as exc:
                    last_exc = exc
                    last_res = None
                    next_op = "status"
                else:
                    if not _is_error(res, "temporarily_unavailable"):
                        return OfficeCommitReply(res, command_id=resolved_command_id, resource_id=resource_id)
                    last_res = res
                    last_exc = None
                    next_op = "status"
            else:
                try:
                    status_res = self.status(resource_id, resolved_command_id)
                except (TimeoutError, ConnectionError) as exc:
                    last_exc = exc
                    last_res = None
                    next_op = "status"
                else:
                    outcome = _classify_status_outcome(status_res)
                    if outcome == "return":
                        return OfficeCommitReply(status_res, command_id=resolved_command_id, resource_id=resource_id)
                    last_res = status_res
                    last_exc = None
                    next_op = "commit" if outcome == "retry_commit" else "status"

            if sends_left > 0:
                time.sleep(_retry_delay(backoff, attempt))
                attempt += 1

        if last_res is not None:
            return OfficeCommitReply(last_res, command_id=resolved_command_id, resource_id=resource_id)
        if last_exc is None:
            raise RuntimeError("commit failed")
        last_exc.office_command_id = resolved_command_id  # type: ignore[union-attr]
        last_exc.office_resource_id = resource_id  # type: ignore[union-attr]
        raise last_exc

    def status(self, resource_id: str, command_id: str) -> dict[str, Any]:
        return self.call(
            "office.status",
            {"resource_id": resource_id, "command_id": command_id},
        )

    def resume(self, resource_id: str, command_id: str) -> dict[str, Any]:
        """Recover a command after the commit response was lost."""
        return self.status(resource_id, command_id)

    def verify(self, resource_id: str, receipt_id: str, mode: str = "at_commit") -> dict[str, Any]:
        return self.call(
            "office.verify",
            {"resource_id": resource_id, "receipt_id": receipt_id, "mode": mode},
        )

    def list_proposals(
        self,
        *,
        resource_id: str | None = None,
        decision: str | None = None,
    ) -> dict[str, Any]:
        query: dict[str, str] = {}
        if resource_id is not None:
            query["resource_id"] = resource_id
        if decision is not None:
            query["decision"] = decision
        return self._send_json(self._workspace_url("/proposals", query or None), method="GET")

    def get_proposal(self, proposal_id: str) -> dict[str, Any]:
        return self._send_json(self._workspace_url(f"/proposals/{quote(proposal_id, safe='')}"), method="GET")

    def decide_proposal(
        self,
        proposal_id: str,
        digest: str,
        approved: bool,
        *,
        command_id: str | None = None,
    ) -> dict[str, Any]:
        body: dict[str, Any] = {"digest": digest, "approved": approved}
        if command_id is not None:
            body["command_id"] = command_id
        return self._send_json(
            self._workspace_url(f"/proposals/{quote(proposal_id, safe='')}/decision"),
            method="POST",
            payload=body,
        )

    def get_run(self, run_id: str) -> dict[str, Any]:
        return self._send_json(self._workspace_url(f"/runs/{quote(run_id, safe='')}"), method="GET")

    def resume_run(
        self,
        run_id: str,
        *,
        arguments_by_resource: dict[str, dict[str, Any]] | None = None,
        reread_only: bool = False,
    ) -> dict[str, Any]:
        body: dict[str, Any] = {"reread_only": reread_only}
        if arguments_by_resource is not None:
            body["arguments_by_resource"] = arguments_by_resource
        return self._send_json(
            self._workspace_url(f"/runs/{quote(run_id, safe='')}/resume"),
            method="POST",
            payload=body,
        )

    def open_chat_session(self, *, retention_seconds: int | None = None) -> dict[str, Any]:
        body: dict[str, Any] = {}
        if retention_seconds is not None:
            body["retention_seconds"] = retention_seconds
        return self._send_json(self._workspace_url("/chat/sessions"), method="POST", payload=body)

    def get_chat_session(self, session_id: str) -> dict[str, Any]:
        return self._send_json(self._workspace_url(f"/chat/sessions/{quote(session_id, safe='')}"), method="GET")

    def recover_chat_receipt(self, session_id: str, proposal_id: str) -> dict[str, Any]:
        """Resume from authorized snapshots without reissuing a decision, command or model turn."""
        session = self.get_chat_session(session_id).get("data")
        unavailable = OfficeProtocolError(404, {"code": "resource_unavailable"})
        if not isinstance(session, dict) or session.get("session_id") != session_id:
            raise unavailable
        calls = session.get("tool_calls")
        cursor = session.get("last_seq")
        if not isinstance(calls, list) or type(cursor) is not int or cursor < 0:
            raise unavailable
        visible = [
            call
            for call in calls
            if isinstance(call, dict)
            and not call.get("hidden")
            and call.get("proposal_id") == proposal_id
            and call.get("tool") in ("office.commit", "office.prepare")
        ]
        if not visible:
            raise unavailable
        proposal = self.get_proposal(proposal_id).get("data")
        if not isinstance(proposal, dict) or proposal.get("proposal_id") != proposal_id:
            raise unavailable
        execution = proposal.get("execution")
        approval = proposal.get("approval")
        resource = proposal.get("resource")
        if not isinstance(execution, dict) or not isinstance(approval, dict) or not isinstance(resource, dict):
            raise unavailable
        command = execution.get("command_id")
        receipt = execution.get("receipt_id")
        resource_id = resource.get("resource_id")
        if (
            not isinstance(resource_id, str)
            or not resource_id
            or any(
                call.get("resource_id") != resource_id
                or call.get("command_id") not in (None, command)
                or call.get("receipt_id") not in (None, receipt)
                for call in visible
            )
        ):
            raise unavailable
        owner = execution.get("owner_status")
        human = approval.get("human_status")
        if owner == "committed" and (
            not isinstance(receipt, str)
            or not receipt
            or not isinstance(command, str)
            or not command
            or human not in ("approved", "automatic")
        ):
            raise unavailable
        proof = proposal.get("verification")
        verified = owner == "committed" and (
            (isinstance(proof, dict) and proof.get("mode") == "at_commit" and proof.get("status") == "passed")
            or any(call.get("receipt_id") == receipt and call.get("receipt_verified") is True for call in visible)
        )
        return {
            "session_id": session_id,
            "last_seq": cursor,
            "proposal_id": proposal_id,
            "resource_id": resource_id,
            "human_status": human,
            "owner_status": owner,
            "verified": verified,
            "command_id": command if human in ("approved", "automatic") else None,
            "receipt_id": receipt if owner == "committed" else None,
        }

    def post_chat_message(
        self,
        session_id: str,
        message_id: str,
        content: str,
        resource_ids: list[str],
        *,
        selection: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        body: dict[str, Any] = {
            "message_id": message_id,
            "content": content,
            "resource_ids": resource_ids,
        }
        if selection is not None:
            body["selection"] = selection
        return self._send_json(
            self._workspace_url(f"/chat/sessions/{quote(session_id, safe='')}/messages"),
            method="POST",
            payload=body,
        )

    def _open_chat_event_stream(self, session_id: str, cursor: int) -> http.client.HTTPResponse:
        url = self._workspace_url(
            f"/chat/sessions/{quote(session_id, safe='')}/events",
            {"cursor": str(cursor)},
        )
        headers = {
            "Accept": "text/event-stream",
            "Last-Event-ID": str(cursor),
            **self._credentials_provider(),
        }
        req = Request(url, headers=headers, method="GET")  # noqa: S310 -- http(s) enforced in __init__
        try:
            with _transport_errors("SSE"):
                resp: http.client.HTTPResponse = self._opener.open(req, timeout=self._timeout)
                return resp
        except HTTPError as exc:
            text = _drain(exc).decode("utf-8", errors="replace")
            try:
                body: Any = json.loads(text)
            except ValueError:
                body = text
            raise OfficeProtocolError(exc.code, body) from exc

    def stream_chat_events(self, session_id: str, *, cursor: int = 0) -> Iterator[dict[str, Any]]:
        resp = self._open_chat_event_stream(session_id, cursor)
        decoder = _SseDecoder()
        try:
            while raw_line := resp.readline():
                if (event := decoder.feed(raw_line)) is not None:
                    yield event
            if (event := decoder.finish()) is not None:
                yield event
        finally:
            resp.close()


class AsyncOfficeClient:
    """Asyncio stdlib wrapper over OfficeClient using asyncio.to_thread without extra dependencies."""

    def __init__(
        self,
        endpoint: str,
        credentials_provider: Callable[[], dict[str, str] | Awaitable[dict[str, str]]],
        timeout: float = 10.0,
        *,
        workspace_endpoint: str | None = None,
        capabilities_endpoint: str | None = None,
        max_retries: int = 2,
        retry_backoff: float = 0.1,
    ) -> None:
        self._credentials_provider = credentials_provider
        self._sync = OfficeClient(
            endpoint=endpoint,
            credentials_provider=dict,
            timeout=timeout,
            workspace_endpoint=workspace_endpoint,
            capabilities_endpoint=capabilities_endpoint,
            max_retries=max_retries,
            retry_backoff=retry_backoff,
        )
        self._max_retries = max(0, max_retries)
        self._retry_backoff = max(0.0, retry_backoff)

    async def __aenter__(self) -> AsyncOfficeClient:
        return self

    async def __aexit__(self, *_args: object) -> None:
        return None

    async def _resolve_headers(self) -> dict[str, str]:
        result = self._credentials_provider()
        if inspect.isawaitable(result):
            return await result
        return result

    async def _call[**P, R](
        self,
        method: Callable[Concatenate[OfficeClient, P], R],
        *args: P.args,
        **kwargs: P.kwargs,
    ) -> R:
        """Run a sync client method in a worker thread with credentials resolved for this call only.

        Every call gets its own credential-bound copy of the sync client: swapping the provider on
        one shared client let a concurrent task's worker thread send another caller's credentials.
        """
        client = self._sync._with_credentials(await self._resolve_headers())
        return await asyncio.to_thread(method, client, *args, **kwargs)

    async def capabilities(
        self,
        resource_id: str,
        *,
        schema_for: str | None = None,
    ) -> dict[str, Any] | None:
        return await self._call(OfficeClient.capabilities, resource_id, schema_for=schema_for)

    @staticmethod
    def available_commands(caps: dict[str, Any], supported: Collection[str]) -> list[str]:
        return OfficeClient.available_commands(caps, supported)

    async def call(self, operation: str, payload_input: dict[str, Any], *, version: int = 1) -> dict[str, Any]:
        return await self._call(OfficeClient.call, operation, payload_input, version=version)

    async def search(
        self,
        query: str,
        *,
        resource_type: str | None = None,
        limit: int | None = None,
        cursor: str | None = None,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.search,
            query,
            resource_type=resource_type,
            limit=limit,
            cursor=cursor,
        )

    async def read(
        self,
        resource_id: str,
        selector: dict[str, Any],
        *,
        limit: int | None = None,
        cursor: str | None = None,
        after_receipt: str | None = None,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.read,
            resource_id,
            selector,
            limit=limit,
            cursor=cursor,
            after_receipt=after_receipt,
        )

    async def describe(self, resource_id: str, command: str) -> dict[str, Any]:
        return await self._call(OfficeClient.describe, resource_id, command)

    async def prepare(
        self,
        resource_id: str,
        command: str,
        read_token: str,
        arguments: dict[str, Any],
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.prepare,
            resource_id,
            command,
            read_token,
            arguments,
        )

    async def prepare_comment(
        self,
        resource_id: str,
        read_token: str,
        block_id: str,
        body: str,
        *,
        parent_id: str | None = None,
        excerpt: str | None = None,
        citation: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        """Async wrapper for `OfficeClient.prepare_comment`."""
        return await self._call(
            OfficeClient.prepare_comment,
            resource_id,
            read_token,
            block_id,
            body,
            parent_id=parent_id,
            excerpt=excerpt,
            citation=citation,
        )

    @staticmethod
    def search_citations(reply: dict[str, Any]) -> dict[str, list[dict[str, Any]]]:
        """Extract `search_citations` `matches` per resource_id from an `office.search` response."""
        return OfficeClient.search_citations(reply)

    async def commit(
        self,
        resource_id: str,
        proposal_id: str,
        digest: str,
        command_id: str | None = None,
        *,
        max_retries: int | None = None,
        retry_backoff: float | None = None,
    ) -> dict[str, Any]:
        resolved_command_id = command_id if command_id is not None else f"cmd-{uuid.uuid4()}"
        retries = self._max_retries if max_retries is None else max(0, max_retries)
        backoff = self._retry_backoff if retry_backoff is None else max(0.0, retry_backoff)
        payload = {
            "resource_id": resource_id,
            "proposal_id": proposal_id,
            "digest": digest,
            "command_id": resolved_command_id,
        }

        sends_left = 1 + retries
        next_op = "commit"
        last_res: dict[str, Any] | None = None
        last_exc: TimeoutError | ConnectionError | None = None
        attempt = 0

        while sends_left > 0:
            sends_left -= 1
            if next_op == "commit":
                try:
                    res = await self.call("office.commit", payload)
                except (TimeoutError, ConnectionError) as exc:
                    last_exc = exc
                    last_res = None
                    next_op = "status"
                else:
                    if not _is_error(res, "temporarily_unavailable"):
                        return OfficeCommitReply(res, command_id=resolved_command_id, resource_id=resource_id)
                    last_res = res
                    last_exc = None
                    next_op = "status"
            else:
                try:
                    status_res = await self.status(resource_id, resolved_command_id)
                except (TimeoutError, ConnectionError) as exc:
                    last_exc = exc
                    last_res = None
                    next_op = "status"
                else:
                    outcome = _classify_status_outcome(status_res)
                    if outcome == "return":
                        return OfficeCommitReply(status_res, command_id=resolved_command_id, resource_id=resource_id)
                    last_res = status_res
                    last_exc = None
                    next_op = "commit" if outcome == "retry_commit" else "status"

            if sends_left > 0:
                await asyncio.sleep(_retry_delay(backoff, attempt))
                attempt += 1

        if last_res is not None:
            return OfficeCommitReply(last_res, command_id=resolved_command_id, resource_id=resource_id)
        if last_exc is None:
            raise RuntimeError("commit failed")
        last_exc.office_command_id = resolved_command_id  # type: ignore[union-attr]
        last_exc.office_resource_id = resource_id  # type: ignore[union-attr]
        raise last_exc

    async def status(self, resource_id: str, command_id: str) -> dict[str, Any]:
        return await self._call(OfficeClient.status, resource_id, command_id)

    async def resume(self, resource_id: str, command_id: str) -> dict[str, Any]:
        return await self.status(resource_id, command_id)

    async def verify(self, resource_id: str, receipt_id: str, mode: str = "at_commit") -> dict[str, Any]:
        return await self._call(OfficeClient.verify, resource_id, receipt_id, mode)

    async def list_proposals(
        self,
        *,
        resource_id: str | None = None,
        decision: str | None = None,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.list_proposals,
            resource_id=resource_id,
            decision=decision,
        )

    async def get_proposal(self, proposal_id: str) -> dict[str, Any]:
        return await self._call(OfficeClient.get_proposal, proposal_id)

    async def decide_proposal(
        self,
        proposal_id: str,
        digest: str,
        approved: bool,
        *,
        command_id: str | None = None,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.decide_proposal,
            proposal_id,
            digest,
            approved,
            command_id=command_id,
        )

    async def get_run(self, run_id: str) -> dict[str, Any]:
        return await self._call(OfficeClient.get_run, run_id)

    async def resume_run(
        self,
        run_id: str,
        *,
        arguments_by_resource: dict[str, dict[str, Any]] | None = None,
        reread_only: bool = False,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.resume_run,
            run_id,
            arguments_by_resource=arguments_by_resource,
            reread_only=reread_only,
        )

    async def open_chat_session(self, *, retention_seconds: int | None = None) -> dict[str, Any]:
        return await self._call(OfficeClient.open_chat_session, retention_seconds=retention_seconds)

    async def get_chat_session(self, session_id: str) -> dict[str, Any]:
        return await self._call(OfficeClient.get_chat_session, session_id)

    async def recover_chat_receipt(self, session_id: str, proposal_id: str) -> dict[str, Any]:
        return await self._call(OfficeClient.recover_chat_receipt, session_id, proposal_id)

    async def post_chat_message(
        self,
        session_id: str,
        message_id: str,
        content: str,
        resource_ids: list[str],
        *,
        selection: dict[str, Any] | None = None,
    ) -> dict[str, Any]:
        return await self._call(
            OfficeClient.post_chat_message,
            session_id,
            message_id,
            content,
            resource_ids,
            selection=selection,
        )

    async def stream_chat_events(self, session_id: str, *, cursor: int = 0) -> AsyncIterator[dict[str, Any]]:
        client = self._sync._with_credentials(await self._resolve_headers())
        resp = await asyncio.to_thread(client._open_chat_event_stream, session_id, cursor)
        decoder = _SseDecoder()
        try:
            while raw_line := await asyncio.to_thread(resp.readline):
                if (event := decoder.feed(raw_line)) is not None:
                    yield event
            if (event := decoder.finish()) is not None:
                yield event
        finally:
            await asyncio.to_thread(resp.close)
