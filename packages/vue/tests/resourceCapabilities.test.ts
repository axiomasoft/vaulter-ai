import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import matrix from '../../../tests/Fixtures/resource-capabilities-v1.json'
import { availableCommands, ChatPanel, createOfficeWorkspaceClient, type ResourceCapabilities } from '../src'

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
