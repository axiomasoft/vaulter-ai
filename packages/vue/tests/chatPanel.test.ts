import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import {
  ChatPanel,
  createOfficeWorkspaceClient,
  normalizeChatSelection,
  useOfficeChat,
  type ConnectChatEventsOptions,
  type ChatSessionDetails,
  type ProposalDetails,
} from '../src'

function encodeSse(frames: string[]): ReadableStream<Uint8Array> {
  const encoder = new TextEncoder()
  return new ReadableStream({
    start(controller) {
      for (const frame of frames) {
        controller.enqueue(encoder.encode(frame))
      }
      controller.close()
    },
  })
}

function makePendingProposal(proposalId: string, runId: string): ProposalDetails {
  return {
    proposal_id: proposalId,
    digest: 'd'.repeat(64),
    initiator: 'user/10',
    tenant_id: '61',
    project_scope: 'default',
    resource: {
      resource_id: 'doc-1',
      resource_type: 'text',
      title: 'Договор поставки',
    },
    command: 'text.replace_exact@1',
    base: { generation: 1, position: 1 },
    targets: ['p42'],
    summary: 'Заменить 15 на 30',
    diff: null,
    approval: {
      mode: 'human',
      decision: 'pending',
      human_status: 'pending',
      reviewer: null,
      decided_at: null,
      expires_at: '2026-11-24T00:00:00Z',
      expired: false,
      can_approve: true,
      can_reject: true,
    },
    execution: {
      owner_status: 'not_started',
      command_id: null,
      owner_key: 'documents.single_text@1',
      dispatch_state: null,
      receipt_id: null,
      marker: null,
      rejection_reason: null,
    },
    verification: {
      status: 'unverified',
      mode: null,
      outcome: null,
      marker: null,
      checks: null,
    },
    run: {
      run_id: runId,
      state: 'awaiting_approval',
      step_id: 2,
    },
  }
}

describe('@vaulter/ai-vue ChatPanel & useOfficeChat', () => {
  it('binds to run_id, sends bounded selection, reconnects via Last-Event-ID, and renders distinct lifecycle statuses', async () => {
    const sessionId = '019a0000-0000-7000-8000-00000000c001'
    const runId = '019a0000-0000-7000-8000-00000000r001'
    const proposalId = '019a0000-0000-7000-8000-00000000p001'
    const eventHeaders: Record<string, string>[] = []
    let sseConnectionAttempt = 0

    const initialSession: ChatSessionDetails = {
      session_id: sessionId,
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 0,
      provider: {
        configured: true,
        connection: 'office_model',
        driver: 'openai',
        model: 'gpt-4o-mini',
        hint: 'office_model',
      },
      runs: [],
      tool_calls: [],
      messages: [],
    }

    const proposal = makePendingProposal(proposalId, runId)

    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      if (url.endsWith('/chat/sessions') && init?.method === 'POST') {
        return new Response(JSON.stringify({ data: initialSession }), { status: 201 })
      }
      if (url.includes(`/chat/sessions/${sessionId}/messages`) && init?.method === 'POST') {
        return new Response(JSON.stringify({ data: { message_id: 'msg-1', run_id: runId } }), { status: 202 })
      }
      if (url.includes(`/proposals/${proposalId}`) && !url.includes('/decision')) {
        return new Response(JSON.stringify({ data: proposal }), { status: 200 })
      }
      if (url.includes(`/chat/sessions/${sessionId}/events`)) {
        sseConnectionAttempt += 1
        eventHeaders.push((init?.headers ?? {}) as Record<string, string>)

        if (sseConnectionAttempt === 1) {
          return new Response(encodeSse([
            `: connected\n\n`,
            `id: 1\nevent: assistant.delta\ndata: ${JSON.stringify({ run_id: runId, text: 'Черновик: ' })}\n\n`,
            `id: 2\nevent: assistant.interrupted\ndata: ${JSON.stringify({ run_id: runId })}\n\n`,
          ]), {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          })
        }

        if (sseConnectionAttempt === 2) {
          return new Response(encodeSse([
            `id: 3\nevent: assistant.delta\ndata: ${JSON.stringify({ run_id: runId, text: 'подготовлено предложение.' })}\n\n`,
            `id: 4\nevent: approval.required\ndata: ${JSON.stringify({ run_id: runId, call_id: 'c-1', proposal_id: proposalId })}\n\n`,
          ]), {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          })
        }

        if (sseConnectionAttempt === 3) {
          return new Response(encodeSse([
            `id: 5\nevent: tool.committed\ndata: ${JSON.stringify({ run_id: runId, call_id: 'c-1', proposal_id: proposalId, command_id: 'cmd-9', receipt_id: 'rcpt-9' })}\n\n`,
          ]), {
            status: 200,
            headers: { 'Content-Type': 'text/event-stream' },
          })
        }

        return new Response(encodeSse([
          `id: 6\nevent: tool.verified\ndata: ${JSON.stringify({ run_id: runId, call_id: 'c-1', proposal_id: proposalId, command_id: 'cmd-9', receipt_id: 'rcpt-9', verification: { ok: true, result: { outcome: 'passed' } } })}\n\n`,
          `id: 7\nevent: run.finished\ndata: ${JSON.stringify({ run_id: runId, state: 'completed', error: null })}\n\n`,
        ]), {
          status: 200,
          headers: { 'Content-Type': 'text/event-stream' },
        })
      }

      return new Response(JSON.stringify({ data: initialSession }), { status: 200 })
    })

    const client = createOfficeWorkspaceClient({
      baseUrl: 'https://host.example',
      fetchImpl: fetchMock as unknown as typeof fetch,
    })

    const hugeExcerpt = 'x'.repeat(2500)
    const wrapper = mount(ChatPanel, {
      props: {
        client,
        resourceIds: ['doc-1'],
        selection: {
          kind: 'text_block',
          resource_id: 'doc-1',
          block_id: 'p42',
          excerpt: hugeExcerpt,
          start_utf16: 0,
          end_utf16: 5000,
        },
        baseReconnectDelayMs: 5,
        maxReconnectAttempts: 5,
      },
    })

    await flushPromises()
    expect(wrapper.get('[data-testid="chat-session-id"]').text()).toContain(sessionId)
    expect(wrapper.get('[data-testid="chat-provider-status"]').text()).toContain('openai')
    expect(wrapper.get('[data-testid="chat-provider-status"]').text()).not.toContain('sk-')

    // Submit message with bounded selection
    await wrapper.get('[data-testid="chat-input"]').setValue('Обнови срок на 30 дней')
    await wrapper.get('[data-testid="chat-composer"]').trigger('submit')

    // Wait for all 4 SSE windows with reconnects to drain cleanly
    for (let i = 0; i < 20 && sseConnectionAttempt < 4; i += 1) {
      await new Promise((resolve) => setTimeout(resolve, 15))
      await flushPromises()
    }
    await new Promise((resolve) => setTimeout(resolve, 25))
    await flushPromises()

    // Check Last-Event-ID cursors forwarded on reconnects
    expect(eventHeaders[0]?.['Last-Event-ID']).toBe('0')
    expect(eventHeaders[1]?.['Last-Event-ID']).toBe('2')
    expect(eventHeaders[2]?.['Last-Event-ID']).toBe('4')
    expect(eventHeaders[3]?.['Last-Event-ID']).toBe('5')

    // Check bounded selection sent in POST /messages was truncated <= 2048 bytes
    const messageCall = fetchMock.mock.calls.find(([u]) => String(u).includes('/messages'))
    expect(messageCall).toBeDefined()
    const postedBody = JSON.parse(String(messageCall?.[1]?.body ?? '{}'))
    expect(postedBody.selection.block_id).toBe('p42')
    expect(postedBody.selection.excerpt.length).toBeLessThanOrEqual(2048)
    expect(postedBody.selection.end_utf16).toBeLessThanOrEqual(2048)

    // Bound run_id, interrupted badge, owner committed, and verified badges must all be cleanly tracked
    expect(wrapper.get('[data-testid="chat-bound-run-id"]').text()).toContain(runId)
    expect(wrapper.find('[data-testid="chat-status-interrupted"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chat-status-owner-committed"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chat-status-verified"]').exists()).toBe(true)

    // The stream resumed without tool.requested and GET /proposals still returns a stale pending card.
    expect(wrapper.find('[data-testid="chat-status-waiting-approval"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="chat-proposals"] [data-proposal-id]').exists()).toBe(false)

    // Interrupted fragment stayed separated from resumed fragment
    const fragments = wrapper.findAll('.vai-chat-fragment')
    expect(fragments.length).toBeGreaterThanOrEqual(2)
    expect(fragments[0].attributes('data-interrupted')).toBe('true')
    expect(fragments[1].attributes('data-interrupted')).toBe('false')
    expect(wrapper.text()).toContain('Черновик:')
    expect(wrapper.text()).toContain('подготовлено предложение.')
    wrapper.unmount()
  })

  it('revalidates the transcript and redacts revoked content on an idle SSE reconnect', async () => {
    const sessionId = '019a0000-0000-7000-8000-00000000c002'
    const runId = '019a0000-0000-7000-8000-00000000r002'
    let stage: 'initial' | 'revoked' = 'initial'
    let sseAttempt = 0

    const visibleSession: ChatSessionDetails = {
      session_id: sessionId,
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 0,
      provider: { configured: true, connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', hint: null },
      runs: [{ run_id: runId, state: 'completed', channel: 'chat', created_at: '2026-11-23T00:00:00Z', updated_at: '2026-11-23T00:00:00Z' }],
      tool_calls: [{
        call_id: 'c-secret', run_id: runId, step_id: 1, tool: 'office.commit', tool_version: '1',
        state: 'verified', resource_id: 'doc-secret', proposal_id: null, command_id: 'cmd-secret', receipt_id: 'rcpt-secret',
      }],
      messages: [
        {
          message_id: 'm1',
          role: 'user',
          run_id: runId,
          content: 'СЕКРЕТНЫЙ ТЕКСТ ПОЛЬЗОВАТЕЛЯ',
          selection: { kind: 'text_block', resource_id: 'doc-secret', block_id: 'p1', excerpt: 'секретная выдержка' },
        },
      ],
    }

    const revokedSession: ChatSessionDetails = {
      session_id: sessionId,
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 2,
      provider: { configured: true, connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', hint: null },
      runs: [{ run_id: runId, state: 'completed', channel: 'chat', created_at: '2026-11-23T00:00:00Z', updated_at: '2026-11-23T00:00:00Z' }],
      tool_calls: [{ call_id: 'c-secret', run_id: runId, hidden: true }],
      messages: [{ message_id: 'm1', hidden: true }],
    }

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input)
      if (url.endsWith(`/chat/sessions/${sessionId}`)) {
        return new Response(JSON.stringify({ data: stage === 'initial' ? visibleSession : revokedSession }), { status: 200 })
      }
      if (url.includes(`/chat/sessions/${sessionId}/events`)) {
        sseAttempt += 1
        if (sseAttempt === 1) {
          return new Response(encodeSse([
            `id: 1\nevent: assistant.delta\ndata: ${JSON.stringify({ run_id: runId, text: 'СЕКРЕТНЫЙ ОТВЕТ' })}\n\n`,
          ]), { status: 200, headers: { 'Content-Type': 'text/event-stream' } })
        }
        stage = 'revoked'
        return new Response(encodeSse([`: idle\n\n`]), { status: 200, headers: { 'Content-Type': 'text/event-stream' } })
      }
      return new Response(JSON.stringify({ data: revokedSession }), { status: 200 })
    })

    const client = createOfficeWorkspaceClient({
      baseUrl: 'https://host.example',
      fetchImpl: fetchMock as unknown as typeof fetch,
    })

    const wrapper = mount(ChatPanel, {
      props: {
        client,
        sessionId,
        baseReconnectDelayMs: 5,
        maxReconnectAttempts: 2,
      },
    })

    for (let i = 0; i < 15 && sseAttempt < 2; i += 1) {
      await new Promise((resolve) => setTimeout(resolve, 15))
      await flushPromises()
    }
    await new Promise((resolve) => setTimeout(resolve, 25))
    await flushPromises()

    expect(wrapper.find('[data-testid="chat-redacted-banner"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chat-hidden-fragment"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chat-hidden-tool-call"]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('СЕКРЕТНЫЙ ТЕКСТ ПОЛЬЗОВАТЕЛЯ')
    expect(wrapper.text()).not.toContain('СЕКРЕТНЫЙ ОТВЕТ')
    expect(wrapper.text()).not.toContain('секретная выдержка')
    expect(wrapper.text()).not.toContain('rcpt-secret')
    expect(wrapper.find('[data-testid="chat-status-verified"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('restores an interrupted draft at the snapshot cursor without treating a read as receipt verification', async () => {
    const sessionId = 'session-reload'
    const runId = 'run-reload'
    const snapshot: ChatSessionDetails = {
      session_id: sessionId,
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 2,
      provider: { configured: false, connection: '', driver: null, model: null, hint: null },
      runs: [{ run_id: runId, state: 'reconcile', channel: 'chat', created_at: '', updated_at: '' }],
      tool_calls: [{
        call_id: 'read-1', run_id: runId, step_id: 1, tool: 'office.read', tool_version: '1',
        state: 'verified', resource_id: 'doc-1', proposal_id: null, command_id: null, receipt_id: null,
      }, {
        call_id: 'status-1', run_id: runId, step_id: 2, tool: 'office.status', tool_version: '1',
        state: 'verified', resource_id: 'doc-1', proposal_id: null, command_id: 'cmd-1', receipt_id: 'rcpt-1',
      }],
      messages: [],
      live_fragments: [{ run_id: runId, seqs: [1, 2], text: 'Unfinished draft', interrupted: true, reason: 'provider_unavailable', hidden: false }],
    }
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (String(input).includes('/events')) {
        expect((init?.headers as Record<string, string>)['Last-Event-ID']).toBe('2')
        return new Response(encodeSse([': idle\n\n']))
      }
      return new Response(JSON.stringify({ data: snapshot }))
    })
    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, { props: { client, sessionId, maxReconnectAttempts: 0 } })

    await flushPromises()
    expect(wrapper.text()).toContain('Unfinished draft')
    expect(wrapper.get('[data-testid="chat-provider-interrupted"]').text()).toContain('продолжить вручную')
    expect(wrapper.find('[data-testid="chat-status-interrupted"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chat-status-verified"]').exists()).toBe(false)

    wrapper.unmount()
  })

  it('rebinds the run and proposal cards when the bound session changes', async () => {
    const sessionA = 'session-a'
    const sessionB = 'session-b'
    const runA = 'run-a'
    const runB = 'run-b'
    const proposalA = 'proposal-a'
    const proposalB = 'proposal-b'
    const provider = { configured: false, connection: '', driver: null, model: null, hint: null }
    const snapshot = (sessionId: string, runId: string, proposalId: string): ChatSessionDetails => ({
      session_id: sessionId,
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 1,
      provider,
      runs: [{ run_id: runId, state: 'awaiting_approval', channel: 'chat', created_at: '', updated_at: '' }],
      tool_calls: [{
        call_id: `call-${proposalId}`, run_id: runId, step_id: 1, tool: 'office.commit', tool_version: '1',
        state: 'awaiting_approval', resource_id: 'doc-1', proposal_id: proposalId, command_id: null, receipt_id: null,
      }],
      messages: [],
    })
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input)
      if (url.includes('/events')) {
        return new Response(encodeSse([': idle\n\n']))
      }
      if (url.includes(`/proposals/${proposalA}`)) {
        return new Response(JSON.stringify({ data: makePendingProposal(proposalA, runA) }))
      }
      if (url.includes(`/proposals/${proposalB}`)) {
        return new Response(JSON.stringify({ data: makePendingProposal(proposalB, runB) }))
      }
      if (url.endsWith(`/chat/sessions/${sessionB}`)) {
        return new Response(JSON.stringify({ data: snapshot(sessionB, runB, proposalB) }))
      }
      return new Response(JSON.stringify({ data: snapshot(sessionA, runA, proposalA) }))
    })
    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, { props: { client, sessionId: sessionA, maxReconnectAttempts: 0 } })

    await flushPromises()
    expect(wrapper.get('[data-testid="chat-bound-run-id"]').text()).toContain(runA)
    expect(wrapper.get('[data-testid="chat-proposals"]').text()).toContain(proposalA)

    await wrapper.setProps({ sessionId: sessionB })
    await flushPromises()

    expect(wrapper.get('[data-testid="chat-bound-run-id"]').text()).toContain(runB)
    expect(wrapper.get('[data-testid="chat-proposals"]').text()).toContain(proposalB)
    expect(wrapper.get('[data-testid="chat-proposals"]').text()).not.toContain(proposalA)
    wrapper.unmount()
  })

  it('stops after discovering that the session is expired during a cursor reset', async () => {
    const snapshot: ChatSessionDetails = {
      session_id: 'session-expired',
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 1,
      provider: { configured: false, connection: '', driver: null, model: null, hint: null },
      runs: [],
      tool_calls: [],
      messages: [{ message_id: 'm1', role: 'user', run_id: null, content: 'Expired content' }],
    }
    let streamRequests = 0
    let snapshotRequests = 0
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      if (String(input).includes('/events')) {
        streamRequests += 1
      } else if (snapshotRequests++ === 0) {
        return new Response(JSON.stringify({ data: snapshot }))
      }
      return new Response(JSON.stringify({ error: { code: 'cursor_expired', retryable: false } }), { status: 410 })
    })
    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, {
      props: { client, sessionId: snapshot.session_id, maxReconnectAttempts: 2, baseReconnectDelayMs: 1 },
    })

    await flushPromises()
    expect(wrapper.get('[data-testid="chat-error"]').text()).toContain('cursor_expired')
    expect(wrapper.text()).not.toContain('Expired content')
    expect(streamRequests).toBe(1)
    expect(snapshotRequests).toBe(2)
    wrapper.unmount()
  })

  it.each([false, true])('recovers a stale cursor once and stops if the reset repeats (%s)', async (resetRepeats) => {
    const snapshot: ChatSessionDetails = {
      session_id: 'session-reset',
      state: 'active',
      profile_revision: 'rev-1',
      last_seq: 3,
      provider: { configured: false, connection: '', driver: null, model: null, hint: null },
      runs: [],
      tool_calls: [],
      messages: [],
    }
    const cursors: string[] = []
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (!String(input).includes('/events')) {
        return new Response(JSON.stringify({ data: snapshot }))
      }
      cursors.push((init?.headers as Record<string, string>)['Last-Event-ID'])
      if (cursors.length === 1 || resetRepeats) {
        return new Response(JSON.stringify({ error: { code: 'cursor_expired', retryable: false } }), { status: 410 })
      }
      return new Response(encodeSse([': idle\n\n']))
    })
    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, {
      props: { client, initialSession: { ...snapshot, last_seq: 9 }, maxReconnectAttempts: 0 },
    })

    await flushPromises()
    expect(cursors).toEqual(['9', '3'])
    expect(wrapper.find('[data-testid="chat-error"]').exists()).toBe(resetRepeats)
    wrapper.unmount()
  })

  it('supports run cancel, run retry, session switching, custom i18n messages, and named slots', async () => {
    const { default: ProposalCard } = await import('../src/components/ProposalCard.vue')
    const { default: ProposalReviewPanel } = await import('../src/components/ProposalReviewPanel.vue')

    const s1 = '019a0000-0000-7000-8000-000000000001'
    const s2 = '019a0000-0000-7000-8000-000000000002'
    const run1 = '019a0000-0000-7000-8000-000000000011'
    const run2 = '019a0000-0000-7000-8000-000000000012'
    let activeRunState = 'running'
    const calls: string[] = []

    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      calls.push(`${init?.method ?? 'GET'} ${url}`)
      if (url.endsWith('/office/chat/sessions')) {
        return new Response(JSON.stringify({
          data: {
            sessions: [
              { session_id: s1, state: 'active', last_seq: 1 },
              { session_id: s2, state: 'active', last_seq: 0 },
            ],
            next_cursor: null,
          },
        }))
      }
      if (url.endsWith(`/office/chat/sessions/${s1}/runs/${run1}/cancel`)) {
        activeRunState = 'cancelled'
        return new Response(JSON.stringify({ data: { run_id: run1, state: 'cancelled' } }))
      }
      if (url.endsWith(`/office/chat/sessions/${s1}/runs/${run1}/retry`)) {
        activeRunState = 'running'
        return new Response(JSON.stringify({ data: { run_id: run2 } }), { status: 202 })
      }
      if (url.includes(`/office/chat/sessions/${s2}`) && !url.includes('/events')) {
        return new Response(JSON.stringify({
          data: {
            session_id: s2,
            state: 'active',
            profile_revision: '1',
            last_seq: 0,
            provider: { connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', configured: true, hint: null },
            runs: [],
            tool_calls: [],
            messages: [],
          },
        }))
      }
      if (url.includes(`/office/chat/sessions/${s1}`) && !url.includes('/events')) {
        return new Response(JSON.stringify({
          data: {
            session_id: s1,
            state: 'active',
            profile_revision: '1',
            last_seq: 1,
            provider: { connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', configured: true, hint: null },
            runs: [{ run_id: run1, state: activeRunState, channel: 'chat', created_at: '2026-11-24T12:00:00Z', updated_at: '2026-11-24T12:00:01Z' }],
            tool_calls: [],
            messages: [],
          },
        }))
      }
      return new Response(encodeSse([': idle\n\n']))
    })

    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, {
      props: {
        client,
        autoLoadSessions: true,
        initialSession: {
          session_id: s1,
          state: 'active',
          profile_revision: '1',
          last_seq: 1,
          provider: { connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', configured: true, hint: null },
          runs: [{ run_id: run1, state: 'running', channel: 'chat', created_at: '2026-11-24T12:00:00Z', updated_at: '2026-11-24T12:00:01Z' }],
          tool_calls: [],
          messages: [],
        },
        messages: {
          sessionLabel: 'Session:',
          cancelRunButton: 'Cancel run',
          retryRunButton: 'Retry run',
          sendButton: 'Send',
          newSessionButton: 'New session',
          statusCancelled: 'Cancelled',
        },
      },
    })

    await flushPromises()
    expect(wrapper.text()).toContain('Session:')
    expect(wrapper.text()).toContain('Cancel run')
    expect(wrapper.find('[data-testid="chat-session-select"]').exists()).toBe(true)

    await wrapper.get('[data-testid="chat-cancel-run"]').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.includes(`/runs/${run1}/cancel`))).toBe(true)
    expect(wrapper.find('[data-testid="chat-retry-run"]').exists()).toBe(true)

    await wrapper.get('[data-testid="chat-retry-run"]').trigger('click')
    await flushPromises()
    expect(calls.some((c) => c.includes(`/runs/${run1}/retry`))).toBe(true)

    await wrapper.get('[data-testid="chat-session-select"]').setValue(s2)
    await flushPromises()
    expect(wrapper.get('[data-testid="chat-session-id"]').text()).toContain(s2)
    wrapper.unmount()

    const card = mount(ProposalCard, {
      props: {
        proposal: {
          tenant_id: 't1',
          project_scope: 'default',
          proposal_id: 'p-1',
          command: 'text.replace_exact@1',
          digest: 'a'.repeat(64),
          summary: 'Replace 15 with 30',
          initiator: 'user/1',
          base: { generation: 0, position: 1 },
          targets: ['b1'],
          resource: { resource_id: 'doc-1', title: 'Doc', resource_type: 'text' },
          approval: {
            mode: 'human',
            decision: 'pending',
            human_status: 'pending',
            can_approve: true,
            can_reject: true,
            reviewer: null,
            decided_at: null,
            expires_at: '2026-11-25T00:00:00Z',
            expired: false,
          },
          execution: {
            owner_key: 'documents.single_text@1',
            owner_status: 'not_started',
            dispatch_state: null,
            command_id: null,
            receipt_id: null,
            marker: null,
            rejection_reason: null,
          },
          verification: { status: 'unverified', mode: null, outcome: null, marker: null, checks: null },
          diff: null,
          run: null,
        },
        messages: {
          acceptButton: 'Approve',
          rejectButton: 'Reject',
          resourceLabel: 'Resource:',
          initiatorLabel: 'Initiator:',
          statusPending: 'Awaiting approval',
        },
      },
      slots: {
        actions: '<button data-testid="custom-card-action">Custom</button>',
      },
    })
    expect(card.text()).toContain('Resource: doc-1')
    expect(card.text()).toContain('Awaiting approval')
    expect(card.find('[data-testid="custom-card-action"]').exists()).toBe(true)
    card.unmount()

    const review = mount(ProposalReviewPanel, {
      props: {
        client,
        autoLoad: false,
        messages: { emptyState: 'No pending proposals.' },
      },
      slots: {
        header: '<div data-testid="custom-review-header">Review Header</div>',
      },
    })
    expect(review.find('[data-testid="custom-review-header"]').exists()).toBe(true)
    expect(review.get('[data-testid="proposals-empty"]').text()).toBe('No pending proposals.')
    review.unmount()
  })

  it('refreshes the chat session immediately on SSE EOF before reconnect backoff', async () => {
    const sessionId = '019a0000-0000-7000-8000-00000000c099'
    let sessionFetches = 0
    let eventStreams = 0

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = typeof input === 'string' ? input : input.toString()
      if (url.endsWith(`/office/chat/sessions/${sessionId}`)) {
        sessionFetches += 1
        return new Response(JSON.stringify({
          data: {
            session_id: sessionId,
            state: 'active',
            profile_revision: 'rev-1',
            last_seq: sessionFetches >= 1 ? 1 : 0,
            provider: { configured: true, connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', hint: 'office_model' },
            runs: [{ run_id: 'r-eof', state: sessionFetches >= 1 ? 'completed' : 'running', channel: 'chat', created_at: '2026-11-24T12:00:00Z', updated_at: '2026-11-24T12:00:01Z' }],
            tool_calls: [],
            messages: sessionFetches >= 1
              ? [{ message_id: 'm-eof', role: 'assistant', content: 'Recovered via EOF refresh', created_at: '2026-11-24T12:00:02Z' }]
              : [],
          },
        }))
      }
      if (url.includes(`/office/chat/sessions/${sessionId}/events`)) {
        eventStreams += 1
        return new Response(encodeSse([': idle\n\n']), {
          status: 200,
          headers: { 'Content-Type': 'text/event-stream' },
        })
      }
      return new Response('{}', { status: 404 })
    })

    const client = createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: fetchMock as typeof fetch })
    const wrapper = mount(ChatPanel, {
      props: {
        client,
        autoLoadSessions: false,
        baseReconnectDelayMs: 60000,
        maxReconnectAttempts: 1,
        initialSession: {
          session_id: sessionId,
          state: 'active',
          profile_revision: 'rev-1',
          last_seq: 0,
          provider: { configured: true, connection: 'office_model', driver: 'openai', model: 'gpt-4o-mini', hint: 'office_model' },
          runs: [{ run_id: 'r-eof', state: 'running', channel: 'chat', created_at: '2026-11-24T12:00:00Z', updated_at: '2026-11-24T12:00:01Z' }],
          tool_calls: [],
          messages: [],
        },
      },
    })

    await flushPromises()
    expect(eventStreams).toBe(1)
    expect(sessionFetches).toBeGreaterThanOrEqual(1)
    expect(wrapper.text()).toContain('Recovered via EOF refresh')
    wrapper.unmount()
  })

  it('renders non-error status banners for unconfigured provider, read_only, and journal write modes via capabilities and forwards navigate-ref', async () => {
    const requestedCaps: string[] = []
    let writeMode: 'read_only' | 'journal' = 'read_only'
    const proposal = {
      proposal_id: '019a0000-0000-7000-8000-000000000099',
      digest: 'b'.repeat(64),
      initiator: 'user/1',
      tenant_id: '61',
      project_scope: 'default',
      resource: { resource_id: 'doc-1', resource_type: 'text', title: 'Договор' },
      command: 'text.add_comment@1',
      base: { generation: 1, position: 1 },
      targets: ['p42'],
      summary: 'Comment on p42',
      diff: { kind: 'text_comment' as const, block_id: 'p42', section_path: [], body: 'Проверить' },
      approval: {
        mode: 'human',
        decision: 'pending',
        human_status: 'pending',
        reviewer: null,
        decided_at: null,
        expires_at: '2026-12-31T00:00:00Z',
        expired: false,
        can_approve: false,
        can_reject: false,
      },
      execution: {
        owner_status: 'not_started',
        command_id: null,
        owner_key: null,
        dispatch_state: null,
        receipt_id: null,
        marker: null,
        rejection_reason: null,
      },
      verification: { status: 'unverified', mode: null, outcome: null, marker: null, checks: null },
      run: null,
    }

    const baseClient = {
      ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example', fetchImpl: vi.fn() as unknown as typeof fetch }),
      async getProposal() {
        return proposal
      },
      async getCapabilities(resourceId: string) {
        requestedCaps.push(resourceId)
        return {
          version: 1,
          resource_id: resourceId,
          resource_type: 'text',
          write_mode: writeMode,
          read_only: writeMode === 'read_only',
          selectors: ['text_outline', 'text_block'],
          commands: writeMode === 'read_only' ? [] : ['text.add_comment@1'],
          command_permissions: writeMode === 'read_only' ? undefined : { 'text.add_comment@1': 'comment' },
          operations: writeMode === 'read_only' ? ['office.read'] : ['office.read', 'office.prepare'],
          limits: { read_max_rows: 20, read_max_bytes: 16384, range_max_cells: null },
        }
      },
    }

    const sessionId = 'chat-mode-1'
    const wrapper = mount(ChatPanel, {
      props: {
        client: baseClient,
        autoConnect: false,
        autoLoadSessions: false,
        resourceIds: ['doc-1'],
        initialSession: {
          session_id: sessionId,
          state: 'active',
          profile_revision: 'rev-1',
          last_seq: 0,
          provider: { configured: false, connection: '', driver: null, model: null, hint: null },
          runs: [{
            run_id: 'r-1',
            state: 'waiting_approval',
            channel: 'chat',
            created_at: '2026-11-24T12:00:00Z',
            updated_at: '2026-11-24T12:00:01Z',
          }],
          tool_calls: [{
            call_id: 'c-1',
            run_id: 'r-1',
            tool: 'office_prepare',
            tool_version: '1',
            step_id: 1,
            state: 'awaiting_approval',
            resource_id: 'doc-1',
            proposal_id: proposal.proposal_id,
            command_id: null,
            receipt_id: null,
          }],
          messages: [],
        },
      },
    })

    await flushPromises()
    expect(requestedCaps).toEqual(['doc-1'])
    expect(wrapper.find('[data-testid="chat-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="chat-degraded-provider"]').attributes('role')).toBe('status')
    expect(wrapper.get('[data-testid="chat-mode-readonly"]').attributes('role')).toBe('status')

    await wrapper.get('[data-testid="proposal-nav-target"]').trigger('click')
    expect(wrapper.emitted('navigate-ref')).toEqual([[{ resource_id: 'doc-1', block_id: 'p42' }]])

    writeMode = 'journal'
    await wrapper.setProps({
      resourceCapabilities: {
        version: 1,
        resource_id: 'doc-1',
        resource_type: 'text',
        write_mode: 'journal',
        read_only: false,
        selectors: ['text_outline', 'text_block'],
        commands: ['text.add_comment@1'],
        operations: ['office.read', 'office.prepare'],
        limits: { read_max_rows: 20, read_max_bytes: 16384, range_max_cells: null },
      },
    })
    expect(wrapper.find('[data-testid="chat-mode-readonly"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="chat-mode-journal"]').attributes('role')).toBe('status')
    wrapper.unmount()
  })
})


describe('chat receipt recovery', () => {
  const snapshot = (id: string, receipt: string | null = null): ChatSessionDetails => ({
    session_id: id, state: 'active', profile_revision: 'rev', last_seq: 4,
    provider: { configured: false, connection: '', driver: null, model: null, hint: null },
    runs: [{ run_id: id, state: 'awaiting_approval', channel: 'chat', created_at: '', updated_at: '' }],
    messages: [],
    tool_calls: [{
      call_id: 'same-local-id', run_id: id, step_id: 1, tool: 'office.commit', tool_version: '1',
      state: receipt ? 'committed' : 'awaiting_approval', resource_id: 'doc-1', proposal_id: id,
      receipt_id: receipt, command_id: receipt ? 'cmd' : null,
    }],
  })

  it('keeps the active composer draft when a submission from a previous visit finishes', async () => {
    let finish!: (value: { run_id: string; message_id: string }) => void
    const client = {
      ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example' }),
      getChatSession: async (id: string) => snapshot(id),
      getProposal: async (id: string) => makePendingProposal(id, id),
      postChatMessage: () => new Promise<{ run_id: string; message_id: string }>((resolve) => { finish = resolve }),
    }
    const wrapper = mount(ChatPanel, { props: { client, sessionId: 'A', autoConnect: false } })
    const input = wrapper.get<HTMLTextAreaElement>('[data-testid="chat-input"]')
    await input.setValue('A only')
    await wrapper.get('[data-testid="chat-composer"]').trigger('submit')
    await flushPromises()
    await wrapper.setProps({ sessionId: 'B' })
    expect(input.element.value).toBe('')
    await input.setValue('B only')
    await wrapper.setProps({ sessionId: 'A' })
    expect(input.element.value).toBe('')
    await input.setValue('new draft')
    finish({ run_id: 'old', message_id: 'old' })
    await flushPromises()
    expect(input.element.value).toBe('new draft')
    expect(wrapper.emitted('sent')).toBeUndefined()
    wrapper.unmount()
  })

  it('discards late cards, sends and snapshots after a switch and deduplicates replayed deltas', async () => {
    let finishCard!: (card: ProposalDetails) => void
    let finishSend!: (reply: { message_id: string; run_id: string }) => void
    let lateSnapshot!: (session: ChatSessionDetails) => void
    let stream!: ConnectChatEventsOptions
    const client = {
      ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example' }),
      connectChatEvents: (_id: string, options: ConnectChatEventsOptions) => {
        stream = options
        return { lastSeq: 4, closed: false, close: vi.fn() }
      },
      getChatSession: (id: string) => id === 'A'
        ? new Promise<ChatSessionDetails>((resolve) => { lateSnapshot = resolve })
        : Promise.resolve(snapshot(id)),
      postChatMessage: () => new Promise<{ message_id: string; run_id: string }>((resolve) => { finishSend = resolve }),
      getProposal: (id: string) => id === 'A'
        ? new Promise<ProposalDetails>((resolve) => { finishCard = resolve })
        : Promise.resolve(makePendingProposal(id, id)),
    }
    const chat = useOfficeChat(client, { initialSession: snapshot('A') })
    const pending = chat.sendMessage('A only')
    const stale = chat.refreshSession()
    await flushPromises()
    await chat.switchSession('B')
    finishSend({ run_id: 'A', message_id: 'old' })
    finishCard(makePendingProposal('A', 'A'))
    lateSnapshot(snapshot('A', 'receipt-A'))
    await Promise.all([pending, stale])
    for (const seq of [4, 5, 5]) {
      stream.onEvent({ type: 'assistant.delta', seq, data: { run_id: 'B', text: 'once' } })
    }
    expect(chat.sessionId.value).toBe('B')
    expect(chat.activeRunId.value).toBe('B')
    expect(chat.messages.value).toEqual([])
    expect(chat.liveFragments.value.map((fragment) => fragment.text)).toEqual(['once'])
    expect(Object.keys(chat.proposalsById.value)).toEqual(['B'])
    expect(chat.currentOwnerCommitted.value).toBe(false)
    expect(stream.snapshotCursor?.()).toBe(5)
    chat.disconnectStream()
  })

  it('follows independent delayed receipts after a reviewer approves both proposals elsewhere', async () => {
    vi.useFakeTimers()
    try {
      let reads = 0
      const session = () => {
        const first = snapshot('A', reads >= 1 ? 'r1' : null)
        first.tool_calls.push({ ...snapshot('B', reads >= 2 ? 'r2' : null).tool_calls[0]!, call_id: 'other' })
        return first
      }
      const chat = useOfficeChat({
        ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example' }),
        getChatSession: async () => { reads += 1; return session() },
        getProposal: async (id) => {
          const card = makePendingProposal(id, id)
          card.approval.decision = 'approved'
          card.execution.owner_status = 'pending_dispatch'
          return card
        },
      }, { initialSession: session() })
      await vi.advanceTimersByTimeAsync(20000)
      expect(reads).toBe(2)
      expect(chat.toolCalls.value.map((call) => call.hidden ? null : call.receipt_id)).toEqual(['r1', 'r2'])
    } finally {
      vi.useRealTimers()
    }
  })

  it('settles the same cursor from the owner while a cached card is pending and the provider is offline', async () => {
    const client = {
      ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example' }),
      getChatSession: async () => snapshot('A', 'receipt-A'),
      getProposal: async () => makePendingProposal('A', 'A'),
      postChatMessage: vi.fn(),
      decideProposal: vi.fn(),
    }
    const chat = useOfficeChat(client, { initialSession: snapshot('A') })
    await flushPromises()
    expect(chat.currentWaitingApproval.value).toBe(true)
    await chat.refreshSession()
    expect(chat.lastSeq.value).toBe(4)
    expect(chat.currentOwnerCommitted.value).toBe(true)
    expect(chat.currentVerified.value).toBe(false)
    expect(chat.currentVerificationFailed.value).toBe(false)
    expect(chat.currentWaitingApproval.value).toBe(false)
    expect(chat.activeProposals.value).toEqual([])
    expect(client.postChatMessage).not.toHaveBeenCalled()
    expect(client.decideProposal).not.toHaveBeenCalled()
  })

  it('normalizes sheet_table and sheet_range chat selections to canonical sheet_range wire format preserving sheet_id and table_id', () => {
    expect(normalizeChatSelection({
      kind: 'sheet_table',
      resource_id: 'sheet-1',
      sheet_id: 'expenses',
      table_id: 'costs',
      row_ids: ['r-telecom', 'r-travel'],
      columns: ['plan', 'actual', 'delta'],
    })).toEqual({
      kind: 'sheet_range',
      resource_id: 'sheet-1',
      sheet_id: 'expenses',
      table_id: 'costs',
      row_ids: ['r-telecom', 'r-travel'],
      columns: ['plan', 'actual', 'delta'],
    })

    expect(normalizeChatSelection({
      kind: 'sheet_table',
      resource_id: 'sheet-1',
      sheet_id: 'expenses',
      table_id: 'costs',
    })).toEqual({
      kind: 'sheet_range',
      resource_id: 'sheet-1',
      sheet_id: 'expenses',
      table_id: 'costs',
    })

    expect(normalizeChatSelection({
      kind: 'slides_slide',
      resource_id: 'deck-1',
      excerpt: 'Q4 Forecast',
    })).toEqual({
      kind: 'slides_slide',
      resource_id: 'deck-1',
      excerpt: 'Q4 Forecast',
    })
  })
})
