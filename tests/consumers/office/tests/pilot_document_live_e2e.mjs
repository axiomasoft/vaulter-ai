import assert from 'node:assert/strict'
import { createHash, randomUUID } from 'node:crypto'
import { readFile, rename, writeFile } from 'node:fs/promises'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { test } from 'node:test'
import { setTimeout as delay } from 'node:timers/promises'

const require = createRequire(import.meta.url)
const { chromium } = require(process.env.VAULTER_PLAYWRIGHT_PATH ?? 'playwright')
const base = process.env.OWNER_HTTP_URL ?? 'http://owner-http:8000'
const ipc = process.env.STAND_SETTLE_IPC
const runId = process.env.STAND_RUN_ID
const contract = JSON.parse(await readFile(new URL('../pilot-contract-v1.json', import.meta.url), 'utf8'))
const cases = Object.fromEntries(contract.cases.map(vector => [vector.id, vector]))
const target = contract.target_selector.block_id
const neighbor = cases.neighbor.human_edit.block_id
const selector = contract.requests.read.input.selector
const api = '/api/vaulter/v1/documents/'
const officeUrl = '/api/vaulter-ai/v1/operations'
const sha256 = value => createHash('sha256').update(value).digest('hex')

async function request(path, { token, method = 'GET', body, fixture = false, headers = {} } = {}) {
  const response = await fetch(new URL(path, base), {
    method,
    headers: {
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(fixture ? { 'X-Fixture-Token': process.env.FIXTURE_TOKEN } : {}),
      ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
      ...headers,
    },
    body: body === undefined ? undefined : JSON.stringify(body),
    signal: AbortSignal.timeout(18_000),
  })
  return { status: response.status, etag: response.headers.get('etag'), body: await response.json() }
}

async function poll(label, sample, ready, timeout = 75_000) {
  const deadline = Date.now() + timeout
  let last
  do {
    last = await sample()
    if (ready(last)) return last
    await delay(150)
  } while (Date.now() < deadline)
  assert.fail(`Timed out waiting for ${label}: ${JSON.stringify(last)}`)
}

async function seed() {
  const response = await request('/_fixture/seed', { method: 'POST', fixture: true, body: { approval: 'human' } })
  assert.equal(response.status, 200)
  return response.body
}

async function observe(scene, commandId = '') {
  const response = await request(`/_fixture/document-live/${scene.resource_id}?command_id=${encodeURIComponent(commandId)}`, { fixture: true })
  assert.equal(response.status, 200)
  return response.body
}

async function office(scene, operation, input, actor = 'writer') {
  return (await request(officeUrl, {
    method: 'POST',
    token: scene[`${actor}_token`],
    body: { version: 1, operation: `office.${operation}`, input: { resource_id: scene.resource_id, ...input } },
  })).body
}

async function prepare(scene) {
  let read
  try {
    read = await poll('readable target', () => office(scene, 'read', { selector }), result => result.ok)
  } catch (err) {
    const obs = await observe(scene).catch(() => null)
    throw new Error(`${err.message} | observe=${JSON.stringify(obs)}`)
  }
  assert.equal(read.result.data.segments[1].text, '15')
  assert.deepEqual(read.result.data.segments[1].marks, ['bold'])
  const prepared = await office(scene, 'prepare', {
    command: contract.requests.prepare.input.command,
    read_token: read.result.read_token,
    arguments: contract.requests.prepare.input.arguments,
  })
  assert.equal(prepared.ok, true, prepared.error?.code)
  assert.equal(prepared.result.approval, 'human')
  assert.deepEqual(prepared.result.base, read.result.marker)
  return prepared.result
}

const card = (scene, proposal, actor) => request(`/office/proposals/${proposal.proposal_id}`, {
  token: scene[`${actor}_token`],
})
const decision = (proposal, id) => ({ approved: true, digest: proposal.digest, command_id: id })
const decisionPath = proposal => `/office/proposals/${proposal.proposal_id}/decision`
const decide = (scene, proposal, id) => request(decisionPath(proposal), {
  token: scene.reviewer_token, method: 'POST', body: decision(proposal, id),
})

async function terminal(scene, proposal, expected) {
  const workspace = await card(scene, proposal, 'writer')
  assert.equal(workspace.status, 200)
  const commandId = workspace.body.data.execution.command_id
  assert.ok(commandId)
  const status = await poll(`office.status ${commandId}`,
    () => office(scene, 'status', { command_id: commandId }),
    result => result.ok && ['committed', 'rejected'].includes(result.result.state))
  assert.equal(status.result.state, expected)
  assert.equal(status.result.command_id, commandId)
  return status.result
}

const text = (page, block) => page.locator(`[data-block-id="${block}"]`)
const waitText = (page, block, expected) => poll(`${block} text`, () => text(page, block).textContent({ timeout: 2000 }).catch(() => null), value => value === expected)

async function openEditor(browser, scene, actor, hub = 'hub-a') {
  const context = await browser.newContext()
  await context.addCookies([{ name: 'stand_token', value: scene[`${actor}_token`], url: base }])
  const page = await context.newPage()
  const sessions = []
  const sockets = []
  const closed = []
  page.on('websocket', socket => {
    sockets.push(new URL(socket.url()).hostname)
    socket.on('close', () => closed.push(socket.url()))
  })
  let endpoint = hub
  await page.route(`**${api}${scene.resource_id}/collaboration/session`, async route => {
    const reply = await route.fetch()
    if (!reply.ok()) return route.fulfill({ response: reply })
    const json = await reply.json()
    sessions.push(json.data.generation)
    const url = new URL(json.data.endpoint)
    url.hostname = endpoint
    json.data.endpoint = url.href
    return route.fulfill({ response: reply, json })
  })
  await page.goto(`${base}/_stand-assets/document-live/index.html?node=${scene.resource_id}`)
  const connected = () => poll(`a live editor on ${endpoint}`, async () => ({
    host: sockets.at(-1),
    state: await page.getByTestId('status').textContent(),
  }), state => state.host === endpoint && state.state === (actor === 'reader' ? 'connected:readonly' : 'connected:writable'))
  await connected()
  return { context, page, sessions, closed, connected, useHub: name => { endpoint = name } }
}

async function edit(page, vector) {
  const block = text(page, vector.block_id)
  if (vector.block_id === target) {
    await block.locator('strong').click()
    await block.locator('strong').evaluate(element => {
      const selection = window.getSelection()
      const range = document.createRange()
      range.selectNodeContents(element)
      selection.removeAllRanges()
      selection.addRange(range)
    })
  } else {
    await block.click()
    await page.keyboard.press('Home')
    await page.keyboard.press('Shift+End')
  }
  await page.keyboard.insertText(vector.after)
  await poll('durable ACK', () => page.getByTestId('save-status').textContent(), status => status === 'saved')
}

async function verify(scene, settled, mode, expected) {
  const result = await poll(`office.verify ${mode}`,
    () => office(scene, 'verify', { receipt_id: settled.receipt_id, mode }),
    value => value.ok)
  assert.equal(result.result.outcome, expected)
  if (expected === 'passed') {
    assert.deepEqual(result.result.checks, [
      { name: 'text_exact', passed: true, actual: '30' },
      { name: 'marks', passed: true, actual: ['bold'] },
    ])
  }
  return result.result
}

async function revoke(scene, actor) {
  const response = await request('/_fixture/revoke', { fixture: true, method: 'POST',
    body: { owner_id: scene.owner_id, user_id: scene[`${actor}_user_id`] } })
  assert.equal(response.body.revoked, 1)
}

test('Office and the strict document journal through two real Hubs', { timeout: 300_000 }, async t => {
  assert.ok(ipc && runId)
  for (const hub of ['hub-a', 'hub-b']) {
    for (const path of ['livez', 'readyz']) {
      const response = await fetch(`http://${hub}:1235/${path}`, { signal: AbortSignal.timeout(3000) })
      assert.equal(response.ok, true, `${hub}/${path}`)
    }
  }
  const browser = await chromium.launch({ args: ['--no-sandbox'] })
  t.after(() => browser.close())

  await t.test('same_target preserves the browser edit and rejects the older command', async st => {
    const scene = await seed()
    const first = await openEditor(browser, scene, 'writer')
    st.after(() => first.context.close())
    const second = await openEditor(browser, scene, 'reviewer')
    st.after(() => second.context.close())
    const proposal = await prepare(scene)
    const vector = cases.same_target
    await edit(first.page, vector.human_edit)
    await waitText(second.page, target, vector.expected.target_text)
    const decisionResponse = await decide(scene, proposal, randomUUID())
    assert.equal(decisionResponse.status, 200)
    const settled = await terminal(scene, proposal, 'rejected')
    assert.equal(settled.reason, vector.expected.reason)
    assert.equal(await text(second.page, target).locator('strong').textContent(), '20')
    const state = await observe(scene, settled.command_id)
    assert.equal(state.receipt_count, 0)
    assert.equal(state.command.to_seq, null)
    console.log(JSON.stringify({ case: 'same_target', state }))
  })

  await t.test('verify distinguishes a committed replacement from a later browser edit', async st => {
    const scene = await seed()
    const editor = await openEditor(browser, scene, 'reviewer')
    st.after(() => editor.context.close())
    const proposal = await prepare(scene)
    assert.equal((await decide(scene, proposal, randomUUID())).status, 200)
    const settled = await terminal(scene, proposal, 'committed')
    await waitText(editor.page, target, cases.neighbor.expected.target_text)
    await verify(scene, settled, 'current', 'passed')
    await edit(editor.page, { block_id: target, after: '20' })
    await waitText(editor.page, target, cases.same_target.expected.target_text)
    const current = await verify(scene, settled, 'current', 'failed')
    const original = await verify(scene, settled, 'at_commit', 'passed')
    assert.deepEqual(original.marker, settled.marker)
    assert.ok(current.marker.position > original.marker.position)
    console.log(JSON.stringify({ case: 'verify_current', settled, current, original }))
  })

  await t.test('restore invalidates the prepared generation and the open browser session', async st => {
    const scene = await seed()
    const path = api + scene.resource_id
    const initial = await request(path + '/content', { token: scene.reviewer_token })
    assert.equal(initial.status, 200)
    const first = await openEditor(browser, scene, 'writer')
    st.after(() => first.context.close())
    const proposal = await prepare(scene)
    const before = await request(path + '/content', { token: scene.reviewer_token })
    assert.equal(before.status, 200)
    const restored = await request(`${path}/revisions/${initial.body.data.revision_id}/restore`, {
      method: 'POST', token: scene.reviewer_token, body: {},
      headers: { 'If-Match': before.etag, 'Idempotency-Key': randomUUID() },
    })
    assert.equal(restored.status, 200)
    assert.ok(restored.body.data.collab_epoch > proposal.base.generation)
    await poll('the old WebSocket closed', () => first.closed.length, count => count > 0)
    await poll('a fresh session', () => first.sessions.at(-1), generation => generation > proposal.base.generation)
    await first.connected()
    assert.equal((await decide(scene, proposal, randomUUID())).status, 200)
    const settled = await terminal(scene, proposal, 'rejected')
    assert.equal(settled.reason, 'generation_changed')
    await waitText(first.page, target, cases.restore.expected.target_text)
    const state = await observe(scene, settled.command_id)
    assert.equal(state.receipt_count, 0)
    console.log(JSON.stringify({ case: 'restore', from: proposal.base, sessions: first.sessions, state }))
  })

  await t.test('revoked initiator and reviewer cannot approve a prepared edit', async st => {
    for (const actor of ['writer', 'reviewer']) {
      const scene = await seed()
      const first = await openEditor(browser, scene, 'writer')
      st.after(() => first.context.close())
      const proposal = await prepare(scene)
      await revoke(scene, actor)
      const response = await decide(scene, proposal, randomUUID())
      assert.equal(response.status, 404)
      assert.equal(response.body.error.code, 'resource_unavailable')
      if (actor === 'writer') {
        const status = await office(scene, 'status', { command_id: randomUUID() })
        assert.equal(status.error.code, 'resource_unavailable')
      } else {
        assert.equal((await card(scene, proposal, 'writer')).body.data.approval.decision, 'pending')
      }
      const state = await observe(scene)
      assert.equal(state.command_count, 0)
      assert.equal(state.receipt_count, 0)
      console.log(JSON.stringify({ case: 'revoked', actor, state }))
    }
  })

  await t.test('neighbor and lost_response recover one receipt on Hub B and a cold third browser', async st => {
    const scene = await seed()
    const first = await openEditor(browser, scene, 'writer')
    st.after(() => first.context.close())
    const second = await openEditor(browser, scene, 'reviewer')
    st.after(() => second.context.close())
    const proposal = await prepare(scene)
    const reviewerCard = await card(scene, proposal, 'reviewer')
    assert.equal(reviewerCard.body.data.approval.can_approve, true)
    assert.equal((await card(scene, proposal, 'writer')).body.data.approval.can_approve, false)
    assert.equal(reviewerCard.body.data.diff.start_utf16, contract.target_selector.from_utf16)

    const vector = cases.neighbor
    await edit(first.page, vector.human_edit)
    await waitText(second.page, neighbor, vector.expected.neighbor_text)
    const before = await observe(scene)
    assert.equal(before.journal.profile, 'strict')
    assert.ok(Number(before.journal.head_seq) > proposal.base.position)

    const commandId = randomUUID()
    const arm = { run_id: runId, command_id: commandId, proposal_id: proposal.proposal_id }
    await writeFile(join(ipc, 'arm.tmp'), JSON.stringify(arm))
    await rename(join(ipc, 'arm.tmp'), join(ipc, 'arm.json'))

    let firstDecisionStatus
    await second.page.route(`**${decisionPath(proposal)}`, async route => {
      const response = await route.fetch()
      firstDecisionStatus = response.status()
      await route.abort('failed')
    }, { times: 1 })
    const decisionObserved = await second.page.evaluate(async ({ path, body }) => {
      try {
        await fetch(path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) })
        return true
      } catch {
        return false
      }
    }, { path: decisionPath(proposal), body: decision(proposal, commandId) })
    assert.equal(firstDecisionStatus, 200)
    assert.equal(decisionObserved, false)
    const marker = await poll('settle committed before the Hub received a response',
      async () => readFile(join(ipc, 'marker.json'), 'utf8').then(JSON.parse, () => null),
      value => value?.settle_committed_response_dropped === 1)
    second.useHub('hub-b')
    await poll('Hub A was stopped before releasing settle', () => readFile(join(ipc, 'release')).then(() => true, () => false), Boolean, 20_000)
    await poll('Hub A WebSocket closed', () => first.closed.length, count => count > 0)

    const retry = await decide(scene, proposal, commandId)
    assert.equal(retry.status, 200)
    assert.equal(retry.body.data.won, false)
    assert.equal(retry.body.data.proposal.execution.command_id, commandId)
    const settled = await terminal(scene, proposal, 'committed')
    assert.equal(settled.command_id, commandId)
    assert.equal(sha256(settled.receipt_id), marker.receipt_sha256)
    assert.equal(retry.body.data.proposal.execution.receipt_id, settled.receipt_id)
    assert.equal(settled.marker.generation, proposal.base.generation)
    assert.equal(settled.marker.position, Number(before.journal.head_seq) + 1)

    await second.page.reload()
    await second.connected()
    const third = await openEditor(browser, scene, 'reader', 'hub-b')
    st.after(() => third.context.close())
    for (const editor of [second, third]) {
      await waitText(editor.page, target, vector.expected.target_text)
      await waitText(editor.page, neighbor, vector.expected.neighbor_text)
      assert.equal(await text(editor.page, target).locator('strong').textContent(), '30')
    }
    const observed = await observe(scene, commandId)
    assert.equal(observed.command_count, 1)
    assert.equal(observed.dispatch_count, 1)
    assert.equal(observed.receipt_count, 1)
    assert.equal(Number(observed.command.read_position), proposal.base.position)
    assert.equal(Number(observed.command.base_seq) + 1, Number(observed.command.to_seq))
    assert.equal(observed.command.receipt_id, settled.receipt_id)
    assert.equal(Number(observed.command.owner_fence), Number(before.journal.owner_fence))
    assert.ok(Number(observed.journal.owner_fence) > Number(before.journal.owner_fence))
    assert.notEqual(observed.journal.owner_id, before.journal.owner_id)

    const read = await poll('projection after receipt',
      () => office(scene, 'read', { selector, after_receipt: settled.receipt_id }), value => value.ok)
    assert.ok(read.result.marker.position >= settled.marker.position)
    assert.equal(read.result.marker.generation, settled.marker.generation)
    assert.deepEqual(read.result.data.segments[1], { text: '30', marks: ['bold'] })
    await verify(scene, settled, 'at_commit', 'passed')
    await verify(scene, settled, 'current', 'passed')

    await revoke(scene, 'writer')
    for (const [operation, input] of [
      ['read', { selector }],
      ['status', { command_id: commandId }],
      ['verify', { receipt_id: settled.receipt_id, mode: 'at_commit' }],
    ]) {
      assert.equal((await office(scene, operation, input)).error.code, 'resource_unavailable')
    }
    const final = await observe(scene, commandId)
    assert.equal(final.receipt_count, 1)
    assert.equal(final.command.receipt_id, settled.receipt_id)
    await waitText(third.page, target, vector.expected.target_text)
    await waitText(third.page, neighbor, vector.expected.neighbor_text)
    console.log(JSON.stringify({ case: 'neighbor/lost_response', from: proposal.base, marker, before, settled, observed, final }))
  })
})
