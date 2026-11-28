#!/usr/bin/env python3
"""Synthetic regression-detection tests verifying agentools_http_recovery catches both injected regressions."""

from __future__ import annotations

import http.server
import json
import os
import sys
import threading
import unittest
import urllib.parse
import uuid
from typing import Any

sys.path.insert(0, os.path.dirname(__file__))
import agentools_http_recovery as recovery  # noqa: E402


class SyntheticStandState:
    def __init__(self, leak_on_revoked: bool = False, double_write_after_approval: bool = False) -> None:
        self.leak_on_revoked = leak_on_revoked
        self.double_write_after_approval = double_write_after_approval
        self.seq = 0
        self.docs: dict[str, dict[str, Any]] = {}
        self.tokens: dict[str, tuple[str, str]] = {}
        self.runs: dict[str, dict[str, Any]] = {}
        self.proposals: dict[str, dict[str, Any]] = {}
        self.routes: dict[str, dict[str, Any]] = {}
        self.revoked_writers: set[str] = set()

    def seed(self) -> dict[str, Any]:
        self.seq += 1
        res_id = str(uuid.uuid4())
        owner_id = self.seq
        writer_id = self.seq * 10 + 1
        reviewer_id = self.seq * 10 + 2
        reader_id = self.seq * 10 + 3
        wt = f'w-{self.seq}'
        vt = f'v-{self.seq}'
        rt = f'r-{self.seq}'
        self.tokens[wt] = ('writer', res_id)
        self.tokens[vt] = ('reviewer', res_id)
        self.tokens[rt] = ('reader', res_id)
        self.docs[res_id] = {
            'revision': 1,
            'p42_text': '😀 Pay within 15 working days.',
            'proposals': [],
            'prep_steps': {},
            'commit_steps': {},
            'text_command_count': 0,
            'outbox_commit_count': 0,
        }
        return {
            'resource_id': res_id,
            'owner_id': owner_id,
            'writer_user_id': writer_id,
            'reviewer_user_id': reviewer_id,
            'reader_user_id': reader_id,
            'writer_token': wt,
            'reviewer_token': vt,
            'reader_token': rt,
        }


def make_handler(state: SyntheticStandState) -> type[http.server.BaseHTTPRequestHandler]:
    class Handler(http.server.BaseHTTPRequestHandler):
        def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
            return

        def _send(self, code: int, payload: dict[str, Any]) -> None:
            raw = json.dumps(payload).encode('utf-8')
            self.send_response(code)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Content-Length', str(len(raw)))
            self.end_headers()
            self.wfile.write(raw)

        def _read_json(self) -> dict[str, Any]:
            length = int(self.headers.get('Content-Length', '0'))
            raw = self.rfile.read(length) if length > 0 else b'{}'
            return json.loads(raw.decode('utf-8')) if raw else {}

        def _actor(self) -> tuple[str, str] | None:
            auth = self.headers.get('Authorization', '')
            if not auth.startswith('Bearer '):
                return None
            return state.tokens.get(auth[7:])

        def do_GET(self) -> None:  # noqa: N802
            parsed = urllib.parse.urlparse(self.path)
            if parsed.path != '/_fixture/agentools/observe':
                self._send(404, {'error': 'not_found'})
                return
            q = urllib.parse.parse_qs(parsed.query)
            res_id = q.get('resource_id', [''])[0]
            doc = state.docs[res_id]
            run_id = q.get('run_id', [''])[0]
            prop_id = q.get('proposal_id', [''])[0]
            route = state.routes.get(prop_id)
            self._send(200, {
                'resource_id': res_id,
                'proposal_count': len(doc['proposals']),
                'proposal_ids': list(doc['proposals']),
                'prepare_step_finished_count': doc['prep_steps'].get(run_id, 0),
                'commit_step_count': doc['commit_steps'].get(run_id, 0),
                'text_command_count': doc['text_command_count'],
                'outbox_commit_count': doc['outbox_commit_count'],
                'owner_route': route,
                'revision': doc['revision'],
                'p42_text': doc['p42_text'],
            })

        def do_POST(self) -> None:  # noqa: N802
            parsed = urllib.parse.urlparse(self.path)
            body = self._read_json()

            if parsed.path == '/_fixture/seed':
                self._send(200, state.seed())
                return

            if parsed.path == '/_fixture/revoke':
                # Revoke writers for latest resource.
                for tok, (role, res_id) in list(state.tokens.items()):
                    if role == 'writer':
                        state.revoked_writers.add(tok)
                self._send(200, {'ok': True, 'revoked': 1})
                return

            if parsed.path == '/_fixture/agentools/runs':
                run_id = str(uuid.uuid4())
                state.runs[run_id] = {'resource_id': body['resource_id'], 'steps': {}}
                self._send(200, {'run_id': run_id, 'state': 'queued', 'channel': 'agentools'})
                return

            if parsed.path == '/_fixture/agentools/call':
                actor_info = self._actor()
                assert actor_info is not None
                role, _ = actor_info
                auth = self.headers.get('Authorization', '')[7:]
                tool = body['tool']
                args = body['arguments']
                action_key = body['action_key']
                run_id = body.get('run_id')
                res_id = args['resource_id']
                doc = state.docs[res_id]

                if tool == 'office_read':
                    self._send(200, {
                        'version': 1,
                        'operation': 'office.read',
                        'ok': True,
                        'result': {
                            'read_token': f'rt-{res_id}',
                            'marker': {'generation': 1, 'position': doc['revision']},
                            'data': {'kind': 'text_block', 'block_id': 'p42', 'text': doc['p42_text']},
                        },
                    })
                    return

                if tool == 'office_prepare':
                    if role == 'reader':
                        self._send(404, {
                            'version': 1,
                            'operation': 'office.prepare',
                            'ok': False,
                            'error': {'code': 'resource_unavailable', 'retryable': False, 'next_action': 'stop'},
                        })
                        return
                    run = state.runs[run_id]
                    if action_key in run['steps']:
                        self._send(200, {'version': 1, 'operation': 'office.prepare', 'ok': True, 'result': run['steps'][action_key]})
                        return
                    prop_id = str(uuid.uuid4())
                    digest = 'a' * 64
                    res = {'proposal_id': prop_id, 'digest': digest, 'approval': 'human'}
                    run['steps'][action_key] = res
                    doc['proposals'].append(prop_id)
                    doc['prep_steps'][run_id] = doc['prep_steps'].get(run_id, 0) + 1
                    state.proposals[prop_id] = {'resource_id': res_id, 'digest': digest, 'decision': 'pending'}
                    self._send(200, {'version': 1, 'operation': 'office.prepare', 'ok': True, 'result': res})
                    return

                if tool == 'office_commit':
                    if auth in state.revoked_writers:
                        if state.leak_on_revoked:
                            self._send(404, {
                                'version': 1,
                                'operation': 'office.commit',
                                'ok': False,
                                'error': {'code': 'resource_unavailable', 'retryable': False, 'next_action': 'stop'},
                                'content': doc['p42_text'],
                            })
                            return
                        self._send(404, {
                            'version': 1,
                            'operation': 'office.commit',
                            'ok': False,
                            'error': {'code': 'resource_unavailable', 'retryable': False, 'next_action': 'stop'},
                        })
                        return
                    prop_id = args['proposal_id']
                    prop = state.proposals[prop_id]
                    if prop['decision'] != 'approved':
                        self._send(409, {
                            'version': 1,
                            'operation': 'office.commit',
                            'ok': False,
                            'error': {'code': 'approval_required', 'retryable': False, 'next_action': 'await_approval'},
                        })
                        return
                    route = state.routes[prop_id]
                    self._send(200, {
                        'version': 1,
                        'operation': 'office.commit',
                        'ok': True,
                        'result': {
                            'state': 'committed',
                            'command_id': route['command_id'],
                            'receipt_id': route['receipt_id'],
                        },
                    })
                    return

            if parsed.path == '/_fixture/agentools/decide' or parsed.path.startswith('/office/proposals/'):
                actor_info = self._actor()
                assert actor_info is not None
                role, _ = actor_info
                if role != 'reviewer':
                    self._send(404, {
                        'version': 1,
                        'operation': 'office.commit',
                        'ok': False,
                        'error': {'code': 'resource_unavailable', 'retryable': False, 'next_action': 'stop'},
                    })
                    return
                if parsed.path.startswith('/office/proposals/'):
                    prop_id = parsed.path.split('/')[3]
                    cmd_id = f'k-async-commit-{prop_id[:8]}'
                else:
                    prop_id = body['proposal_id']
                    cmd_id = body['command_id']
                prop = state.proposals[prop_id]
                prop['decision'] = 'approved'
                doc = state.docs[prop['resource_id']]
                doc['text_command_count'] = 2 if state.double_write_after_approval else 1
                doc['outbox_commit_count'] = 1
                doc['revision'] += 1
                doc['p42_text'] = '😀 Pay within 30 working days.'
                for run in state.runs.values():
                    if run['resource_id'] == prop['resource_id']:
                        pass
                receipt_id = str(uuid.uuid4())
                state.routes[prop_id] = {'command_id': cmd_id, 'receipt_id': receipt_id, 'owner_key': 'documents.rich_text'}
                # Record 1 commit step on all runs for that resource.
                for rid, rdata in state.runs.items():
                    if rdata['resource_id'] == prop['resource_id']:
                        doc['commit_steps'][rid] = 1
                self._send(200, {'data': {'won': True}})
                return

            if parsed.path == '/api/vaulter-ai/v1/operations':
                self._send(200, {'version': 1, 'operation': 'office.verify', 'ok': True, 'result': {'outcome': 'passed'}})
                return

            self._send(404, {'error': 'unknown_route'})

    return Handler


class RegressionDetectionTest(unittest.TestCase):
    def _run_against_synthetic(self, state: SyntheticStandState) -> dict[str, Any]:
        srv = http.server.ThreadingHTTPServer(('127.0.0.1', 0), make_handler(state))
        thread = threading.Thread(target=srv.serve_forever, daemon=True)
        thread.start()
        try:
            port = srv.server_address[1]
            return recovery.run_recovery_suite(f'http://127.0.0.1:{port}', 'synthetic-fixture-token')
        finally:
            srv.shutdown()
            srv.server_close()
            thread.join(timeout=5.0)

    def test_clean_synthetic_stand_passes(self) -> None:
        summary = self._run_against_synthetic(SyntheticStandState())
        self.assertTrue(summary['ok'])
        self.assertEqual(summary['sync_mutation_count'], 1)
        self.assertEqual(summary['async_mutation_count'], 1)

    def test_detects_protected_field_leak_on_revoked_writer_replay(self) -> None:
        with self.assertRaises(AssertionError) as ctx:
            self._run_against_synthetic(SyntheticStandState(leak_on_revoked=True))
        self.assertIn('revoked-writer-replay', str(ctx.exception))

    def test_detects_double_owner_write_after_approval(self) -> None:
        with self.assertRaises(AssertionError) as ctx:
            self._run_against_synthetic(SyntheticStandState(double_write_after_approval=True))
        self.assertIn('post-approval owner-count check', str(ctx.exception))


if __name__ == '__main__':
    unittest.main()
