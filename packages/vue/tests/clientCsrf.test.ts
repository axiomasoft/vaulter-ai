import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createOfficeWorkspaceClient } from '../src/api/client'

describe('workspace CSRF headers', () => {
  const meta = document.createElement('meta')
  meta.name = 'csrf-token'
  meta.content = 'page-token'
  beforeEach(() => { document.head.append(meta) })
  afterEach(() => { meta.remove() })

  it('sends the token without a JSON content type on bodyless mutations', async () => {
    const fetchImpl = vi.fn(async (_url: unknown, _init?: RequestInit) => Response.json({ data: {} }))
    const client = createOfficeWorkspaceClient({ fetchImpl })
    await client.archiveChatSession!('s')
    await client.unarchiveChatSession!('s')
    await client.deleteChatSession!('s')
    await client.deleteChatRule!('s', 'rule')
    await client.rejectChatProposal!('s', 'proposal')
    await client.cancelChatRun!('s', 'run')
    await client.retryChatRun!('s', 'run')

    expect(fetchImpl).toHaveBeenCalledTimes(7)
    for (const [, init] of fetchImpl.mock.calls) {
      const headers = new Headers(init?.headers)
      expect(headers.get('X-CSRF-TOKEN')).toBe('page-token')
      expect(headers.has('Content-Type')).toBe(false)
    }
  })

  it('omits the token on GET and preserves JSON headers on PATCH', async () => {
    const fetchImpl = vi.fn(async (_url: unknown, _init?: RequestInit) => Response.json({ data: {} }))
    const client = createOfficeWorkspaceClient({ fetchImpl })
    await client.listChatRules!('s')
    await client.updateChatRule!('s', 'rule', { pinned: true })
    expect(fetchImpl.mock.calls[0][1]?.headers).not.toHaveProperty('X-CSRF-TOKEN')
    expect(fetchImpl.mock.calls[1][1]?.headers).toMatchObject({
      'X-CSRF-TOKEN': 'page-token',
      'Content-Type': 'application/json',
    })
  })

  it.each(['x-csrf-token', 'X-XSRF-Token'])('respects a caller-provided %s', async name => {
    const fetchImpl = vi.fn(async (_url: unknown, _init?: RequestInit) => Response.json({ data: {} }))
    const client = createOfficeWorkspaceClient({ fetchImpl, headers: () => ({ [name]: 'custom' }) })
    await client.deleteChatRule!('s', 'rule')
    expect(fetchImpl.mock.calls[0][1]?.headers).toEqual({ Accept: 'application/json', [name]: 'custom' })
  })
})
