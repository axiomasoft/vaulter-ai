import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import type { ProposalDetails, ProposalDiff } from '../src/api/types'
import ProposalCard from '../src/components/ProposalCard.vue'
import ProposalDiffView from '../src/components/ProposalDiffView.vue'

function baseProposal(diff: ProposalDiff | null): ProposalDetails {
  return {
    proposal_id: '019a0000-0000-7000-8000-000000000001',
    digest: 'a'.repeat(64),
    initiator: 'user/1',
    tenant_id: '1',
    project_scope: 'default',
    resource: { resource_id: 'res-1', resource_type: 'text', title: 'Document' },
    command: 'custom.cmd@1',
    base: { generation: 1, position: 1 },
    targets: ['p1'],
    summary: 'Summary line',
    diff,
    approval: {
      mode: 'human',
      decision: 'pending',
      human_status: 'pending',
      reviewer: null,
      decided_at: null,
      expires_at: '2027-12-31T00:00:00Z',
      expired: false,
      can_approve: true,
      can_reject: true,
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
}

describe('AIDOC-01 / AIVUE-02 proposal diff rendering and fail-closed approval', () => {
  const cases: Array<[string, ProposalDiff, string[]]> = [
    ['text_insert', { kind: 'text_insert', anchor_block_id: 'p1', position: 'after', block_type: 'paragraph', text: '<script>alert(1)</script>New clause', anchor_excerpt: 'Prev' }, ['New clause', 'Prev', '<script>alert(1)</script>']],
    ['text_delete', { kind: 'text_delete', block_id: 'p2', section_path: ['S1'], before_segments: [{ text: 'Removed text', marks: [] }] }, ['Removed text', 'S1']],
    ['mail_create_draft', { kind: 'mail_create_draft', to: ['a@example.test'], cc: ['b@example.test'], subject: 'Quarterly update', body: 'Mail body text' }, ['a@example.test', 'b@example.test', 'Quarterly update', 'Mail body text']],
    ['mail_draft_reply', { kind: 'mail_draft_reply', message_id: 'm-1', reply_all: true, resolved_to: ['a@example.test'], resolved_cc: ['outsider@external.test'], subject: 'Re: Hi', body: 'Reply body' }, ['m-1', 'a@example.test', 'outsider@external.test', 'Re: Hi', 'Reply body']],
    ['slides_replace_text', { kind: 'slides_replace_text', slide_id: 's1', shape_id: 'sh1', expected: 'Old slide', replacement: 'New slide' }, ['Old slide', 'New slide']],
    ['slides_update_notes', { kind: 'slides_update_notes', slide_id: 's2', previous_notes: 'Old note', notes: 'New note' }, ['Old note', 'New note']],
    ['slides_add_slide', { kind: 'slides_add_slide', title: 'Agenda', layout: 'title', notes: 'Welcome' }, ['Agenda', 'Welcome']],
    ['board_add_node', { kind: 'board_add_node', node_type: 'sticky', label: 'Action item', x: 10, y: 20 }, ['sticky', 'Action item']],
    ['board_update_node', { kind: 'board_update_node', node_id: 'n1', label: 'Updated item' }, ['n1', 'Updated item']],
    ['board_connect_nodes', { kind: 'board_connect_nodes', from_node_id: 'n1', to_node_id: 'n2', label: 'blocks' }, ['n1', 'n2', 'blocks']],
    ['cloud_create_folder', { kind: 'cloud_create_folder', parent_id: 'f1', parent_name: 'Contracts', name: 'Invoices' }, ['f1', 'Contracts', 'Invoices']],
    ['cloud_rename_node', { kind: 'cloud_rename_node', node_id: 'f2', node_kind: 'file', parent_name: 'Contracts', previous_name: 'Old', new_name: 'New' }, ['Contracts', 'Old', 'New']],
  ]

  it.each(cases)('renders content safely for %s without raw HTML injection', (_name, diff, expected) => {
    const wrapper = mount(ProposalDiffView, { props: { diff } })
    for (const needle of expected) {
      expect(wrapper.text()).toContain(needle)
    }
    expect(wrapper.find('script').exists()).toBe(false)
  })

  it('blocks approval of legacy Cloud diffs without a readable target name', async () => {
    const create = { kind: 'cloud_create_folder', parent_id: 'f1', name: 'Invoices' } as const
    const rename = { kind: 'cloud_rename_node', node_id: 'f2', new_name: 'New' } as const
    const wrapper = mount(ProposalCard, { props: { proposal: baseProposal(create) } })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeDefined()
    await wrapper.setProps({ proposal: baseProposal({ ...create, parent_name: 'Contracts' }) })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeUndefined()
    await wrapper.setProps({ proposal: baseProposal({ ...rename, previous_name: null }) })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeDefined()
    await wrapper.setProps({ proposal: baseProposal({ ...rename, previous_name: 'Old' }) })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeUndefined()
  })

  it('requires explicit recipients before enabling reply approval', async () => {
    const reply = { kind: 'mail_draft_reply', message_id: 'm-1', body: 'Reply body' } as const
    const wrapper = mount(ProposalCard, { props: { proposal: baseProposal(reply) } })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeDefined()

    await wrapper.setProps({ proposal: baseProposal({ ...reply, resolved_to: [], resolved_cc: [] }) })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeDefined()

    await wrapper.setProps({ proposal: baseProposal({ ...reply, resolved_to: ['a@example.test'], resolved_cc: [] }) })
    expect(wrapper.get('[data-action="approve"]').attributes('disabled')).toBeUndefined()
  })

  it('disables Approve by default for unknown command diffs, shows fields safely, and still allows Reject', async () => {
    const wrapper = mount(ProposalCard, {
      props: {
        proposal: baseProposal({
          kind: 'command',
          command: 'future.unknown@1',
          targets: ['t-1'],
          summary: 'Do something',
          payload: '<img src=x onerror=alert(1)>',
        }),
      },
    })

    expect(wrapper.find('[data-testid="diff-unknown-notice"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="diff-unknown-fields"]').text()).toContain('payload')
    expect(wrapper.get('[data-testid="diff-unknown-fields"]').text()).toContain('<img src=x onerror=alert(1)>')
    expect(wrapper.find('img').exists()).toBe(false)

    const approveBtn = wrapper.get('[data-action="approve"]')
    expect(approveBtn.attributes('disabled')).toBeDefined()
    await approveBtn.trigger('click')
    expect(wrapper.emitted('decide')).toBeUndefined()
    expect(wrapper.find('[data-testid="proposal-unsupported-diff-note"]').exists()).toBe(true)

    await wrapper.get('[data-action="reject"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[
      {
        proposalId: '019a0000-0000-7000-8000-000000000001',
        digest: 'a'.repeat(64),
        approved: false,
      },
    ]])
  })

  it('disables Approve when diff is null and allows Approve when allowUnknownDiff is explicitly true', async () => {
    const blocked = mount(ProposalCard, { props: { proposal: baseProposal(null) } })
    expect(blocked.get('[data-action="approve"]').attributes('disabled')).toBeDefined()

    const allowed = mount(ProposalCard, {
      props: {
        allowUnknownDiff: true,
        proposal: baseProposal({ kind: 'command', command: 'custom.cmd@1', targets: [], summary: 'ok' }),
      },
    })
    expect(allowed.get('[data-action="approve"]').attributes('disabled')).toBeUndefined()
    await allowed.get('[data-action="approve"]').trigger('click')
    expect(allowed.emitted('decide')?.[0]?.[0]).toMatchObject({ approved: true })
  })
})
