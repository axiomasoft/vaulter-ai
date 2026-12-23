"""Transport boundaries: every failure surfaces as OfficeProtocolError, TimeoutError or ConnectionError."""

from __future__ import annotations

import socket
import time
import unittest

from support import LoopbackServer, Recorded, Reply

from vaulter_office import OfficeClient, OfficeProtocolError


def _client(server: LoopbackServer, timeout: float = 5.0) -> OfficeClient:
    return OfficeClient(server.operations_url, lambda: {"Authorization": "Bearer t"}, timeout=timeout)


def _unused_port() -> int:
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port: int = sock.getsockname()[1]
        return port


class EndpointValidationTest(unittest.TestCase):
    def test_only_absolute_http_urls_are_accepted(self) -> None:
        for endpoint in (
            "file:///etc/passwd",
            "ftp://host/ops",
            "data:,{}",
            "/api/vaulter-ai/v1/operations",
            "localhost",
        ):
            with self.subTest(endpoint=endpoint), self.assertRaisesRegex(ValueError, "absolute http"):
                OfficeClient(endpoint, dict)
        with self.assertRaisesRegex(ValueError, "absolute http"):
            OfficeClient("https://office.example/api/vaulter-ai/v1/operations", dict, workspace_endpoint="file:///tmp")
        OfficeClient("https://office.example/api/vaulter-ai/v1/operations", dict)


class ResponseBodyTest(unittest.TestCase):
    def assert_protocol_error(self, reply: Reply, status: int, body: object) -> None:
        with LoopbackServer(lambda _r: reply) as server, self.assertRaises(OfficeProtocolError) as ctx:
            _client(server).search("q")
        self.assertEqual(ctx.exception.status, status)
        self.assertEqual(ctx.exception.body, body)

    def test_html_success_page_is_a_protocol_error(self) -> None:
        self.assert_protocol_error(
            Reply(body=b"<html>proxy</html>", content_type="text/html"), 200, "<html>proxy</html>"
        )

    def test_invalid_utf8_is_a_protocol_error(self) -> None:
        self.assert_protocol_error(Reply(body=b'{"ok": "\xff"}'), 200, '{"ok": "\ufffd"}')

    def test_json_that_is_not_an_object_is_a_protocol_error(self) -> None:
        self.assert_protocol_error(Reply.json([1, 2]), 200, [1, 2])

    def test_non_json_gateway_error_is_a_protocol_error(self) -> None:
        self.assert_protocol_error(
            Reply(status=502, body=b"Bad Gateway", content_type="text/plain"), 502, "Bad Gateway"
        )

    def test_json_error_envelope_is_returned_to_the_caller(self) -> None:
        envelope = {"ok": False, "error": {"code": "invalid_input"}}
        with LoopbackServer(lambda _r: Reply.json(envelope, status=422)) as server:
            self.assertEqual(_client(server).search("q"), envelope)


class TransportFailureTest(unittest.TestCase):
    def test_refused_connection_is_a_connection_error(self) -> None:
        client = OfficeClient(f"http://127.0.0.1:{_unused_port()}/api/vaulter-ai/v1/operations", dict)
        with self.assertRaisesRegex(ConnectionError, "Office HTTP transport error"):
            client.search("q")
        with self.assertRaisesRegex(ConnectionError, "Office SSE transport error"):
            next(client.stream_chat_events("s-1"))

    def test_slow_server_is_a_timeout(self) -> None:
        def slow(_request: Recorded) -> Reply:
            time.sleep(0.5)
            return Reply.json({"ok": True})

        with LoopbackServer(slow) as server, self.assertRaisesRegex(TimeoutError, "Office HTTP request timed out"):
            _client(server, timeout=0.1).search("q")

    def test_sse_http_error_carries_the_decoded_envelope(self) -> None:
        envelope = {"ok": False, "error": {"code": "resource_unavailable"}}
        with (
            LoopbackServer(lambda _r: Reply.json(envelope, status=404)) as server,
            self.assertRaises(OfficeProtocolError) as ctx,
        ):
            next(_client(server).stream_chat_events("s-1"))
        self.assertEqual(ctx.exception.status, 404)
        self.assertEqual(ctx.exception.body, envelope)

    def test_commit_status_first_budget_and_command_id_recovery(self) -> None:
        unavailable = {
            "ok": False,
            "error": {"code": "temporarily_unavailable", "retryable": True, "next_action": "retry_read"},
        }
        committed = {"ok": True, "result": {"command_id": "unused", "state": "committed", "receipt_id": "rcpt-9"}}
        replies = iter(
            [
                Reply.json(unavailable),
                Reply.json(unavailable),
                Reply.json(committed),
            ]
        )
        with LoopbackServer(lambda _r: next(replies)) as server:
            client = OfficeClient(server.operations_url, dict, max_retries=1, retry_backoff=0.0)
            reply = client.commit("doc-1", "p-1", "d" * 64)
            self.assertEqual([r.body["operation"] for r in server.requests], ["office.commit", "office.status"])
            cmd_id = OfficeClient.command_id_for(reply)
            self.assertEqual(server.requests[0].body["input"]["command_id"], cmd_id)
            self.assertEqual(server.requests[1].body["input"]["command_id"], cmd_id)
            recovered = client.resume("doc-1", cmd_id)
            self.assertEqual(recovered["result"]["receipt_id"], "rcpt-9")

        with self.assertRaises(ValueError):
            OfficeClient.command_id_for({"ok": False, "error": {"code": "temporarily_unavailable"}})

    def test_commit_max_retries_zero_sends_once_and_attaches_command_id_on_timeout(self) -> None:
        def slow(_request: Recorded) -> Reply:
            time.sleep(0.3)
            return Reply.json({"ok": True})

        with LoopbackServer(slow) as server, self.assertRaises(TimeoutError) as ctx:
            OfficeClient(server.operations_url, dict, timeout=0.05, max_retries=0).commit("doc-1", "p-1", "d" * 64)

        self.assertEqual(len(server.requests), 1)
        self.assertEqual(getattr(ctx.exception, "office_resource_id", None), "doc-1")
        self.assertEqual(
            getattr(ctx.exception, "office_command_id", None),
            server.requests[0].body["input"]["command_id"],
        )

    def test_status_does_not_trigger_repeat_commit(self) -> None:
        committed = {
            "ok": True,
            "result": {"command_id": "cmd-ai03-1", "state": "committed", "receipt_id": "rcpt-ai03"},
        }
        with LoopbackServer(lambda _r: Reply.json(committed)) as server:
            client = OfficeClient(server.operations_url, dict, max_retries=2, retry_backoff=0.0)
            result = client.status("doc-1", "cmd-ai03-1")
            self.assertEqual(result["result"]["receipt_id"], "rcpt-ai03")
            self.assertEqual([r.body["operation"] for r in server.requests], ["office.status"])
            self.assertEqual(server.requests[0].body["input"], {"resource_id": "doc-1", "command_id": "cmd-ai03-1"})


if __name__ == "__main__":
    unittest.main()
