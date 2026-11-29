from __future__ import annotations

import asyncio
import json
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs, urlparse

from vaulter_office import AsyncOfficeClient, OfficeClient, OfficeDiscoveryError, OfficeProtocolError


class _DiscoveryServer:
    def __init__(self) -> None:
        self.requests: list[tuple[str, str]] = []
        self.mode = "ok"

        server_ref = self

        class Handler(BaseHTTPRequestHandler):
            def log_message(self, format: str, *args: object) -> None:  # noqa: A002
                return

            def do_GET(self) -> None:  # noqa: N802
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
                        "selectors": ["sheet_catalog", "sheet_table", "sheet_range"],
                        "commands": ["sheet.fill_formula@1", "sheet.fill_formula@2"],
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
                    if schema_for is not None:
                        data["input_schema"] = {"type": "object", "properties": {"resource_id": {"type": "string"}}}
                    self._send(200, {"Vaulter-Office-Discovery": "1"}, json.dumps({"data": data}).encode())
                elif server_ref.mode == "old_404":
                    self._send(404, {}, json.dumps({"message": "Not Found"}).encode())
                elif server_ref.mode == "marked_404":
                    self._send(
                        404,
                        {"Vaulter-Office-Discovery": "1"},
                        json.dumps({"error": {"code": "resource_unavailable", "retryable": False, "next_action": "stop"}}).encode(),
                    )
                elif server_ref.mode == "stripped_404":
                    self._send(
                        404,
                        {},
                        json.dumps({"error": {"code": "resource_unavailable", "retryable": False, "next_action": "stop"}}).encode(),
                    )
                elif server_ref.mode == "marked_html_404":
                    self._send(404, {"Vaulter-Office-Discovery": "1"}, b"<html>404</html>")
                elif server_ref.mode == "unauth_401":
                    self._send(401, {}, b"Unauthorized")

            def do_POST(self) -> None:  # noqa: N802
                server_ref.requests.append(("POST", self.path))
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
        host, port = self.httpd.server_address
        return f"http://{host}:{port}/api/vaulter-ai/v1/operations"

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
        self.assertIn("sheet_range", caps["selectors"])
        self.assertIn("input_schema", caps)

        async_caps = asyncio.run(self.async_client.capabilities("book-17"))
        self.assertIsNotNone(async_caps)
        assert async_caps is not None
        self.assertEqual(async_caps["limits"]["range_max_cells"], 100)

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


if __name__ == "__main__":
    unittest.main()
