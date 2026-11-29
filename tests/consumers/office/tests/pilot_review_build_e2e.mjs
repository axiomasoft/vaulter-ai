import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFile, writeFile } from 'node:fs/promises'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { test } from 'node:test'
import { setTimeout as delay } from 'node:timers/promises'

const require = createRequire(import.meta.url)
const { chromium } = require(process.env.VAULTER_PLAYWRIGHT_PATH ?? 'playwright')
const origin = process.env.OWNER_HTTP_URL ?? 'http://owner-http:8000'
const stage = process.env.STAND_SETTLE_IPC
const evidencePath = join(stage, 'pilot-review-result.json')
const manifest = JSON.parse(await readFile(join(stage, 'pilot-review-builds.json'), 'utf8'))
const { mixed_review: mixed } = JSON.parse(await readFile(join(stage, 'review-exchange-cases.json'), 'utf8'))
const legacy = await readFile(join(stage, 'legacy-pilot-review.js'))
const current = manifest.pilot_review_bundle
const shell = '/office/pilot-review'
const api = '/api/vaulter/v1'
const buildHeader = 'X-Vaulter-Review-Build'
const update = { code: 'review_client_update_required', reload_url: shell }
const fixtureHeaders = { 'X-Fixture-Token': process.env.FIXTURE_TOKEN }
const sha256 = value => createHash('sha256').update(value).digest('hex')
const claims = token => JSON.parse(Buffer.from(token.split('.')[1], 'base64url').toString('utf8'))

async function poll(label, get, ready, timeout = 45_000) {
  const deadline = Date.now() + timeout
  do {
    const value = await get()
    if (ready(value)) return value
    await delay(150)
  } while (Date.now() < deadline)
  assert.fail(`Timed out waiting for ${label}`)
}

async function json(reply, status = 200) {
  assert.equal(reply.status(), status, `Unexpected HTTP status for ${new URL(reply.url()).pathname}`)
  return reply.json()
}

function isResponse(path, method) {
  return reply => new URL(reply.url()).pathname === path && reply.request().method() === method
}

async function denied(reply) {
  assert.match(reply.headers()['content-type'], /^application\/json\b/)
  assert.deepEqual(await json(reply, 409), update)
}

async function listTree(page, testId) {
  return page.getByTestId(testId).locator('.tiptap > ul').evaluate(list => {
    function tree(list) {
      return Array.from(list.children, item => {
        const children = item.querySelector(':scope > ul')
        return { text: item.querySelector(':scope > p').textContent, ...(children ? { children: tree(children) } : {}) }
      })
    }
    return tree(list)
  })
}

test('Office pilot admits N and denies cached N−1 on the same browser cookie', { timeout: 120_000 }, async () => {
  const evidence = {
    status: 'failed',
    compatible: current,
    legacy: { ...manifest.legacy_review_bundle, ...manifest.legacy_metadata, script_sha256: sha256(legacy) },
  }
  const browser = await chromium.launch({
    headless: true,
    args: [
      `--unsafely-treat-insecure-origin-as-secure=${origin}`,
      '--disable-features=LocalNetworkAccessChecks',
    ],
  })
  try {
    const context = await browser.newContext({ baseURL: origin })
    const scene = await json(await context.request.post('/_fixture/seed', { headers: fixtureHeaders, data: { approval: 'human' } }))
    await context.addCookies([{ name: 'stand_token', value: scene.reviewer_token, url: origin, httpOnly: true }])
    const node = scene.resource_id
    const session = `${api}/documents/${node}/collaboration/session`
    const review = `${api}/review/documents/${node}/suggestions`
    const caps = `${review}/capabilities`
    const navigation = `${shell}?node=${node}`
    const headers = { [buildHeader]: current.build_id }
    const observe = async () => (await json(await context.request.get(`/_fixture/document-live/${node}`, { headers: fixtureHeaders }))).journal
    async function ready(page) {
      const status = page.getByTestId('pilot-review-status')
      await poll('review checkpoint', async () => {
        if (await status.textContent() === 'ready') return true
        if (await status.textContent() === 'awaiting-checkpoint') await page.getByTestId('review-refresh').click()
        return false
      }, Boolean)
    }

    const n = await context.newPage()
    const renewals = []
    n.on('websocket', socket => socket.on('framereceived', ({ payload }) => {
      const match = payload.toString().match(/\{"t":"token_refresh","token":"([^"]+)"/)
      if (match) renewals.push(claims(match[1]))
    }))
    const nSession = n.waitForResponse(isResponse(session, 'POST'))
    const nCaps = n.waitForResponse(isResponse(caps, 'GET'))
    const nAsset = n.waitForResponse(isResponse(current.immutable_url, 'GET'))
    const navigationReply = await n.goto(navigation)
    assert.equal(navigationReply.status(), 200)
    const sri = 'sha256-' + Buffer.from(current.bundle_sha256, 'hex').toString('base64')
    assert.equal(await n.locator(`script[src="${current.immutable_url}"]`).getAttribute('integrity'), sri)
    assert.equal(sha256(await (await nAsset).body()), current.bundle_sha256)
    const issued = await nSession
    assert.equal(issued.request().headers()[buildHeader.toLowerCase()], current.build_id)
    const grant = (await json(issued, 201)).data
    const issuedClaims = claims(grant.token)
    assert.ok(issuedClaims.session_id)
    assert.equal(issuedClaims.client_build, current.build_id)
    assert.equal(issuedClaims.document_id, node)
    assert.equal(issuedClaims.generation, grant.generation)
    assert.equal(issuedClaims.sub, String(scene.reviewer_user_id))
    const capabilityReply = await nCaps
    assert.equal(capabilityReply.request().headers()[buildHeader.toLowerCase()], current.build_id)
    evidence.capabilities = (await json(capabilityReply)).data
    assert.ok(evidence.capabilities.list_operations.includes('outdent_item'))
    await ready(n)
    const renewed = await poll('service-to-service Hub renewal', () => renewals.find(token => token.session_id === issuedClaims.session_id), Boolean)
    assert.notEqual(renewed.jti, issuedClaims.jti)
    assert.equal(renewed.client_build, issuedClaims.client_build)
    assert.equal(renewed.document_id, issuedClaims.document_id)
    assert.equal(renewed.sub, issuedClaims.sub)
    assert.equal(renewed.generation, issuedClaims.generation)
    evidence.hub_renewal = true

    // Return the previous shell and its exact signed artifact as if the tab held a cached copy.
    // Every Review, room and document request goes to the live host.
    const cached = await context.newPage()
    let sockets = 0
    cached.on('websocket', () => { sockets++ })
    await cached.route('**/__cached_pilot_review.js', route => route.fulfill({ contentType: 'text/javascript', body: legacy }))
    await cached.route(`**${navigation}`, route => route.fulfill({
      contentType: 'text/html',
      body: '<!doctype html><main id="app"></main><script type="module" src="/__cached_pilot_review.js"></script>',
    }))
    const outdatedSession = cached.waitForResponse(isResponse(session, 'POST'))
    const outdatedReview = cached.waitForResponse(isResponse(caps, 'GET'))
    const before = await observe()
    assert.ok(Number(before.head_seq) > 0)
    await cached.goto(navigation)
    await cached.getByTestId('pilot-review').waitFor()
    assert.equal(await cached.getByTestId('pilot-review').getAttribute('data-build'), null)
    for (const reply of [await outdatedSession, await outdatedReview]) {
      assert.equal(reply.request().headers()[buildHeader.toLowerCase()], undefined)
      await denied(reply)
    }
    const renew = cached.waitForResponse(isResponse(session, 'POST'))
    await cached.getByTestId('room-renew').click()
    await denied(await renew)
    for (const [path, method] of [[review, 'GET'], [review, 'POST'], [session, 'POST']]) {
      const wrong = await cached.evaluate(async ({ path, method, buildHeader }) => {
        const reply = await fetch(path, { method, headers: { [buildHeader]: '5c0ba4b' } })
        return { status: reply.status, contentType: reply.headers.get('content-type'), body: await reply.json() }
      }, { path, method, buildHeader })
      assert.equal(wrong.status, 409)
      assert.match(wrong.contentType, /^application\/json\b/)
      assert.deepEqual(wrong.body, update)
    }
    assert.equal(sockets, 0)
    assert.equal(await cached.getByTestId('yjs-updates').textContent(), '0')
    assert.equal(Number((await observe()).head_seq), Number(before.head_seq))
    evidence.legacy_credentials = 0
    evidence.legacy_updates = 0

    const direct = await context.newPage()
    const unsupported = await direct.goto(`${navigation}&build_id=5c0ba4b`)
    assert.equal(unsupported.status(), 409)
    assert.match(unsupported.headers()['content-type'], /^text\/html\b/)
    assert.equal(await direct.getByRole('link', { name: 'Open current Review' }).getAttribute('href'), shell)
    assert.equal(await direct.getByTestId('pilot-review').count(), 0)

    const sent = n.waitForResponse(isResponse(review, 'POST'))
    await n.getByTestId('pilot-review-editor').locator('[data-block-id="item-B"]').click()
    await n.keyboard.press('Shift+Tab')
    const drafted = (await json(await sent, 201)).data
    assert.equal(drafted.payload.listOp, 'outdent_item')
    await poll('saved outdent', () => n.getByTestId('review-save-status').textContent(), value => value === 'saved')

    const fresh = await browser.newContext({ baseURL: origin, storageState: await context.storageState() })
    const reader = await fresh.newPage()
    await reader.goto(navigation)
    await ready(reader)
    evidence.trees = {}
    for (const mode of ['original', 'proposed']) {
      await reader.locator(`[data-projection="${mode}"]`).click()
      evidence.trees[mode] = await listTree(reader, 'pilot-review-preview')
      assert.equal(await reader.getByTestId('yjs-updates').textContent(), '0')
      assert.equal(Number((await observe()).head_seq), Number(before.head_seq))
    }
    assert.deepEqual(evidence.trees.original, mixed.compatible_original)
    assert.deepEqual(evidence.trees.proposed, mixed.proposed_list)
    await reader.locator('[data-projection="review"]').click()
    await reader.locator(`[data-suggestion-id="${drafted.id}"] .vaulter-tracked-changes__accept`).click()
    const after = await poll('committed Review update', observe, head => Number(head.head_seq) > Number(before.head_seq)
      && Number(head.checkpoint_seq) === Number(head.head_seq), 90_000)
    evidence.confirmed_updates = Number(after.head_seq) - Number(before.head_seq)
    assert.equal(evidence.confirmed_updates, 1)
    await reader.reload()
    await ready(reader)
    evidence.trees.saved = await listTree(reader, 'pilot-review-editor')
    assert.deepEqual(evidence.trees.saved, evidence.trees.proposed)
    await fresh.close()

    const run = await json(await context.request.post('/_fixture/runs', { headers: fixtureHeaders, data: scene }), 202)
    const proposal = await poll('Office proposal', async () => {
      const response = await context.request.get('/office/runs/' + run.run_id)
      return (await json(response)).data.resources.find(resource => resource.proposal)?.proposal
    }, Boolean)
    await poll('AI suggestion in Review', async () => {
      const reply = await context.request.get(`${review}?proposal_id=${proposal.proposal_id}`, { headers })
      return (await json(reply)).data[0]
    }, Boolean)
    await n.getByTestId('review-refresh').click()
    const officeRow = n.locator('[data-suggestion-id]').filter({ has: n.locator(`[data-proposal-id="${proposal.proposal_id}"]`) })
    assert.equal(await officeRow.locator('.vaulter-tracked-changes__accept,.vaulter-tracked-changes__reject').count(), 0)
    await officeRow.getByRole('link', { name: 'Open in Office Workspace' }).click()
    await n.waitForURL(url => url.pathname === '/office/workspace')
    await n.locator(`[data-proposal-id="${proposal.proposal_id}"]`).waitFor()
    const destination = new URL(n.url())
    assert.equal(destination.pathname, '/office/workspace')
    assert.equal(destination.searchParams.get('proposal_id'), proposal.proposal_id)
    evidence.workspace_routing = true
    evidence.status = 'passed'
  } finally {
    await browser.close()
    await writeFile(evidencePath, JSON.stringify(evidence, null, 2) + '\n')
  }
})
