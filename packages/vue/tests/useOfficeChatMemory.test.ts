import { effectScope } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { useOfficeChat } from '../src/composables/useOfficeChat'
import { createOfficeWorkspaceClient, OfficeWorkspaceApiError, type OfficeChatClient } from '../src/api/client'
import type { ChatSessionDetails } from '../src/api/types'

function makeSession(overrides: Partial<ChatSessionDetails> = {}): ChatSessionDetails {
  return {
    session_id: '00000000-0000-7000-8000-000000000001',
    state: 'active',
    profile_revision: 'r1',
    last_seq: 0,
    provider: { configured: true, connection: 'local', driver: 'local', model: 'vaulter-local-v1', hint: null },
    runs: [],
    tool_calls: [],
    messages: [],
    resource_id: '00000000-0000-7000-8000-000000000099',
    title: 'Новый диалог',
    rules: [],
    summary: null,
    next_before: null,
    ...overrides,
  }
}

describe('useOfficeChat document memory and thread lifecycle', () => {
  it('keeps the rule on a failed deletion and removes it after a 204 retry', async () => {
    const rule = { rule_id: 'rule-1', body: 'Keep totals', pinned: true }
    const fetchImpl = vi.fn()
      .mockResolvedValueOnce(Response.json({ error: { code: 'csrf_mismatch' } }, { status: 419 }))
      .mockResolvedValueOnce(new Response(null, { status: 204 }))
    const chat = useOfficeChat(createOfficeWorkspaceClient({ fetchImpl }), {
      initialSession: makeSession({ rules: [rule] }),
    })

    await expect(chat.deleteRule(rule.rule_id)).rejects.toMatchObject({ status: 419, code: 'csrf_mismatch' })
    expect(chat.rules.value).toEqual([rule])
    await chat.deleteRule(rule.rule_id)
    expect(chat.rules.value).toEqual([])
  })

  it('supports lazy creation, rename, archive/unarchive, delete, rules CRUD, proposal link, and older pagination', async () => {
    const base = makeSession()
    const client: OfficeChatClient = {
      createChatSession: vi.fn(async () => base),
      getChatSession: vi.fn(async (_id, opts) => opts?.before
        ? makeSession({ messages: [{ message_id: 'm0', role: 'user', run_id: null, content: 'Old message' }], next_before: null })
        : makeSession({ messages: [{ message_id: 'm1', role: 'assistant', run_id: null, content: 'Fresh', proposal: { status: 'pending' } }], next_before: 'm1' })),
      postChatMessage: vi.fn(async () => ({ message_id: 'm2', run_id: 'r1' })),
      connectChatEvents: vi.fn(() => ({ close: vi.fn(), closed: false, lastSeq: 0 })),
      listChatSessions: vi.fn(async () => ({ sessions: [{ session_id: base.session_id, state: 'active', last_seq: 0, title: 'Новый диалог' }], next_cursor: null })),
      updateChatSession: vi.fn(async (_id, input) => makeSession({ title: input.title ?? base.title, selected_provider: input.provider ?? null, selected_model: input.model ?? null, consented_recipient: input.consentedRecipient ?? null })),
      archiveChatSession: vi.fn(async () => ({ session_id: base.session_id, state: 'archived' })),
      unarchiveChatSession: vi.fn(async () => ({ session_id: base.session_id, state: 'active' })),
      deleteChatSession: vi.fn(async () => ({ session_id: base.session_id, state: 'deleted' })),
      addChatRule: vi.fn(async (_id, body, pinned) => ({ rule_id: 'rule-1', body, pinned: pinned ?? true })),
      updateChatRule: vi.fn(async (_id, ruleId, patch) => ({ rule_id: ruleId, body: patch.body ?? 'Updated', pinned: patch.pinned ?? true })),
      deleteChatRule: vi.fn(async () => undefined),
      confirmChatProposal: vi.fn(async (_sid, mid, input) => ({ message_id: mid, applied_revision_id: input.applied_revision_id, applied_block_id: input.applied_block_id ?? null, status: 'applied' })),
      rejectChatProposal: vi.fn(async (_sid, mid) => ({ message_id: mid, status: 'rejected' })),
      listChatProviders: vi.fn(async () => ({ providers: [{ id: 'local', label: 'Local', model: 'vaulter-local-v1', external: false, available: true },
        { id: 'ext', label: 'A', model: 'ext-model', external: true, recipient: 'vendor-a', available: true },
        { id: 'ext', label: 'B', model: 'ext-model-2', external: true, recipient: 'vendor-b', available: true }] })),
    }

    const chat = useOfficeChat(client, { resourceIds: ['00000000-0000-7000-8000-000000000099'], workspaceId: 'ws-1' })

    // Lazy: no session created until ensureSession/addRule/sendMessage
    expect(client.createChatSession).not.toHaveBeenCalled()
    expect(chat.sessionId.value).toBeNull()

    await chat.loadProviders()
    expect(chat.providers.value).toHaveLength(3)
    await expect(chat.selectProvider('unknown', 'test', 'bad', true)).rejects.toThrow()
    await expect(chat.selectProvider('ext', 'ext-model', 'bad', true)).rejects.toThrow()

    await chat.addRule('Сохраняй суммы', true)
    expect(client.createChatSession).toHaveBeenCalledOnce()
    expect(chat.rules.value).toHaveLength(1)

    await chat.updateRule('rule-1', { body: 'Сохраняй суммы без округления', pinned: true })
    expect(chat.rules.value[0]?.body).toBe('Сохраняй суммы без округления')

    await chat.refreshSession(base.session_id)
    expect(chat.hasOlder.value).toBe(true)
    await chat.loadOlderMessages()
    expect(chat.messages.value.map((m) => m.message_id)).toEqual(['m0', 'm1'])
    expect(chat.hasOlder.value).toBe(false)

    await chat.confirmProposalLink('m1', { applied_revision_id: 'rev-2', applied_block_id: 'blk_1' })
    const m1 = chat.messages.value.find((m) => m.message_id === 'm1')
    expect(m1 && !m1.hidden ? m1.applied_revision_id : null).toBe('rev-2')

    await chat.renameSession(base.session_id, 'Договор поставки')
    expect(chat.session.value?.title).toBe('Договор поставки')

    await chat.archiveSession(base.session_id)
    expect(chat.session.value?.state).toBe('archived')
    await chat.unarchiveSession(base.session_id)
    expect(chat.session.value?.state).toBe('active')

    // Changing external recipient resets consent when not explicitly confirmed
    await chat.selectProvider('ext', 'ext-model', 'vendor-a', true)
    expect(chat.consentedRecipient.value).toBe('vendor-a')
    await chat.selectProvider('ext', 'ext-model-2', 'vendor-b', false)
    expect(chat.consentedRecipient.value).toBeNull()

    await chat.deleteRule('rule-1')
    expect(chat.rules.value).toHaveLength(0)

    await chat.deleteSession(base.session_id)
    expect(chat.sessionId.value).toBeNull()

    chat.resetAll()
    expect(chat.sessions.value).toHaveLength(0)
  })
})

it('coalesces lazy opens and fences a late list and rule after a workspace reset', async () => {
  const session = makeSession()
  const create = vi.fn(async () => session)
  let release!: () => void
  const deferred = new Promise<void>(resolve => { release = resolve })
  const chat = useOfficeChat({
    createChatSession: create,
    getChatSession: async () => session,
    listChatSessions: async () => {
      await deferred
      return { sessions: [session], next_cursor: null }
    },
    addChatRule: async () => {
      await deferred
      return { rule_id: 'a', body: 'private', pinned: true }
    },
    postChatMessage: async () => ({ message_id: 'x', run_id: 'y' }),
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  })
  await Promise.all([chat.ensureSession(), chat.ensureSession()])
  expect(create).toHaveBeenCalledOnce()
  const list = chat.loadSessions()
  const rule = chat.addRule('private')
  await Promise.resolve()
  chat.draftsByThread.value = { draft: 'private' }
  chat.setWorkspaceScope('other')
  release()
  await Promise.all([list, rule])
  expect(chat.sessions.value).toEqual([])
  expect(chat.rules.value).toEqual([])
  expect(chat.draftsByThread.value).toEqual({})
  await chat.selectProvider('external', 'test', 'recipient')
  expect(chat.requiresReconsent.value).toBe(true)
})

it('clears consentedRecipient when sendMessage fails with consent_required', async () => {
  const session = makeSession({ selected_provider: 'ext', selected_model: 'ext-model', consented_recipient: 'vendor-a' })
  const chat = useOfficeChat({
    createChatSession: async () => session,
    getChatSession: async () => session,
    postChatMessage: async () => {
      throw new OfficeWorkspaceApiError('Consent required.', 409, 'consent_required', false, 'stop')
    },
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  })
  await chat.refreshSession(session.session_id)
  expect(chat.consentedRecipient.value).toBe('vendor-a')
  await expect(chat.sendMessage('hello')).rejects.toMatchObject({ code: 'consent_required' })
  expect(chat.consentedRecipient.value).toBeNull()
})

it('drops late document turns and closes the channel on disposal', async () => {
  const close = vi.fn()
  const send = vi.fn()
  vi.stubGlobal('BroadcastChannel', class { close = close; postMessage = send })
  const scope = effectScope()
  try {
    let finish!: () => void
    const base = makeSession()
    const chat = scope.run(() => useOfficeChat({
      createChatSession: async () => base,
      getChatSession: async session_id => makeSession({ session_id }),
      postDocumentTurn: async (session_id, input) => {
        await new Promise<void>(resolve => { finish = resolve })
        return { session_id, user_message_id: input.messageId,
          assistant: { role: 'assistant', message_id: 'a', content: 'old', run_id: null } }
      },
    }, { workspaceId: 'ws', resourceIds: ['doc'] }))!
    await chat.switchSession(base.session_id, false)
    const pending = chat.postDocumentTurn({ content: 'x', messageId: 'm', document_text: '', outline: [] })
    await vi.waitFor(() => expect(finish).toBeTypeOf('function'))
    await chat.switchSession('another', false)
    finish()
    expect(await pending).toBeNull()
    expect(chat.messages.value).toEqual([])
    expect(send).not.toHaveBeenCalled()
  } finally {
    scope.stop()
    vi.unstubAllGlobals()
  }
  expect(close).toHaveBeenCalledOnce()
})

it('refreshes a peer once after a confirmed edit without echo or cross-scope updates', async () => {
  const channels: Array<{ name: string; onmessage?: (event: { data: unknown }) => void }> = []
  const sent = vi.fn()
  vi.stubGlobal('BroadcastChannel', class {
    constructor(public name: string) { channels.push(this) }
    close() { channels.splice(channels.indexOf(this), 1) }
    postMessage(data: unknown) {
      sent(data)
      for (const other of channels) if (other !== this && other.name === this.name) other.onmessage?.({ data })
    }
  })
  const scope = effectScope()
  try {
    const base = makeSession()
    const getChatSession = vi.fn(async () => base)
    const open = (workspaceId: string) => scope.run(() => useOfficeChat({
      getChatSession,
      createChatSession: async () => base,
      postDocumentTurn: vi.fn(),
    }, { workspaceId, initialSession: base, resourceIds: ['doc'] }))!
    const writer = open('first')
    open('first')
    open('second')
    await writer.refreshAfterMutation(base.session_id)
    expect(getChatSession).toHaveBeenCalledTimes(2)
    expect(sent).toHaveBeenCalledOnce()
  } finally {
    scope.stop()
    vi.unstubAllGlobals()
  }
  expect(channels).toHaveLength(0)
})

it('resets document-bound sessions on setResourceIds while preserving unbound sessions', async () => {
  const boundSession = makeSession({
    resource_id: 'doc-1',
    messages: [{ message_id: 'm1', role: 'user', run_id: null, content: 'Bound msg' }],
    rules: [{ rule_id: 'r1', body: 'Keep rule', pinned: true }],
    summary: { summary: 'Earlier summary', covered_message_count: 1 },
  })
  const bound = useOfficeChat({
    createChatSession: async () => boundSession,
    getChatSession: async () => boundSession,
    postChatMessage: async () => ({ message_id: 'm2', run_id: 'r2' }),
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  }, { initialSession: boundSession, resourceIds: ['doc-1'] })
  bound.draftsByThread.value = { [boundSession.session_id]: 'secret draft' }
  bound.setResourceIds(['doc-2'])
  expect(bound.sessionId.value).toBeNull()
  expect(bound.messages.value).toEqual([])
  expect(bound.rules.value).toEqual([])
  expect(bound.summary.value).toBeNull()
  expect(bound.draftsByThread.value).toEqual({})

  const unboundSession = makeSession({
    resource_id: undefined,
    messages: [{ message_id: 'u1', role: 'user', run_id: null, content: 'Unbound msg' }],
    rules: [],
    summary: null,
  })
  const unbound = useOfficeChat({
    createChatSession: async () => unboundSession,
    getChatSession: async () => unboundSession,
    postChatMessage: async () => ({ message_id: 'u2', run_id: 'r2' }),
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  }, { initialSession: unboundSession, resourceIds: ['doc-1'] })
  unbound.setResourceIds(['doc-2'])
  expect(unbound.sessionId.value).toBe(unboundSession.session_id)
  expect(unbound.messages.value.map((m) => m.message_id)).toEqual(['u1'])
})

it('binds resourceId on createChatSession only when workspaceId is set', async () => {
  const session = makeSession({ resource_id: undefined })
  const scopedCreate = vi.fn(async () => makeSession({ resource_id: 'doc-1' }))
  const scoped = useOfficeChat({
    createChatSession: scopedCreate,
    getChatSession: async () => session,
    postChatMessage: async () => ({ message_id: 'm1', run_id: 'r1' }),
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  }, { resourceIds: ['doc-1'], workspaceId: 'ws-1' })
  await scoped.ensureSession()
  expect(scopedCreate).toHaveBeenCalledWith(expect.objectContaining({ resourceId: 'doc-1' }))

  const panelCreate = vi.fn(async (_input?: Record<string, unknown>) => session)
  const panel = useOfficeChat({
    createChatSession: panelCreate,
    getChatSession: async () => session,
    postChatMessage: async () => ({ message_id: 'm1', run_id: 'r1' }),
    connectChatEvents: () => ({ close: vi.fn(), closed: false, lastSeq: 0 }),
  }, { resourceIds: ['doc-1'] })
  await panel.ensureSession()
  const panelArg = panelCreate.mock.calls[0]?.[0]
  expect(panelArg).toBeDefined()
  expect('resourceId' in (panelArg ?? {})).toBe(false)
})
