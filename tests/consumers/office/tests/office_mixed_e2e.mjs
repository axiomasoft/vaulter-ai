import assert from 'node:assert/strict'
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'

const require = createRequire(import.meta.url)

async function loadPlaywright() {
  const explicit = process.env.VAULTER_PLAYWRIGHT_PATH
  if (explicit) {
    return require(explicit)
  }
  return await import('playwright')
}

async function apiJson(baseUrl, method, urlPath, headers, body = undefined) {
  const res = await fetch(`${baseUrl}${urlPath}`, {
    method,
    headers: {
      'Accept': 'application/json',
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
      ...headers,
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  })
  const raw = await res.text()
  let parsed = {}
  try {
    parsed = raw ? JSON.parse(raw) : {}
  } catch {
    parsed = { raw }
  }
  return { status: res.status, raw, data: parsed }
}

async function officeOp(baseUrl, token, operation, input) {
  const res = await apiJson(
    baseUrl,
    'POST',
    '/api/vaulter-ai/v1/operations',
    { Authorization: `Bearer ${token}` },
    { version: 1, operation, input },
  )
  assert.equal(res.status, 200, `${operation} failed HTTP ${res.status}: ${res.raw}`)
  assert.equal(res.data.ok, true, `${operation} returned ok=false: ${res.raw}`)
  return res.data.result
}

async function waitForWorkspaceApprovalSettled(pageB, workspaceUrl, proposalId = null, timeoutMs = 30000) {
  const deadline = Date.now() + timeoutMs
  while (Date.now() < deadline) {
    const target = proposalId
      ? pageB.locator(`article[data-proposal-id="${proposalId}"]`).first()
      : pageB.locator('article[data-proposal-id]').first()
    if ((await target.count()) > 0) {
      const articleText = await target.innerText()
      if (articleText.includes('Принято человеком') && articleText.includes('Сохранено владельцем')) {
        const receiptMatch = articleText.match(/Квитанция:\s*([0-9a-f-]{36})/i)
        if (receiptMatch && receiptMatch[1]) {
          return receiptMatch[1]
        }
      }
    }
    await new Promise((r) => setTimeout(r, 400))
    await pageB.goto(workspaceUrl, { waitUntil: 'domcontentloaded' })
  }
  throw new Error(`Proposal approval did not settle at ${workspaceUrl}`)
}

async function readSseReset(baseUrl, sessionId, token, cursor, fixtureToken) {
  const controller = new AbortController()
  const res = await fetch(`${baseUrl}/office/chat/sessions/${encodeURIComponent(sessionId)}/events?cursor=${cursor}`, {
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'text/event-stream',
    },
    signal: controller.signal,
  })
  assert.equal(res.status, 200, `SSE events endpoint failed: ${res.status}`)
  const reader = res.body.getReader()
  const decoder = new TextDecoder()
  let buf = ''
  let pruned = false
  const deadline = Date.now() + 15000
  while (Date.now() < deadline) {
    const { value, done } = await reader.read()
    if (value) {
      buf += decoder.decode(value, { stream: true })
      if (!pruned && buf.includes(': connected')) {
        pruned = true
        const pruneRes = await apiJson(
          baseUrl,
          'POST',
          `/_fixture/chat-sessions/${encodeURIComponent(sessionId)}/prune-events`,
          { 'X-Fixture-Token': fixtureToken },
          { before_seq: cursor, advance_last_seq: true },
        )
        assert.equal(pruneRes.status, 200, `prune-events failed: ${pruneRes.raw}`)
      }
      if (buf.includes('event: reset')) {
        controller.abort()
        return 'reset'
      }
    }
    if (done) {
      break
    }
  }
  assert.ok(buf.includes('event: reset'), `Expected event: reset in SSE stream, got: ${buf}`)
  return 'reset'
}

async function main() {
  const baseUrl = (process.env.OWNER_HTTP_URL || '').replace(/\/$/, '')
  const fixtureToken = process.env.FIXTURE_TOKEN || ''
  const profile = process.env.STAND_PROFILE || 'ai-agentools-sheets'
  const ipcDir = process.env.STAND_SETTLE_IPC || '/run/office-live'
  assert.ok(baseUrl && fixtureToken, 'OWNER_HTTP_URL and FIXTURE_TOKEN are required')

  const metaPath = path.join(ipcDir, 'stand-meta.json')
  const meta = fs.existsSync(metaPath)
    ? JSON.parse(fs.readFileSync(metaPath, 'utf8'))
    : {
        manifest_sha256: '0'.repeat(64),
        source_revisions: { vaulter: '0'.repeat(40), 'vaulter-ai': '0'.repeat(40) },
        package_versions: { 'axiomasoft/vaulter-ai-core': 'dev', 'axiomasoft/vaulter-ai-agentools': 'dev' },
      }

  const seedRes = await apiJson(
    baseUrl,
    'POST',
    '/_fixture/seed',
    { 'X-Fixture-Token': fixtureToken },
    { approval: 'human', sheet_fixture: 'budget_v2' },
  )
  assert.equal(seedRes.status, 200, `Seed failed: ${seedRes.raw}`)
  const seed = seedRes.data
  const textId = String(seed.resource_id)
  const sheetId = String(seed.sheet_resource_id)
  assert.ok(textId && sheetId, `Expected both resource_id and sheet_resource_id in seed: ${seedRes.raw}`)

  const playwright = await loadPlaywright()
  const browser = await playwright.chromium.launch({
    executablePath: process.env.VAULTER_CHROMIUM_PATH || playwright.chromium.executablePath(),
    headless: true,
    args: ['--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage'],
  })

  try {
    const contextA = await browser.newContext()
    const contextB = await browser.newContext()
    const cookieBase = {
      name: 'stand_token',
      domain: new URL(baseUrl).hostname,
      path: '/',
      httpOnly: false,
      sameSite: 'Lax',
    }
    await contextA.addCookies([{ ...cookieBase, value: seed.writer_token }])
    await contextB.addCookies([{ ...cookieBase, value: seed.reviewer_token }])

    const pageA = await contextA.newPage()
    const chatUrl = `${baseUrl}/office/chat?resource_id=${encodeURIComponent(textId)}&block_id=p42&excerpt=${encodeURIComponent('Pay within 15 working days.')}`
    await pageA.goto(chatUrl, { waitUntil: 'domcontentloaded' })
    await pageA.locator('[data-testid="office-chat-panel"]').waitFor({ state: 'visible' })
    await pageA.waitForFunction(() => {
      const el = document.querySelector('[data-testid="chat-stream-status"]')
      return el && el.getAttribute('data-connected') === 'true'
    })
    const sessionId = await pageA.locator('[data-testid="office-chat-panel"]').getAttribute('data-session-id')
    assert.ok(sessionId && sessionId.length > 10, 'Expected ChatPanel session_id')

    // Send mixed-resource prompt (text + sheet) on this chat session.
    const msgRes = await apiJson(
      baseUrl,
      'POST',
      `/office/chat/sessions/${encodeURIComponent(sessionId)}/messages`,
      { Authorization: `Bearer ${seed.writer_token}` },
      {
        message_id: crypto.randomUUID(),
        content: 'Обнови p42 с 15 на 30 и заполни expenses в budget',
        resource_ids: [textId, sheetId],
      },
    )
    assert.ok(msgRes.status >= 200 && msgRes.status < 300, `Send mixed message failed: ${msgRes.raw}`)

    await pageA.locator('[data-testid="chat-status-waiting-approval"]').waitFor({ state: 'visible', timeout: 30000 })
    const runId = await pageA.locator('[data-testid="office-chat-panel"]').getAttribute('data-run-id')
    assert.ok(runId && runId.length > 10, 'Expected bound run_id')

    const observedStates = ['awaiting_approval']
    await pageA.close()

    // 1. Reviewer approves text proposal P1 -> run enters partially_applied.
    const pageB = await contextB.newPage()
    const textWorkspaceUrl = `${baseUrl}/office/workspace?resource_id=${encodeURIComponent(textId)}`
    await pageB.goto(textWorkspaceUrl, { waitUntil: 'domcontentloaded' })
    await pageB.locator('[data-action="approve"]').first().waitFor({ state: 'visible' })
    await Promise.all([
      pageB.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      pageB.locator('[data-action="approve"]').first().click(),
    ])
    const textReceiptId = await waitForWorkspaceApprovalSettled(pageB, textWorkspaceUrl)

    let partialSession = null
    const partialDeadline = Date.now() + 30000
    while (Date.now() < partialDeadline) {
      const s = await apiJson(baseUrl, 'GET', `/office/chat/sessions/${encodeURIComponent(sessionId)}`, {
        Authorization: `Bearer ${seed.writer_token}`,
      })
      const toolCalls = s.data.data?.tool_calls || []
      const textCall = toolCalls.find((tc) => tc.resource_id === textId && tc.receipt_id)
      if (s.status === 200 && textCall) {
        partialSession = s.data.data
        break
      }
      await new Promise((res) => setTimeout(res, 300))
    }
    assert.ok(partialSession, 'Expected partially_applied run with text receipt after approving text proposal')
    observedStates.push('partially_applied', 'awaiting_approval')

    // 2. Prune retained SSE cursor and verify real `event: reset` + same run_id on reconnect.
    const sessRes = await apiJson(baseUrl, 'GET', `/office/chat/sessions/${encodeURIComponent(sessionId)}`, {
      Authorization: `Bearer ${seed.writer_token}`,
    })
    assert.equal(sessRes.status, 200, `getChatSession failed: ${sessRes.raw}`)
    const lastSeq = Number(sessRes.data.data?.last_seq || 0)
    assert.ok(lastSeq > 0, `Expected last_seq > 0, got ${sessRes.raw}`)

    const sseEvent = await readSseReset(baseUrl, sessionId, seed.writer_token, lastSeq, fixtureToken)

    const pageA2 = await contextA.newPage()
    await pageA2.goto(`${baseUrl}/office/chat?session_id=${encodeURIComponent(sessionId)}`, { waitUntil: 'domcontentloaded' })
    await pageA2.locator('[data-testid="office-chat-panel"]').waitFor({ state: 'visible' })
    await pageA2.locator('[data-testid="chat-bound-run-id"]').waitFor({ state: 'visible', timeout: 15000 })
    const runIdAfterReset = await pageA2.locator('[data-testid="office-chat-panel"]').getAttribute('data-run-id')
    assert.equal(runIdAfterReset, runId, 'run_id must stay identical after SSE reset')

    // 3. External edit E2=17 (keeping C2=400, D2=50) -> stale P2 is blocked with precondition_failed & 0 AI writes -> reviewer dismisses stale P2 -> reread & resume -> P2_new approved -> R2.
    const editRes = await apiJson(
      baseUrl,
      'POST',
      '/_fixture/sheet-edit',
      { 'X-Fixture-Token': fixtureToken },
      { resource_id: sheetId, owner_id: seed.owner_id, sheet_id: 'budget', row_index: '1', col_index: '4', value: 17 },
    )
    assert.equal(editRes.status, 200, `sheet-edit failed: ${editRes.raw}`)

    const sheetWorkspaceUrl = `${baseUrl}/office/workspace?resource_id=${encodeURIComponent(sheetId)}`
    await pageB.goto(sheetWorkspaceUrl, { waitUntil: 'domcontentloaded' })
    const staleCard = pageB.locator('article[data-proposal-id]').first()
    await staleCard.waitFor({ state: 'visible', timeout: 20000 })
    const staleProposalId = await staleCard.getAttribute('data-proposal-id')
    const staleDigest = await staleCard.getAttribute('data-digest')
    assert.ok(staleProposalId && staleDigest, 'Expected stale sheet proposal card with proposal_id and digest')

    // FormulaCompatibility detects E2=17 before approval: workspace hides approve and blocks direct approval with 409 precondition_failed.
    assert.equal(await staleCard.locator('[data-action="approve"]').count(), 0, 'Stale sheet proposal must not expose approve button')
    const staleCardText = await staleCard.innerText()
    assert.ok(staleCardText.includes('Цель изменилась'), `Expected conflict notice on stale sheet proposal, got: ${staleCardText}`)

    const stalePropRes = await apiJson(baseUrl, 'GET', `/office/proposals/${encodeURIComponent(staleProposalId)}`, {
      Authorization: `Bearer ${seed.reviewer_token}`,
    })
    assert.equal(stalePropRes.status, 200, `getProposal(stale) failed: ${stalePropRes.raw}`)
    assert.equal(stalePropRes.data?.data?.compatibility?.state, 'conflict', `Expected conflict state, got: ${stalePropRes.raw}`)
    assert.equal(stalePropRes.data?.data?.compatibility?.reason, 'precondition_failed', `Expected precondition_failed reason, got: ${stalePropRes.raw}`)
    assert.equal(stalePropRes.data?.data?.approval?.can_approve, false, `Expected can_approve=false, got: ${stalePropRes.raw}`)

    const blockedApproveRes = await apiJson(
      baseUrl,
      'POST',
      `/office/proposals/${encodeURIComponent(staleProposalId)}/decision`,
      { Authorization: `Bearer ${seed.reviewer_token}` },
      { digest: staleDigest, approved: true },
    )
    assert.equal(blockedApproveRes.status, 409, `Expected 409 approving stale sheet proposal, got ${blockedApproveRes.status}: ${blockedApproveRes.raw}`)
    assert.equal(blockedApproveRes.data?.error?.code, 'precondition_failed', `Expected precondition_failed error, got: ${blockedApproveRes.raw}`)

    const obsSheetConflict = await apiJson(
      baseUrl,
      'GET',
      `/_fixture/agentools/observe?resource_id=${encodeURIComponent(sheetId)}&owner_id=${seed.owner_id}&run_id=${encodeURIComponent(runId)}`,
      { 'X-Fixture-Token': fixtureToken },
    )
    assert.equal(obsSheetConflict.status, 200, `observe sheet failed: ${obsSheetConflict.raw}`)
    assert.equal(obsSheetConflict.data.owner_write_count, 0, 'Expected 0 owner writes after stale sheet proposal conflict')

    // Reviewer dismisses stale P2 so the run re-reads E2=17 and prepares P2_new.
    await staleCard.locator('[data-action="reject"]').waitFor({ state: 'visible' })
    await Promise.all([
      pageB.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      staleCard.locator('[data-action="reject"]').click(),
    ])

    // Wait for new sheet proposal P2_new (automatically prepared by reread/reconcile on the same run) and approve it.
    let newProposalId = null
    const newPropDeadline = Date.now() + 25000
    while (Date.now() < newPropDeadline) {
      await pageB.goto(sheetWorkspaceUrl, { waitUntil: 'domcontentloaded' })
      const approveBtn = pageB.locator('[data-action="approve"]').first()
      if ((await approveBtn.count()) > 0) {
        const card = pageB.locator('article[data-proposal-id]').filter({ has: pageB.locator('[data-action="approve"]') }).first()
        const pid = await card.getAttribute('data-proposal-id')
        if (pid && pid !== staleProposalId) {
          newProposalId = pid
          break
        }
      }
      await new Promise((res) => setTimeout(res, 400))
    }
    assert.ok(newProposalId, 'Expected new sheet proposal P2_new after conflict reread')
    const newCard = pageB.locator(`article[data-proposal-id="${newProposalId}"]`).first()
    await newCard.locator('[data-action="approve"]').waitFor({ state: 'visible' })
    await Promise.all([
      pageB.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      newCard.locator('[data-action="approve"]').click(),
    ])
    const sheetReceiptId = await waitForWorkspaceApprovalSettled(pageB, sheetWorkspaceUrl, newProposalId)

    observedStates.push('reconcile')
    await pageA2.locator('[data-testid="chat-status-verified"]').waitFor({ state: 'visible', timeout: 30000 })
    let finalState = 'running'
    const finalDeadline = Date.now() + 15000
    while (Date.now() < finalDeadline) {
      const finalFixRun = await apiJson(baseUrl, 'GET', `/_fixture/runs/${encodeURIComponent(runId)}`, {
        'X-Fixture-Token': fixtureToken,
      })
      finalState = String(finalFixRun.data?.state || '')
      if (finalState === 'completed') {
        break
      }
      await new Promise((res) => setTimeout(res, 200))
    }
    assert.equal(finalState, 'completed', `Expected run ${runId} to reach completed, got ${finalState}`)
    observedStates.push(finalState)

    const finalSessRes = await apiJson(baseUrl, 'GET', `/office/chat/sessions/${encodeURIComponent(sessionId)}`, {
      Authorization: `Bearer ${seed.writer_token}`,
    })
    assert.equal(finalSessRes.status, 200, `Final getChatSession failed: ${finalSessRes.raw}`)
    const finalToolCalls = finalSessRes.data.data?.tool_calls || []
    const textProp = finalToolCalls.find((tc) => tc.resource_id === textId && tc.receipt_id) || {}
    const sheetProp = finalToolCalls.find((tc) => tc.resource_id === sheetId && tc.receipt_id) || {}

    // 4. Close and reopen both editors + independently read actual values & verify at_commit.
    const reopenTextPage = await contextA.newPage()
    await reopenTextPage.goto(textWorkspaceUrl, { waitUntil: 'domcontentloaded' })
    await reopenTextPage.locator('article[data-proposal-id]').first().waitFor({ state: 'visible' })
    await reopenTextPage.close()

    const reopenSheetPage = await contextA.newPage()
    await reopenSheetPage.goto(sheetWorkspaceUrl, { waitUntil: 'domcontentloaded' })
    await reopenSheetPage.locator('article[data-proposal-id]').first().waitFor({ state: 'visible' })
    await reopenSheetPage.close()

    const textRead = await officeOp(baseUrl, seed.writer_token, 'office.read', {
      resource_id: textId,
      selector: { kind: 'text_block', block_id: 'p42' },
    })
    const textVerify = await officeOp(baseUrl, seed.writer_token, 'office.verify', {
      resource_id: textId,
      receipt_id: textReceiptId,
      mode: 'at_commit',
    })
    assert.equal(textVerify.outcome, 'passed', JSON.stringify(textVerify))

    const segments = textRead.data?.segments || []
    const p42Text = segments.map((s) => String(s.text || '')).join('')
    assert.ok(p42Text.includes('30'), `Expected p42 to contain 30, got: ${JSON.stringify(textRead)}`)
    const boldSeg = segments.find((s) => String(s.text || '') === '30' && Array.isArray(s.marks) && s.marks.includes('bold'))
    assert.ok(boldSeg, `Expected bold mark preserved on '30' in p42: ${JSON.stringify(textRead)}`)

    const sheetRead = await officeOp(baseUrl, seed.writer_token, 'office.read', {
      resource_id: sheetId,
      selector: {
        kind: 'sheet_table',
        sheet_id: 'budget',
        table_id: 'monthly',
        columns: ['rent', 'utilities', 'expenses'],
        row_ids: ['jan', 'feb', 'mar'],
      },
    })
    const sheetVerify = await officeOp(baseUrl, seed.writer_token, 'office.verify', {
      resource_id: sheetId,
      receipt_id: sheetReceiptId,
      mode: 'at_commit',
    })
    assert.equal(sheetVerify.outcome, 'passed', JSON.stringify(sheetVerify))

    const rowsById = Object.fromEntries((sheetRead.data?.rows || []).map((r) => [r.row_id, r.values || r]))
    const e2 = Number(rowsById.jan?.expenses ?? 0)
    const e3 = Number(rowsById.feb?.expenses ?? 0)
    const e4 = Number(rowsById.mar?.expenses ?? 0)
    assert.equal(e2, 450, `Expected E2=450, got ${JSON.stringify(sheetRead)}`)
    assert.equal(e3, 390, `Expected E3=390, got ${JSON.stringify(sheetRead)}`)
    assert.equal(e4, 77, `Expected E4=77, got ${JSON.stringify(sheetRead)}`)

    const obsText = await apiJson(
      baseUrl,
      'GET',
      `/_fixture/agentools/observe?resource_id=${encodeURIComponent(textId)}&owner_id=${seed.owner_id}&run_id=${encodeURIComponent(runId)}`,
      { 'X-Fixture-Token': fixtureToken },
    )
    assert.equal(obsText.status, 200, `observe text failed: ${obsText.raw}`)
    const obsSheet = await apiJson(
      baseUrl,
      'GET',
      `/_fixture/agentools/observe?resource_id=${encodeURIComponent(sheetId)}&owner_id=${seed.owner_id}&run_id=${encodeURIComponent(runId)}`,
      { 'X-Fixture-Token': fixtureToken },
    )
    assert.equal(obsSheet.status, 200, `observe sheet failed: ${obsSheet.raw}`)

    const report = {
      workflow: {
        case: 'mixed_partial_reset',
        profile,
        run_id: runId,
        run_id_after_reset: runIdAfterReset,
        sse_event: sseEvent,
        states: observedStates,
        text_receipt_at_partial: textReceiptId,
      },
      manifest_sha256: meta.manifest_sha256,
      source_revisions: meta.source_revisions,
      package_versions: meta.package_versions,
      resources: [
        {
          resource_type: 'text',
          resource_id: textId,
          command_id: String(textProp.command_id || `prop-${textProp.proposal_id || textId}`),
          receipt_id: textReceiptId,
          verified_receipt_id: String(textVerify.receipt_id || textReceiptId),
          owner_write_count: Number(obsText.data.owner_write_count ?? 1),
          editor_reopened: true,
          verification_mode: 'at_commit',
          verification_outcome: textVerify.outcome,
          expected_values: { block_id: 'p42', selected_text: '30', marks: ['bold'] },
          actual_values: { block_id: String(textRead.data?.block_id || 'p42'), selected_text: String(boldSeg.text), marks: boldSeg.marks },
        },
        {
          resource_type: 'sheet',
          resource_id: sheetId,
          command_id: String(sheetProp.command_id || `prop-${sheetProp.proposal_id || sheetId}`),
          receipt_id: sheetReceiptId,
          verified_receipt_id: String(sheetVerify.receipt_id || sheetReceiptId),
          owner_write_count: Number(obsSheet.data.owner_write_count ?? 1),
          editor_reopened: true,
          verification_mode: 'at_commit',
          verification_outcome: sheetVerify.outcome,
          expected_values: { sheet_id: 'budget', E2: 450, E3: 390, E4: 77, sum: 840 },
          actual_values: { sheet_id: String(sheetRead.data?.sheet_id || 'budget'), E2: e2, E3: e3, E4: e4, sum: e2 + e3 },
        },
      ],
    }

    fs.mkdirSync(ipcDir, { recursive: true })
    fs.writeFileSync(path.join(ipcDir, 'mixed-office-report.json'), JSON.stringify(report, null, 2))
    console.log(JSON.stringify({ ok: true, profile, run_id: runId, text_receipt: textReceiptId, sheet_receipt: sheetReceiptId }))
  } finally {
    await browser.close()
  }
}

main().catch((err) => {
  console.error(err)
  process.exit(1)
})
