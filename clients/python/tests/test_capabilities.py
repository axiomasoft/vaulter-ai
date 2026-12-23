from __future__ import annotations

import asyncio
import json
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from vaulter_office import AsyncOfficeClient, OfficeClient, OfficeDiscoveryError, OfficeProtocolError


class _DiscoveryServer:
    def __init__(self) -> None:
        self.requests: list[tuple[str, str]] = []
        self.mode = "ok"
        self.document: dict[str, object] | None = None

        server_ref = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, format: str, *args: object) -> None:  # noqa: A002
                return

            def do_GET(self) -> None:
                server_ref.requests.append(("GET", self.path))
                parsed = urlparse(self.path)
                qs = parse_qs(parsed.query)
                rid = qs.get("resource_id", [""])[0]
                schema_for = qs.get("schema_for", [None])[0]

                if server_ref.mode == "ok":
                    data: dict[str, object] = {
                        "version": 1,
                        "resource_id": rid,
                        "resource_type": "sheet",
                        "write_mode": "snapshot",
                        "read_only": False,
                        "selectors": ["sheet_catalog", "sheet_table", "sheet_range"],
                        "commands": ["sheet.fill_formula@1", "sheet.fill_formula@2"],
                        "command_permissions": {"sheet.fill_formula@1": "edit", "sheet.fill_formula@2": "edit"},
                        "operations": [
                            "office.read",
                            "office.describe",
                            "office.prepare",
                            "office.commit",
                            "office.status",
                            "office.verify",
                        ],
                        "limits": {
                            "read_max_rows": 20,
                            "read_max_bytes": 16384,
                            "range_max_cells": 100,
                        },
                    }
                    if server_ref.document is not None:
                        data = server_ref.document.copy()
                    if schema_for is not None:
                        data["input_schema"] = {"type": "object", "properties": {"resource_id": {"type": "string"}}}
                    self._send(200, {"Vaulter-Office-Discovery": "1"}, json.dumps({"data": data}).encode())
                elif server_ref.mode == "old_404":
                    self._send(404, {}, json.dumps({"message": "Not Found"}).encode())
                elif server_ref.mode == "marked_404":
                    err_body = {"error": {"code": "resource_unavailable", "retryable": False, "next_action": "stop"}}
                    self._send(404, {"Vaulter-Office-Discovery": "1"}, json.dumps(err_body).encode())
                elif server_ref.mode == "stripped_404":
                    err_body = {"error": {"code": "resource_unavailable", "retryable": False, "next_action": "stop"}}
                    self._send(404, {}, json.dumps(err_body).encode())
                elif server_ref.mode == "marked_html_404":
                    self._send(404, {"Vaulter-Office-Discovery": "1"}, b"<html>404</html>")
                elif server_ref.mode == "unauth_401":
                    self._send(401, {}, b"Unauthorized")

            def do_POST(self) -> None:
                length = int(self.headers.get("Content-Length", "0"))
                raw = self.rfile.read(length) if length > 0 else b"{}"
                decoded = json.loads(raw.decode("utf-8"))
                server_ref.requests.append(("POST", self.path))
                op = decoded.get("operation")
                inp = decoded.get("input", {})
                if op == "office.read" and inp.get("selector") == {"kind": "text_outline"}:
                    self._send(200, {}, json.dumps({"version": 1, "operation": op, "ok": True, "result": {}}).encode())
                    return
                if op == "office.prepare":
                    self._send(
                        200,
                        {},
                        json.dumps(
                            {
                                "version": 1,
                                "operation": "office.prepare",
                                "ok": True,
                                "result": {
                                    "proposal_id": "prop-cmt-1",
                                    "digest": "c" * 64,
                                    "command": inp.get("command"),
                                    "echo_arguments": inp.get("arguments"),
                                },
                            }
                        ).encode("utf-8"),
                    )
                    return
                if op == "office.search":
                    self._send(
                        200,
                        {},
                        json.dumps(
                            {
                                "version": 1,
                                "operation": "office.search",
                                "ok": True,
                                "result": {
                                    "items": [
                                        {
                                            "resource_id": "doc-1",
                                            "resource_type": "text",
                                            "title": "Contract",
                                            "matches": [
                                                {
                                                    "kind": "document_block",
                                                    "block_id": "p42",
                                                    "snippet": "Matched term",
                                                    "ordinal": 1,
                                                }
                                            ],
                                        },
                                        {
                                            "resource_id": "sheet-1",
                                            "resource_type": "sheet",
                                            "title": "Budget",
                                        },
                                    ],
                                    "truncated": False,
                                    "next_cursor": None,
                                },
                            }
                        ).encode("utf-8"),
                    )
                    return
                self._send(500, {}, b"{}")

            def _send(self, status: int, headers: dict[str, str], body: bytes) -> None:
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                for k, v in headers.items():
                    self.send_header(k, v)
                self.end_headers()
                self.wfile.write(body)

        self.httpd = HTTPServer(("127.0.0.1", 0), Handler)
        self.thread = threading.Thread(target=self.httpd.serve_forever, daemon=True)
        self.thread.start()

    @property
    def base_url(self) -> str:
        return f"http://127.0.0.1:{self.httpd.server_port}/api/vaulter-ai/v1/operations"

    def close(self) -> None:
        self.httpd.shutdown()
        self.httpd.server_close()


class CapabilitiesClientTest(unittest.TestCase):
    def setUp(self) -> None:
        self.server = _DiscoveryServer()
        self.client = OfficeClient(self.server.base_url, lambda: {"Authorization": "Bearer tok"})
        self.async_client = AsyncOfficeClient(self.server.base_url, lambda: {"Authorization": "Bearer tok"})

    def tearDown(self) -> None:
        self.server.close()

    def test_200_capabilities_sync_and_async(self) -> None:
        caps = self.client.capabilities("book-17", schema_for="office.read")
        self.assertIsNotNone(caps)
        assert caps is not None
        self.assertEqual(caps["resource_id"], "book-17")
        self.assertEqual(caps["write_mode"], "snapshot")
        self.assertFalse(caps["read_only"])
        self.assertEqual(caps["command_permissions"], {"sheet.fill_formula@1": "edit", "sheet.fill_formula@2": "edit"})
        self.assertIn("sheet_range", caps["selectors"])
        self.assertIn("input_schema", caps)

        async_caps = asyncio.run(self.async_client.capabilities("book-17"))
        self.assertIsNotNone(async_caps)
        assert async_caps is not None
        self.assertEqual(async_caps["limits"]["range_max_cells"], 100)

    def test_text_capabilities_per_role_and_write_mode(self) -> None:
        matrix = json.loads(
            (Path(__file__).resolve().parents[3] / "tests/Fixtures/resource-capabilities-v1.json").read_text()
        )
        supported = ["text.replace_exact@1", "text.add_comment@1", "sheet.fill_formula@2"]
        for case in matrix["cases"]:
            with self.subTest(role=case["role"], mode=case["mode"]):
                expected = matrix["base"] | matrix["responses"][case["response"]]
                self.server.document = expected | {"future_extension": {"v": 2}}
                caps = self.client.capabilities("memo-1")
                assert caps is not None
                self.assertEqual(caps, self.server.document)
                self.assertEqual(self.client.available_commands(caps, supported), expected["commands"])
                self.assertEqual(self.async_client.available_commands(caps, supported), expected["commands"])

        editable = matrix["base"] | matrix["responses"]["edit"]
        self.server.document = editable | {"commands": ["text.replace_exact@9"]}
        caps = asyncio.run(self.async_client.capabilities("memo-1"))
        assert caps is not None
        self.assertEqual(self.client.available_commands(caps, supported), [])
        self.assertTrue(self.client.read("memo-1", {"kind": caps["selectors"][0]})["ok"])
        self.assertEqual(self.server.requests[-1][0], "POST")
        for update in (
            {"write_mode": "read_only"},
            {"read_only": True},
            {"write_mode": "future"},
            {"operations": ["office.read"]},
            {"version": 2},
        ):
            self.assertEqual(self.client.available_commands(editable | update, supported), [])
        for bad in ({"commands": [1]}, {"approval": False}, {"command_permissions": {"command": [1]}}):
            self.server.document = editable | bad
            with self.assertRaises(OfficeProtocolError):
                self.client.capabilities("memo-1")

    def test_404_variants_and_401_no_fallback(self) -> None:
        self.server.mode = "old_404"
        self.assertIsNone(self.client.capabilities("book-17"))
        self.assertEqual(len(self.server.requests), 1)
        self.assertEqual(self.server.requests[0][0], "GET")

        for mode in ("marked_404", "stripped_404"):
            self.server.requests.clear()
            self.server.mode = mode
            with self.assertRaises(OfficeDiscoveryError) as ctx:
                self.client.capabilities("book-17", schema_for="office.commit")
            self.assertEqual(ctx.exception.status, 404)
            self.assertEqual(ctx.exception.code, "resource_unavailable")
            self.assertFalse(ctx.exception.retryable)
            self.assertEqual(ctx.exception.next_action, "stop")
            self.assertEqual(len(self.server.requests), 1)

        for mode, expected_status in (("marked_html_404", 404), ("unauth_401", 401)):
            self.server.requests.clear()
            self.server.mode = mode
            with self.assertRaises(OfficeProtocolError) as ctx2:
                self.client.capabilities("book-17")
            self.assertNotIsInstance(ctx2.exception, OfficeDiscoveryError)
            self.assertEqual(ctx2.exception.status, expected_status)
            self.assertEqual(len(self.server.requests), 1)

    def test_prepare_comment_and_search_citations_sync_and_async(self) -> None:
        citation = {
            "kind": "sheet_ref",
            "resource_id": "sheet-9",
            "sheet_id": "s1",
            "table_id": "t1",
            "row_id": "r1",
            "column_id": "c1",
            "revision_marker": {"generation": 1, "position": 2},
        }
        prep = self.client.prepare_comment(
            "doc-1",
            "rtok-1",
            "p42",
            "Review figure",
            parent_id="c-parent",
            excerpt="450",
            citation=citation,
        )
        self.assertTrue(prep["ok"])
        self.assertEqual(prep["result"]["command"], "text.add_comment@1")
        self.assertEqual(prep["result"]["echo_arguments"]["citation"], citation)
        self.assertEqual(prep["result"]["echo_arguments"]["parent_id"], "c-parent")

        search_reply = self.client.search("term")
        citations = OfficeClient.search_citations(search_reply)
        self.assertEqual(list(citations.keys()), ["doc-1"])
        self.assertEqual(citations["doc-1"][0]["block_id"], "p42")

        async def _check_async() -> None:
            aprep = await self.async_client.prepare_comment("doc-1", "rtok-1", "p42", "Async comment")
            self.assertTrue(aprep["ok"])
            self.assertEqual(aprep["result"]["command"], "text.add_comment@1")
            asearch = await self.async_client.search("term")
            self.assertEqual(AsyncOfficeClient.search_citations(asearch)["doc-1"][0]["block_id"], "p42")

        asyncio.run(_check_async())

    def test_host_capabilities_fixture_orders_and_mandate(self) -> None:
        fixture = json.loads(
            (Path(__file__).resolve().parents[3] / "tests/Fixtures/host-capabilities.json").read_text()
        )
        supported = ["text.replace_exact@1", "text.add_comment@1"]
        for order in fixture["orders"]:
            by_id = {}
            for rid in order:
                res = fixture["resources"][rid]
                expected = res["expected"]
                by_id[rid] = {
                    "version": 1,
                    "resource_id": rid,
                    "resource_type": res["resource_type"],
                    "selectors": ["text_outline", "text_block"],
                    "limits": {"read_max_rows": 20, "read_max_bytes": 16384, "range_max_cells": None},
                    **expected,
                }
            self.assertEqual(
                self.client.available_commands(by_id["D1"], supported),
                fixture["resources"]["D1"]["expected"]["commands"],
            )
            self.assertEqual(self.async_client.available_commands(by_id["D2"], supported), [])
            self.assertNotIn("office.prepare", by_id["D2"]["operations"])


if __name__ == "__main__":
    unittest.main()
