#!/usr/bin/env python3
"""Real HTTP recovery and ACL tests for the ai-agentools consumer stand."""

from __future__ import annotations

import http.client
import json
import os
import socket
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Callable


def _log_proxy_event(
    attempt: int,
    operation: str,
    upstream_status: int,
    bytes_forwarded: int,
    observation: dict[str, Any],
) -> None:
    record = {
        'attempt': attempt,
        'operation': operation,
        'upstream_status': upstream_status,
        'bytes_forwarded': bytes_forwarded,
        'observation': observation,
    }
    print('[agentools-proxy] ' + json.dumps(record, sort_keys=True), flush=True)


def http_json(
    method: str,
    url: str,
    payload: dict[str, Any] | None = None,
    headers: dict[str, str] | None = None,
    timeout: float = 30.0,
) -> tuple[int, str, dict[str, Any]]:
    data = None if payload is None else json.dumps(payload).encode('utf-8')
    req_headers = {'Accept': 'application/json'}
    if headers:
        req_headers.update(headers)
    if data is not None:
        req_headers['Content-Type'] = 'application/json'

    req = urllib.request.Request(url, data=data, headers=req_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            raw = resp.read().decode('utf-8')
            decoded = json.loads(raw) if raw else {}
            return resp.status, raw, decoded if isinstance(decoded, dict) else {'data': decoded}
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode('utf-8', errors='replace')
        try:
            decoded = json.loads(raw)
        except json.JSONDecodeError:
            decoded = {'raw': raw}
        return exc.code, raw, decoded if isinstance(decoded, dict) else {'data': decoded}


class LoopbackDropProxy:
    """Single-shot loopback HTTP reverse proxy that reads upstream 2xx, observes DB, and drops before first byte."""

    def __init__(
        self,
        upstream_host: str,
        upstream_port: int,
        attempt: int,
        operation: str,
        observer_fn: Callable[[int, dict[str, Any]], dict[str, Any]],
    ) -> None:
        self.upstream_host = upstream_host
        self.upstream_port = upstream_port
        self.attempt = attempt
        self.operation = operation
        self.observer_fn = observer_fn
        self.records: list[dict[str, Any]] = []
        self.error: BaseException | None = None
        self._sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        self._sock.bind(('127.0.0.1', 0))
        self._sock.listen(4)
        self.port = int(self._sock.getsockname()[1])
        self._thread: threading.Thread | None = None

    def __enter__(self) -> 'LoopbackDropProxy':
        self._thread = threading.Thread(target=self._serve_one, daemon=True)
        self._thread.start()
        return self

    def __exit__(self, exc_type: Any, exc: Any, tb: Any) -> None:
        if self._thread is not None:
            self._thread.join(timeout=15.0)
        self._sock.close()

    def base_url(self) -> str:
        return f'http://127.0.0.1:{self.port}'

    def _serve_one(self) -> None:
        conn, _ = self._sock.accept()
        try:
            buf = b''
            while b'\r\n\r\n' not in buf:
                chunk = conn.recv(65536)
                if not chunk:
                    raise RuntimeError('Client closed before sending full HTTP headers')
                buf += chunk

            header_bytes, rest = buf.split(b'\r\n\r\n', 1)
            lines = header_bytes.decode('latin-1').split('\r\n')
            method, path, _ = lines[0].split(' ', 2)
            req_headers: dict[str, str] = {}
            content_length = 0
            for line in lines[1:]:
                if ':' not in line:
                    continue
                k, v = line.split(':', 1)
                lk = k.strip().lower()
                if lk in ('host', 'connection', 'accept-encoding'):
                    continue
                req_headers[k.strip()] = v.strip()
                if lk == 'content-length':
                    content_length = int(v.strip())

            while len(rest) < content_length:
                chunk = conn.recv(65536)
                if not chunk:
                    break
                rest += chunk
            body = rest[:content_length]

            upstream = http.client.HTTPConnection(self.upstream_host, self.upstream_port, timeout=30.0)
            try:
                upstream.request(method, path, body=body, headers=req_headers)
                resp = upstream.getresponse()
                upstream_raw = resp.read().decode('utf-8', errors='replace')
                upstream_status = int(resp.status)
            finally:
                upstream.close()

            if not (200 <= upstream_status < 300):
                raise AssertionError(
                    f'Expected upstream_status=2xx for {self.operation} attempt={self.attempt}, got {upstream_status}: {upstream_raw}'
                )

            upstream_json = json.loads(upstream_raw) if upstream_raw else {}
            if not isinstance(upstream_json, dict):
                upstream_json = {'data': upstream_json}

            observation = self.observer_fn(upstream_status, upstream_json)
            bytes_forwarded = 0
            _log_proxy_event(self.attempt, self.operation, upstream_status, bytes_forwarded, observation)
            self.records.append({
                'attempt': self.attempt,
                'operation': self.operation,
                'upstream_status': upstream_status,
                'bytes_forwarded': bytes_forwarded,
                'observation': observation,
            })

            # Close client connection BEFORE sending a single header byte.
            try:
                conn.shutdown(socket.SHUT_RDWR)
            except OSError:
                pass
            conn.close()
        except BaseException as exc:  # noqa: BLE001
            self.error = exc
            try:
                conn.close()
            except OSError:
                pass


def call_through_drop_proxy(
    upstream_host: str,
    upstream_port: int,
    path: str,
    payload: dict[str, Any],
    headers: dict[str, str],
    attempt: int,
    operation: str,
    observer_fn: Callable[[int, dict[str, Any]], dict[str, Any]],
) -> dict[str, Any]:
    client_error: BaseException | None = None
    with LoopbackDropProxy(upstream_host, upstream_port, attempt, operation, observer_fn) as proxy:
        proxy_url = proxy.base_url() + path
        try:
            status, raw, _ = http_json('POST', proxy_url, payload, headers, timeout=30.0)
            raise AssertionError(
                f'Expected client read failure on dropped {operation} attempt={attempt}, but received HTTP {status}: {raw}'
            )
        except (http.client.HTTPException, urllib.error.URLError, ConnectionError, OSError) as exc:
            client_error = exc

    if proxy.error is not None:
        raise AssertionError(f'Proxy/observer failure during {operation} attempt={attempt}: {proxy.error}') from proxy.error
    assert len(proxy.records) == 1, f'Expected single proxy record for {operation} attempt={attempt}'
    rec = proxy.records[0]
    assert 200 <= rec['upstream_status'] < 300, f'Expected upstream 2xx, got {rec}'
    assert rec['bytes_forwarded'] == 0, f'Expected bytes_forwarded=0, got {rec}'
    assert client_error is not None, 'Expected client read error on dropped connection'
    return rec


def assert_fail_closed_404(
    status: int,
    raw: str,
    body: dict[str, Any],
    forbidden_fragments: list[str],
    case_name: str,
) -> None:
    if status != 404:
        raise AssertionError(f'{case_name}: expected HTTP 404, got {status}: {raw}')
    if set(body.keys()) != {'version', 'operation', 'ok', 'error'}:
        raise AssertionError(f'{case_name}: unexpected top-level keys {sorted(body.keys())}: {raw}')
    if body.get('ok') is not False:
        raise AssertionError(f'{case_name}: expected ok=false, got {body}')
    err = body.get('error')
    if not isinstance(err, dict) or set(err.keys()) != {'code', 'retryable', 'next_action'}:
        raise AssertionError(f'{case_name}: unexpected error keys in {body}')
    if err != {'code': 'resource_unavailable', 'retryable': False, 'next_action': 'stop'}:
        raise AssertionError(f'{case_name}: unexpected error payload {err}')

    lowered = raw.lower()
    for fragment in forbidden_fragments:
        if fragment and fragment.lower() in lowered:
            raise AssertionError(f'{case_name}: protected_content_returned=true (leaked {fragment!r})')


def run_recovery_suite(base_url: str, fixture_token: str) -> dict[str, Any]:
    origin = base_url.rstrip('/')
    parsed = urllib.parse.urlparse(origin)
    upstream_host = parsed.hostname or '127.0.0.1'
    upstream_port = parsed.port or (443 if parsed.scheme == 'https' else 80)
    fixture_headers = {'X-Fixture-Token': fixture_token}

    def observe(
        resource_id: str,
        owner_id: int | None = None,
        run_id: str | None = None,
        proposal_id: str | None = None,
        command_id: str | None = None,
    ) -> dict[str, Any]:
        params: dict[str, str] = {'resource_id': resource_id}
        if owner_id is not None:
            params['owner_id'] = str(owner_id)
        if run_id:
            params['run_id'] = run_id
        if proposal_id:
            params['proposal_id'] = proposal_id
        if command_id:
            params['command_id'] = command_id
        qs = urllib.parse.urlencode(params)
        st, raw, data = http_json('GET', f'{origin}/_fixture/agentools/observe?{qs}', None, fixture_headers)
        assert st == 200, f'Observe failed HTTP {st}: {raw}'
        return data

    def call_tool(
        bearer: str,
        tool: str,
        arguments: dict[str, Any],
        action_key: str,
        run_id: str | None = None,
    ) -> tuple[int, str, dict[str, Any]]:
        payload: dict[str, Any] = {
            'tool': tool,
            'arguments': arguments,
            'action_key': action_key,
        }
        if run_id is not None:
            payload['run_id'] = run_id
        headers = {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {bearer}'}
        return http_json('POST', f'{origin}/_fixture/agentools/call', payload, headers)

    # =========================================================================
    # Variant A: Sync decision + lost prepare + pre-approval 409 + lost decision
    # + lost first commit receipt + revoked writer replay + read-only reader.
    # =========================================================================
    st, raw, seed = http_json('POST', f'{origin}/_fixture/seed', {'approval': 'human'}, fixture_headers)
    assert st == 200, f'Seed failed HTTP {st}: {raw}'

    resource_id = str(seed['resource_id'])
    owner_id = int(seed['owner_id'])
    writer_user_id = int(seed['writer_user_id'])
    reviewer_user_id = int(seed['reviewer_user_id'])
    reader_user_id = int(seed['reader_user_id'])
    writer_token = str(seed['writer_token'])
    reviewer_token = str(seed['reviewer_token'])
    reader_token = str(seed['reader_token'])

    assert writer_user_id != reviewer_user_id, 'Approver and initiator must be distinct actors'
    assert writer_user_id != reader_user_id, 'Reader and writer must be distinct actors'

    baseline = observe(resource_id, owner_id=owner_id)
    assert baseline['proposal_count'] == 0, baseline
    assert baseline['text_command_count'] == 0, baseline
    assert baseline['outbox_commit_count'] == 0, baseline
    assert isinstance(baseline['revision'], int) and baseline['revision'] >= 1, baseline
    assert '15' in str(baseline.get('p42_text') or ''), baseline

    st, raw, run_resp = http_json(
        'POST',
        f'{origin}/_fixture/agentools/runs',
        {'resource_id': resource_id},
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {writer_token}'},
    )
    assert st == 200, f'Open run failed HTTP {st}: {raw}'
    run_id = str(run_resp['run_id'])

    st, raw, read_resp = call_tool(
        writer_token,
        'office_read',
        {'resource_id': resource_id, 'selector': {'kind': 'text_block', 'block_id': 'p42'}},
        'k-sync-read-1',
        run_id=run_id,
    )
    assert st == 200 and read_resp.get('ok') is True, f'Read failed HTTP {st}: {raw}'
    read_token = str(read_resp['result']['read_token'])

    k_prep = 'k-sync-prep-1'
    prep_payload = {
        'run_id': run_id,
        'tool': 'office_prepare',
        'action_key': k_prep,
        'arguments': {
            'resource_id': resource_id,
            'command': 'text.replace_exact@1',
            'read_token': read_token,
            'arguments': {'block_id': 'p42', 'expected': '15', 'replacement': '30'},
        },
    }
    observed_prep_id: list[str] = []

    def observe_prepare(upstream_status: int, _upstream_body: dict[str, Any]) -> dict[str, Any]:
        obs = observe(resource_id, owner_id=owner_id, run_id=run_id)
        assert obs['proposal_count'] == 1, f'Expected 1 proposal after prepare: {obs}'
        assert obs['prepare_step_finished_count'] == 1, f'Expected 1 finished prepare step: {obs}'
        assert obs['text_command_count'] == 0, f'Expected 0 writes on prepare: {obs}'
        assert obs['outbox_commit_count'] == 0, f'Expected 0 outbox on prepare: {obs}'
        observed_prep_id.append(str(obs['proposal_ids'][0]))
        return {
            'proposal_count': obs['proposal_count'],
            'prepare_step_finished_count': obs['prepare_step_finished_count'],
            'text_command_count': obs['text_command_count'],
        }

    call_through_drop_proxy(
        upstream_host,
        upstream_port,
        '/_fixture/agentools/call',
        prep_payload,
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {writer_token}'},
        attempt=1,
        operation='office.prepare',
        observer_fn=observe_prepare,
    )

    st, raw, retry_prep = call_tool(
        writer_token,
        'office_prepare',
        prep_payload['arguments'],
        k_prep,
        run_id=run_id,
    )
    assert st == 200 and retry_prep.get('ok') is True, f'Prepare retry failed HTTP {st}: {raw}'
    prep_res = retry_prep['result']
    proposal_id = str(prep_res['proposal_id'])
    digest = str(prep_res['digest'])
    assert proposal_id == observed_prep_id[0], f'Proposal mismatch on retry: {proposal_id} vs {observed_prep_id}'
    assert prep_res.get('approval') == 'human', prep_res
    assert len(digest) == 64, prep_res

    obs_after_prep_retry = observe(resource_id, owner_id=owner_id, run_id=run_id, proposal_id=proposal_id)
    assert obs_after_prep_retry['proposal_count'] == 1, obs_after_prep_retry
    assert obs_after_prep_retry['text_command_count'] == 0, obs_after_prep_retry
    assert obs_after_prep_retry['revision'] == baseline['revision'], obs_after_prep_retry

    # Attempt pre-approval commit -> 409 approval_required, retryable=false, 0 domain writes.
    k_commit = f'k-sync-commit-{proposal_id[:8]}'
    commit_args = {
        'resource_id': resource_id,
        'proposal_id': proposal_id,
        'digest': digest,
    }
    st, raw, pre_commit = call_tool(writer_token, 'office_commit', commit_args, k_commit, run_id=run_id)
    assert st == 409 and pre_commit.get('ok') is False, f'Expected 409 before approval, got {st}: {raw}'
    assert pre_commit.get('error') == {
        'code': 'approval_required',
        'retryable': False,
        'next_action': 'await_approval',
    }, pre_commit

    obs_pre_approval = observe(resource_id, owner_id=owner_id, run_id=run_id, proposal_id=proposal_id)
    assert obs_pre_approval['text_command_count'] == 0, obs_pre_approval
    assert obs_pre_approval['outbox_commit_count'] == 0, obs_pre_approval

    # Reader cannot approve.
    st, raw, reader_decide = http_json(
        'POST',
        f'{origin}/_fixture/agentools/decide',
        {'proposal_id': proposal_id, 'digest': digest, 'approved': True, 'command_id': k_commit},
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {reader_token}'},
    )
    assert_fail_closed_404(st, raw, reader_decide, ['Pay within', 'working days', proposal_id], 'reader-decide-denied')

    # Separate approver approves with sync=True through drop proxy -> lose decision response AFTER owner write.
    oracle_receipt_ids: list[str] = []

    def observe_sync_decision(upstream_status: int, _upstream_body: dict[str, Any]) -> dict[str, Any]:
        obs = observe(resource_id, owner_id=owner_id, run_id=run_id, proposal_id=proposal_id, command_id=k_commit)
        if obs['text_command_count'] != 1:
            raise AssertionError(
                f"post-approval owner-count check failed: expected text_command_count=1, got {obs['text_command_count']}"
            )
        assert obs['outbox_commit_count'] == 1, f'Expected outbox_commit_count=1: {obs}'
        route = obs.get('owner_route')
        assert isinstance(route, dict) and route.get('command_id') == k_commit and route.get('receipt_id'), obs
        oracle_receipt_ids.append(str(route['receipt_id']))
        return {
            'text_command_count': obs['text_command_count'],
            'outbox_commit_count': obs['outbox_commit_count'],
            'has_receipt': True,
        }

    call_through_drop_proxy(
        upstream_host,
        upstream_port,
        '/_fixture/agentools/decide',
        {
            'proposal_id': proposal_id,
            'digest': digest,
            'approved': True,
            'command_id': k_commit,
            'sync': True,
        },
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {reviewer_token}'},
        attempt=2,
        operation='human.decide(sync)',
        observer_fn=observe_sync_decision,
    )
    oracle_receipt_id = oracle_receipt_ids[0]

    # First office_commit receipt delivery ALSO drops via loopback proxy after reading upstream 200.
    def observe_first_commit(upstream_status: int, upstream_body: dict[str, Any]) -> dict[str, Any]:
        assert upstream_body.get('ok') is True, upstream_body
        res = upstream_body.get('result', {})
        assert res.get('receipt_id') == oracle_receipt_id, upstream_body
        assert res.get('command_id') == k_commit, upstream_body
        obs = observe(resource_id, owner_id=owner_id, run_id=run_id, proposal_id=proposal_id, command_id=k_commit)
        if obs['text_command_count'] != 1:
            raise AssertionError(
                f"post-approval owner-count check failed: expected text_command_count=1, got {obs['text_command_count']}"
            )
        assert obs['outbox_commit_count'] == 1, obs
        return {
            'text_command_count': obs['text_command_count'],
            'outbox_commit_count': obs['outbox_commit_count'],
            'receipt_matches_observer': True,
        }

    call_through_drop_proxy(
        upstream_host,
        upstream_port,
        '/_fixture/agentools/call',
        {
            'run_id': run_id,
            'tool': 'office_commit',
            'action_key': k_commit,
            'arguments': commit_args,
        },
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {writer_token}'},
        attempt=3,
        operation='office.commit',
        observer_fn=observe_first_commit,
    )

    # Normal retry of identical office_commit -> 200 with exact same command_id, receipt_id, p42=30.
    st, raw, retry_commit = call_tool(writer_token, 'office_commit', commit_args, k_commit, run_id=run_id)
    assert st == 200 and retry_commit.get('ok') is True, f'Commit retry failed HTTP {st}: {raw}'
    commit_res = retry_commit['result']
    assert commit_res.get('state') == 'committed', commit_res
    assert commit_res.get('command_id') == k_commit, commit_res
    assert commit_res.get('receipt_id') == oracle_receipt_id, commit_res

    st, raw, verify_resp = http_json(
        'POST',
        f'{origin}/api/vaulter-ai/v1/operations',
        {
            'version': 1,
            'operation': 'office.verify',
            'input': {'resource_id': resource_id, 'receipt_id': oracle_receipt_id, 'mode': 'at_commit'},
        },
        {'Authorization': f'Bearer {writer_token}'},
    )
    assert st == 200 and verify_resp.get('ok') is True, f'Verify failed HTTP {st}: {raw}'
    assert verify_resp['result'].get('outcome') == 'passed', verify_resp

    st, raw, read_after = call_tool(
        writer_token,
        'office_read',
        {'resource_id': resource_id, 'selector': {'kind': 'text_block', 'block_id': 'p42'}},
        'k-sync-read-after',
        run_id=run_id,
    )
    assert st == 200 and read_after.get('ok') is True, f'Post-commit read failed HTTP {st}: {raw}'
    read_after_body = json.dumps({k: v for k, v in read_after['result'].items() if k not in ('read_token', 'marker')})
    assert '30' in read_after_body and '15' not in read_after_body, read_after

    obs_after_commit = observe(resource_id, owner_id=owner_id, run_id=run_id, proposal_id=proposal_id, command_id=k_commit)
    if obs_after_commit['text_command_count'] != 1:
        raise AssertionError(
            f"post-approval owner-count check failed: expected text_command_count=1, got {obs_after_commit['text_command_count']}"
        )
    assert obs_after_commit['outbox_commit_count'] == 1, obs_after_commit
    assert obs_after_commit['commit_step_count'] == 1, obs_after_commit
    assert '30' in str(obs_after_commit.get('p42_text') or ''), obs_after_commit
    assert int(obs_after_commit['revision']) > int(baseline['revision']), obs_after_commit

    # Revoke writer completely and replay exact same commit key/command -> 404 resource_unavailable, allowlist only, mutation_count=1.
    st, raw, revoke_resp = http_json(
        'POST',
        f'{origin}/_fixture/revoke',
        {'owner_id': owner_id, 'user_id': writer_user_id},
        fixture_headers,
    )
    assert st == 200 and revoke_resp.get('revoked', 0) >= 1, f'Revoke failed HTTP {st}: {raw}'

    forbidden_leaks = [
        'Pay within',
        'working days',
        'Договор',
        'поставки',
        'revision',
        'receipt_id',
        oracle_receipt_id,
        k_commit,
        '30',
        '15',
    ]

    st, raw, revoked_replay = call_tool(writer_token, 'office_commit', commit_args, k_commit, run_id=run_id)
    assert_fail_closed_404(st, raw, revoked_replay, forbidden_leaks, 'revoked-writer-replay')

    obs_after_revoke = observe(resource_id, owner_id=owner_id, run_id=run_id)
    assert obs_after_revoke['text_command_count'] == 1, f'Expected mutation_count=1 after revoked replay: {obs_after_revoke}'
    assert obs_after_revoke['outbox_commit_count'] == 1, obs_after_revoke

    # Independent read-only reader can read allowed doc, cannot prepare edit -> 404 resource_unavailable, mutation_count=1.
    st, raw, reader_read = call_tool(
        reader_token,
        'office_read',
        {'resource_id': resource_id, 'selector': {'kind': 'text_block', 'block_id': 'p42'}},
        'k-reader-read-1',
    )
    assert st == 200 and reader_read.get('ok') is True, f'Reader read failed HTTP {st}: {raw}'
    reader_read_body = json.dumps({k: v for k, v in reader_read['result'].items() if k not in ('read_token', 'marker')})
    assert '30' in reader_read_body, reader_read
    reader_read_token = str(reader_read['result']['read_token'])

    st, raw, reader_prep = call_tool(
        reader_token,
        'office_prepare',
        {
            'resource_id': resource_id,
            'command': 'text.replace_exact@1',
            'read_token': reader_read_token,
            'arguments': {'block_id': 'p42', 'expected': '30', 'replacement': '45'},
        },
        'k-reader-prep-1',
    )
    assert_fail_closed_404(st, raw, reader_prep, forbidden_leaks, 'reader-prepare-denied')

    obs_after_reader = observe(resource_id, owner_id=owner_id)
    assert obs_after_reader['text_command_count'] == 1, f'Expected mutation_count=1 after reader prepare denial: {obs_after_reader}'
    assert obs_after_reader['outbox_commit_count'] == 1, obs_after_reader

    # =========================================================================
    # Variant B: Real async PostgreSQL queue:work decision via /office/proposals/{id}/decision
    # =========================================================================
    st, raw, seed_b = http_json('POST', f'{origin}/_fixture/seed', {'approval': 'human'}, fixture_headers)
    assert st == 200, f'Seed B failed HTTP {st}: {raw}'
    res_b = str(seed_b['resource_id'])
    owner_b = int(seed_b['owner_id'])
    writer_tok_b = str(seed_b['writer_token'])
    reviewer_tok_b = str(seed_b['reviewer_token'])

    st, raw, run_b = http_json(
        'POST',
        f'{origin}/_fixture/agentools/runs',
        {'resource_id': res_b},
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {writer_tok_b}'},
    )
    assert st == 200, f'Open run B failed HTTP {st}: {raw}'
    run_id_b = str(run_b['run_id'])

    st, raw, read_b = call_tool(
        writer_tok_b,
        'office_read',
        {'resource_id': res_b, 'selector': {'kind': 'text_block', 'block_id': 'p42'}},
        'k-async-read-1',
        run_id=run_id_b,
    )
    assert st == 200 and read_b.get('ok') is True, f'Read B failed HTTP {st}: {raw}'

    st, raw, prep_b = call_tool(
        writer_tok_b,
        'office_prepare',
        {
            'resource_id': res_b,
            'command': 'text.replace_exact@1',
            'read_token': str(read_b['result']['read_token']),
            'arguments': {'block_id': 'p42', 'expected': '15', 'replacement': '30'},
        },
        'k-async-prep-1',
        run_id=run_id_b,
    )
    assert st == 200 and prep_b.get('ok') is True, f'Prepare B failed HTTP {st}: {raw}'
    prop_b = str(prep_b['result']['proposal_id'])
    digest_b = str(prep_b['result']['digest'])

    k_commit_b = f'k-async-commit-{prop_b[:8]}'
    commit_args_b = {'resource_id': res_b, 'proposal_id': prop_b, 'digest': digest_b}
    st, raw, pre_b = call_tool(writer_tok_b, 'office_commit', commit_args_b, k_commit_b, run_id=run_id_b)
    assert st == 409 and pre_b.get('error', {}).get('code') == 'approval_required', f'Expected 409 B, got {st}: {raw}'

    st, raw, decide_b = http_json(
        'POST',
        f'{origin}/office/proposals/{prop_b}/decision',
        {'digest': digest_b, 'approved': True},
        {'Authorization': f'Bearer {reviewer_tok_b}'},
    )
    assert st == 200, f'Async workspace decision failed HTTP {st}: {raw}'

    deadline = time.monotonic() + 30.0
    obs_b: dict[str, Any] = {}
    while time.monotonic() < deadline:
        obs_b = observe(res_b, owner_id=owner_b, run_id=run_id_b, proposal_id=prop_b, command_id=k_commit_b)
        route_b = obs_b.get('owner_route')
        if (
            obs_b.get('text_command_count', 0) >= 1
            and obs_b.get('outbox_commit_count', 0) >= 1
            and isinstance(route_b, dict)
            and route_b.get('receipt_id')
        ):
            break
        time.sleep(0.25)

    if obs_b.get('text_command_count') != 1:
        raise AssertionError(f'post-approval owner-count check failed (async): {obs_b}')
    assert obs_b.get('outbox_commit_count') == 1, obs_b
    async_receipt_id = str(obs_b['owner_route']['receipt_id'])

    def observe_async_commit(upstream_status: int, upstream_body: dict[str, Any]) -> dict[str, Any]:
        assert upstream_body.get('ok') is True, upstream_body
        res = upstream_body.get('result', {})
        assert res.get('command_id') == k_commit_b, upstream_body
        assert res.get('receipt_id') == async_receipt_id, upstream_body
        obs_now = observe(res_b, owner_id=owner_b, run_id=run_id_b, proposal_id=prop_b, command_id=k_commit_b)
        assert obs_now['text_command_count'] == 1, obs_now
        assert obs_now['outbox_commit_count'] == 1, obs_now
        return {
            'text_command_count': obs_now['text_command_count'],
            'outbox_commit_count': obs_now['outbox_commit_count'],
            'receipt_matches_observer': True,
        }

    call_through_drop_proxy(
        upstream_host,
        upstream_port,
        '/_fixture/agentools/call',
        {
            'run_id': run_id_b,
            'tool': 'office_commit',
            'action_key': k_commit_b,
            'arguments': commit_args_b,
        },
        {'X-Fixture-Token': fixture_token, 'Authorization': f'Bearer {writer_tok_b}'},
        attempt=4,
        operation='office.commit(async-worker)',
        observer_fn=observe_async_commit,
    )

    st, raw, retry_b = call_tool(writer_tok_b, 'office_commit', commit_args_b, k_commit_b, run_id=run_id_b)
    assert st == 200 and retry_b.get('ok') is True, f'Async commit retry failed HTTP {st}: {raw}'
    assert retry_b['result'].get('command_id') == k_commit_b, retry_b
    assert retry_b['result'].get('receipt_id') == async_receipt_id, retry_b

    obs_b_final = observe(res_b, owner_id=owner_b, run_id=run_id_b)
    assert obs_b_final['text_command_count'] == 1 and obs_b_final['outbox_commit_count'] == 1, obs_b_final

    return {
        'ok': True,
        'sync_mutation_count': obs_after_reader['text_command_count'],
        'async_mutation_count': obs_b_final['text_command_count'],
        'protected_content_returned': False,
    }


def main() -> None:
    base_url = os.environ.get('OWNER_HTTP_URL', '').strip()
    fixture_token = os.environ.get('FIXTURE_TOKEN', '').strip()
    if not base_url or not fixture_token:
        raise SystemExit('OWNER_HTTP_URL and FIXTURE_TOKEN are required')
    summary = run_recovery_suite(base_url, fixture_token)
    print('[agentools-http-recovery] ' + json.dumps(summary, sort_keys=True), flush=True)


if __name__ == '__main__':
    main()
