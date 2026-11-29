"""Snapshot-only consumer acceptance against the installed Review package."""

import json
import os
import time
import urllib.error
import urllib.request


def request(method, path, payload=None, **headers):
    data = None if payload is None else json.dumps(payload).encode()
    req = urllib.request.Request(
        os.environ['OFFICE_REVIEW_BASE_URL'] + path, data=data, method=method,
        headers={'Accept': 'application/json', 'Content-Type': 'application/json', **headers},
    )
    try:
        with urllib.request.urlopen(req, timeout=10) as response:
            return response.status, json.load(response)
    except urllib.error.HTTPError as error:
        return error.code, json.load(error)


def require(status, response):
    assert response[0] == status, response
    return response[1]


def wait_for(callback, predicate):
    deadline = time.monotonic() + 90
    while time.monotonic() < deadline:
        value = callback()
        if predicate(value):
            return value
        time.sleep(1)
    raise AssertionError(f'Timed out waiting for projection: {value}')


def main():
    seed = require(200, request('POST', '/_fixture/seed', {'approval': 'human', 'protect_p42': True},
                                **{'X-Fixture-Token': os.environ['OFFICE_REVIEW_FIXTURE_TOKEN']}))
    resource = seed['resource_id']
    reviewer = {'Authorization': 'Bearer ' + seed['reviewer_token']}
    reader = {'Authorization': 'Bearer ' + seed['reader_token']}

    run_id = require(202, request('POST', '/_fixture/runs', seed,
                                  **{'X-Fixture-Token': os.environ['OFFICE_REVIEW_FIXTURE_TOKEN']}))['run_id']
    run_url = '/office/runs/' + run_id

    def workspace_run(auth):
        return require(200, request('GET', run_url, **auth))['data']

    run = wait_for(lambda: workspace_run(reviewer),
                   lambda data: any(row.get('proposal') for row in data['resources']))
    [run_resource] = run['resources']
    plan = run_resource['proposal']
    assert plan['diff']['expected'] == '15' and plan['diff']['replacement'] == '30', plan
    card_url = '/office/proposals/' + plan['proposal_id']
    review_url = '/api/vaulter/v1/review/documents/' + resource + '/suggestions?proposal_id=' + plan['proposal_id']

    def review_items(auth):
        return require(200, request('GET', review_url, **auth))['data']

    [prepared] = wait_for(lambda: review_items(reviewer), lambda rows: len(rows) == 1)
    assert prepared['state'] == 'open' and prepared['before'] == '15' and prepared['after'] == '30', prepared
    assert review_items(reader) == []
    list_url = '/office/proposals?resource_id=' + resource
    assert require(200, request('GET', list_url, **reader))['data'] == []
    assert require(404, request('GET', card_url, **reader))['error']['code'] == 'resource_unavailable'
    [hidden_resource] = workspace_run(reader)['resources']
    assert hidden_resource['visible'] and hidden_resource['proposal'] is None, hidden_resource
    assert (hidden_resource.get('latest_read') or {}).get('data') is None, hidden_resource
    card = require(200, request('GET', card_url, **reviewer))['data']
    assert card['compatibility']['state'] == 'compatible', card
    command = card['execution']['command_id'] or 'contract-edit-1'
    form = {'approved': True, 'digest': plan['digest'], 'command_id': command}
    strict = reviewer | {'X-Vaulter-Decision-Replay': 'strict-v1'}
    wrong = require(409, request('POST', card_url + '/decision', form | {'digest': 'f' * 64}, **strict))
    assert wrong['error']['code'] == 'precondition_failed', wrong
    decision = require(200, request('POST', card_url + '/decision', form, **strict))
    assert decision['data']['won'] is True, decision

    [accepted] = wait_for(lambda: review_items(reviewer),
                          lambda rows: len(rows) == 1 and rows[0]['state'] == 'accepted')
    assert accepted['id'] == prepared['id'] and accepted['receipt_id'], accepted
    assert accepted['version'] == prepared['version'] + 1, accepted
    retry = require(200, request('POST', card_url + '/decision', form, **strict))['data']
    assert retry['won'] is False and retry['proposal']['execution']['receipt_id'] == accepted['receipt_id'], retry
    conflict = require(409, request('POST', card_url + '/decision', form | {'command_id': 'other-key'}, **strict))
    assert conflict['error']['code'] == 'idempotency_conflict', conflict
    assert review_items(reader) == []
    print('Review mirror passed: one suggestion, strict replay, and protected-block visibility.')


if __name__ == '__main__':
    main()
