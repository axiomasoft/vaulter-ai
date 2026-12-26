import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import matrix from '../../../tests/Fixtures/resource-capabilities-v1.json'
import hostFixture from '../../../tests/Fixtures/host-capabilities.json'
import { availableCommands, catalogFingerprint, ChatPanel, createOfficeWorkspaceClient, OfficeWorkspaceApiError, type ConnectChatEventsOptions, type ResourceCapabilities } from '../src'

const supported = ['text.replace_exact@1', 'text.add_comment@1', 'sheet.fill_formula@2']

describe('resource discovery in chat', () => {
  it.each(matrix.cases)('shows $role capabilities for $mode', async ({ response }) => {
    const expected: ResourceCapabilities = { ...matrix.base, ...matrix.responses[response as keyof typeof matrix.responses] }
    const document = { ...expected, future_extension: { v: 2 } }
    const client = createOfficeWorkspaceClient({
      baseUrl: 'https://host.example',
      fetchImpl: async () => Response.json({ data: document }),
    })
    const caps = await client.getCapabilities!('memo-1')
    expect(caps).toEqual(document)
    expect(availableCommands(caps, supported)).toEqual(expected.commands)
    const wrapper = mount(ChatPanel, { props: { client, autoConnect: false, resourceIds: ['memo-1'] } })
    await flushPromises()
    expect(wrapper.find('[data-testid="chat-mode-journal"]').exists()).toBe(expected.write_mode === 'journal')
    expect(wrapper.find('[data-testid="chat-input"]').attributes('disabled')).toBeUndefined()
    if (expected.read_only) {
      const banner = wrapper.get('[data-testid="chat-mode-readonly"]')
      expect(banner.attributes('data-reason')).toBe(expected.unavailable_reason)
      expect(banner.text()).not.toContain('комментари')
    } else {
      expect(wrapper.get('[data-testid="chat-mode-approval"]').text()).toContain('подтвержден')
      expect(wrapper.text()).toContain('комментари')
    }
    wrapper.unmount()
  })

  it('keeps the chat draft and ignores stale permissions and unknown command versions', async () => {
    const edit = { ...matrix.base, ...matrix.responses.edit }
    const next = { ...edit, resource_id: 'memo-2', commands: ['text.replace_exact@9'], future_extension: true }
    let resolve!: (caps: ResourceCapabilities) => void
    const pending = new Promise<ResourceCapabilities>((done) => { resolve = done })
    const client = {
      ...createOfficeWorkspaceClient({ baseUrl: 'https://host.example' }),
      getCapabilities: async (id: string) => id === 'memo-1' ? pending : next,
    }
    const wrapper = mount(ChatPanel, {
      props: {
        client,
        autoConnect: false,
        resourceIds: ['memo-1'],
        initialSession: {
          session_id: 'chat-1',
          state: 'active',
          profile_revision: 'rev-1',
          last_seq: 1,
          provider: { configured: true, connection: 'office_model', driver: null, model: null, hint: null },
          runs: [],
          tool_calls: [],
          messages: [{ message_id: 'm1', role: 'user', run_id: null, content: 'Что изменилось в смете?' }],
        },
      },
    })
    await wrapper.get('textarea').setValue('Покажи абзац')
    await wrapper.setProps({ resourceIds: ['memo-2'] })
    await flushPromises()
    resolve(edit)
    await flushPromises()
    expect(availableCommands(next, supported)).toEqual([])
    expect(wrapper.get('[data-testid="chat-mode-readonly"]').attributes('data-reason')).toBe('no_supported_commands')
    expect(wrapper.find('[data-testid="chat-mode-approval"]').exists()).toBe(false)
    expect(wrapper.get('textarea').element.value).toBe('Покажи абзац')
    expect(wrapper.get('[data-testid="chat-messages"]').text()).toContain('Что изменилось в смете?')
    expect(wrapper.emitted('error')).toBeUndefined()
    for (const update of [{ write_mode: 'read_only' }, { read_only: true }, { write_mode: 'future' }, { version: 2 }, { operations: ['office.read'] }]) {
      expect(availableCommands({ ...edit, ...update }, supported)).toEqual([])
    }
    wrapper.unmount()
  })
})

function chatClient(subject: string) {
  const close = vi.fn()
  const session = {
    session_id: subject,
    state: 'active',
    profile_revision: 'rev-1',
    last_seq: 0,
    provider: { configured: true, connection: 'test', driver: null, model: null, hint: null },
    runs: [],
    tool_calls: [],
    messages: [{ message_id: 'm1', role: 'user', run_id: null, content: 'History of ' + subject }],
  }
  const client = {
    getCapabilities: vi.fn(async () => ({ ...matrix.base, ...matrix.responses.comment })),
    createChatSession: vi.fn(async () => session),
    getChatSession: vi.fn(async () => session),
    connectChatEvents: vi.fn((_id: string, _hooks: ConnectChatEventsOptions) => ({ close, closed: false, lastSeq: 0 })),
    postChatMessage: vi.fn(async () => ({ message_id: 'm2', run_id: 'r2' })),
  }
  return { client, close, session }
}

it('switches chat operations, stream and discovery as a unit when the client changes', async () => {
  const first = chatClient('first')
  const second = chatClient('second')
  const wrapper = mount(ChatPanel, { props: { client: first.client, initialSession: first.session, resourceIds: ['memo-1'] } })
  await flushPromises()
  expect(wrapper.text()).toContain('History of first')
  await wrapper.get('textarea').setValue('private draft')
  await wrapper.setProps({ client: second.client })
  await flushPromises()
  expect(first.close).toHaveBeenCalledOnce()
  expect(wrapper.text()).not.toContain('History of first')
  expect(wrapper.get('textarea').element.value).toBe('')
  expect(second.client.getCapabilities).toHaveBeenCalledWith('memo-1')
  expect(second.client.connectChatEvents).toHaveBeenCalledWith('second', expect.anything())
  await wrapper.get('textarea').setValue('new request')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(first.client.postChatMessage).not.toHaveBeenCalled()
  expect(second.client.postChatMessage).toHaveBeenCalledWith('second', expect.objectContaining({ content: 'new request' }))
  expect(wrapper.emitted('sent')).toEqual([[{ runId: 'r2', sessionId: 'second' }]])
  wrapper.unmount()
  expect(second.close).toHaveBeenCalledOnce()
})

it.each(['hidden', 404, 410] as const)('withdraws stale comment availability on %s for the same resource', async (event) => {
  const { client } = chatClient('first')
  const wrapper = mount(ChatPanel, { props: { client, resourceIds: ['memo-1'] } })
  await flushPromises()
  expect(wrapper.text()).toContain('Можно предложить комментарий')
  const hooks = client.connectChatEvents.mock.calls[0][1]
  if (event === 'hidden') {
    hooks.onEvent({ type: event, data: {}, seq: 1 })
  } else {
    hooks.onError?.(new OfficeWorkspaceApiError('Gone', event, 'resource_unavailable', false, 'stop'))
  }
  await flushPromises()
  expect(wrapper.text()).not.toContain('Можно предложить комментарий')
  expect(wrapper.find('[data-testid="chat-mode-approval"]').exists()).toBe(false)
  wrapper.unmount()
})

it('cannot reconnect a retired client when creating its session finishes late', async () => {
  const first = chatClient('first')
  const second = chatClient('second')
  let resolve!: (session: typeof first.session) => void
  first.client.createChatSession.mockReturnValue(new Promise((done) => { resolve = done }))
  const wrapper = mount(ChatPanel, {
    props: { client: first.client, resourceIds: ['memo-1'] },
    slots: { header: '<strong>Custom header</strong>' },
  })
  await wrapper.setProps({ client: second.client })
  resolve(first.session)
  await flushPromises()
  expect(first.client.connectChatEvents).not.toHaveBeenCalled()
  expect(second.client.connectChatEvents).toHaveBeenCalledOnce()
  expect(wrapper.text()).toContain('Custom header')
  expect(wrapper.text()).toContain('History of second')
  wrapper.unmount()
})

it('ignores a permission response delivered after the session is hidden', async () => {
  const { client } = chatClient('first')
  const comment = { ...matrix.base, ...matrix.responses.comment }
  let resolve!: (caps: typeof comment) => void
  client.getCapabilities.mockReturnValue(new Promise((done) => { resolve = done }))
  const wrapper = mount(ChatPanel, { props: { client, resourceIds: ['memo-1'] } })
  await flushPromises()
  client.connectChatEvents.mock.calls[0][1].onEvent({ type: 'hidden', seq: 1, data: {} })
  resolve(comment)
  await flushPromises()
  expect(wrapper.text()).not.toContain('Можно предложить комментарий')
  wrapper.unmount()
})

it('keeps D1 and D2 capabilities isolated in both orders and fingerprints policy revisions', () => {
  const supportedCommands = ['text.replace_exact@1', 'text.add_comment@1']
  for (const order of hostFixture.orders) {
    const byId = Object.fromEntries(
      order.map((id) => {
        const res = hostFixture.resources[id as keyof typeof hostFixture.resources]
        const caps: ResourceCapabilities = {
          version: 1,
          resource_id: id,
          resource_type: res.resource_type,
          selectors: ['text_outline', 'text_block'],
          limits: { read_max_rows: 20, read_max_bytes: 16384, range_max_cells: null },
          ...res.expected,
        }
        return [id, caps]
      }),
    )
    expect(availableCommands(byId.D1, supportedCommands)).toEqual(hostFixture.resources.D1.expected.commands)
    expect(availableCommands(byId.D2, supportedCommands)).toEqual([])
    expect(catalogFingerprint(byId.D1, 'rev-1')).not.toBe(catalogFingerprint(byId.D1, 'rev-2'))
  }
})

it('accepts versioned Office adapter commands without hardcoded knownCommands while rejecting unknown major versions', () => {
  const base: ResourceCapabilities = {
    version: 1,
    resource_id: 'deck-1',
    resource_type: 'slides',
    write_mode: 'snapshot',
    read_only: false,
    approval: 'human',
    selectors: ['slides_outline', 'slide_detail'],
    commands: ['slides.replace_text@1', 'board.add_node@1', 'mail.create_draft@1', 'cloud.create_folder@1', 'slides.future@9'],
    operations: ['office.read', 'office.describe', 'office.prepare', 'office.commit', 'office.status', 'office.verify'],
    limits: { read_max_rows: 20, read_max_bytes: 16384, range_max_cells: null },
  }

  expect(availableCommands(base)).toEqual([
    'slides.replace_text@1',
    'board.add_node@1',
    'mail.create_draft@1',
    'cloud.create_folder@1',
  ])
})
