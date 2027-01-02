import { VaulterApiError } from '@vaulter/vue'
import { describe, expect, it, vi } from 'vitest'
import { createOfficeWorkspaceClient, OfficeWorkspaceApiError } from '../src'

describe('office workspace transport', () => {
  it('combines rotating headers, credentials, CSRF and strict decision replay without double encoding', async () => {
    const meta = document.createElement('meta')
    meta.name = 'csrf-token'
    meta.content = 'from-meta'
    document.head.append(meta)
    try {
      const fetchImpl = vi.fn<typeof fetch>().mockImplementation(async () => Response.json({ data: { ok: true } }))
      const headers = vi.fn<() => Promise<Record<string, string>>>()
        .mockResolvedValueOnce({ Authorization: 'first', 'Content-Type': 'text/plain' })
        .mockResolvedValueOnce({ Authorization: 'second', 'x-xsrf-token': 'explicit' })
      const client = createOfficeWorkspaceClient({
        baseUrl: 'https://example.test/base/', workspacePrefix: '/team/', credentials: 'include', headers, fetchImpl,
      })
      const input = { digest: 'abc', approved: true, commandId: 'cmd-123' }
      await expect(client.decideProposal('a/b', input)).resolves.toEqual({ ok: true })
      await client.decideProposal('a/b', input)
      expect(fetchImpl).toHaveBeenNthCalledWith(1, 'https://example.test/base/team/proposals/a%2Fb/decision', expect.objectContaining({
        method: 'POST',
        credentials: 'include',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          Authorization: 'first',
          'X-CSRF-TOKEN': 'from-meta',
          'X-Vaulter-Decision-Replay': 'strict-v1',
        },
        body: JSON.stringify({ digest: 'abc', approved: true, command_id: 'cmd-123' }),
      }))
      const second = new Headers(fetchImpl.mock.calls[1][1]?.headers)
      expect(second.get('Authorization')).toBe('second')
      expect(second.get('X-XSRF-TOKEN')).toBe('explicit')
      expect(second.has('X-CSRF-TOKEN')).toBe(false)
    } finally {
      meta.remove()
    }
  })

  it('uses the independent capabilities endpoint with the same request options', async () => {
    const fetchImpl = vi.fn<typeof fetch>().mockResolvedValue(Response.json({ data: { commands: [] } }))
    const client = createOfficeWorkspaceClient({
      baseUrl: '/host', capabilitiesEndpoint: 'https://api.example.test/caps/', credentials: 'omit',
      headers: () => ({ Authorization: 'token' }), fetchImpl,
    })
    await expect(client.getCapabilities!('a/b', { schemaFor: 'x y' })).resolves.toEqual({ commands: [] })
    expect(fetchImpl).toHaveBeenCalledWith('https://api.example.test/caps?resource_id=a%2Fb&schema_for=x+y',
      expect.objectContaining({ credentials: 'omit', headers: { Accept: 'application/json', Authorization: 'token' } }))
  })

  it('keeps the transport version guard across calls', async () => {
    const fetchImpl = vi.fn<typeof fetch>().mockResolvedValue(Response.json({ data: [] }, {
      headers: { 'X-Vaulter-Api-Version': '2' },
    }))
    const client = createOfficeWorkspaceClient({ fetchImpl })
    await expect(client.listProposals()).rejects.toMatchObject({
      code: 'api_version_mismatch', cause: expect.any(VaulterApiError), retryable: false,
    })
    await expect(client.getRun('run')).rejects.toMatchObject({ code: 'api_version_mismatch' })
    expect(fetchImpl).toHaveBeenCalledTimes(1)
  })

  it('retries safe reads on shared backoff problems, but never replays an office POST', async () => {
    const problem = () => Response.json({ code: 'busy', retryable: 'with_backoff' }, {
      status: 503, headers: { 'Content-Type': 'application/problem+json', 'Retry-After': '0' },
    })
    const fetchImpl = vi.fn<typeof fetch>()
      .mockResolvedValueOnce(problem())
      .mockResolvedValueOnce(Response.json({ data: [] }))
      .mockResolvedValueOnce(problem())
    const client = createOfficeWorkspaceClient({ fetchImpl })
    await expect(client.listProposals()).resolves.toEqual([])
    await expect(client.createChatSession()).rejects.toMatchObject({
      code: 'busy', status: 503, retryable: true, cause: expect.objectContaining({ retryable: 'with_backoff' }),
    })
    expect(fetchImpl).toHaveBeenCalledTimes(3)
  })

  it('preserves nested Office errors and their boolean retryability alongside the transport cause', async () => {
    const client = createOfficeWorkspaceClient({
      fetchImpl: async () => Response.json({ error: { code: 'stale', retryable: true, next_action: 'reload' } }, {
        status: 409, headers: { 'X-Request-Id': 'req-1' },
      }),
    })
    const result = client.getProposal('proposal')
    await expect(result).rejects.toBeInstanceOf(OfficeWorkspaceApiError)
    await expect(result).rejects.toMatchObject({
      name: 'OfficeWorkspaceApiError', message: 'Workspace request failed (stale).',
      code: 'stale', status: 409, retryable: true, nextAction: 'reload',
      cause: expect.objectContaining({ requestId: 'req-1' }),
    })
  })

  it('retains the retryable HTTP fallback for non-JSON gateway failures', async () => {
    const client = createOfficeWorkspaceClient({ fetchImpl: async () => new Response('Bad Gateway', { status: 502 }) })
    await expect(client.getRun('r')).rejects.toMatchObject({
      status: 502, code: 'http_502', retryable: true, nextAction: 'fail',
    })
  })

  it.each([[200, 'not JSON'], [201, '{}'], [204, null]] as const)('rejects malformed %i envelopes', async (status, body) => {
    const client = createOfficeWorkspaceClient({ fetchImpl: async () => new Response(body, { status }) })
    await expect(client.getChatSession('s')).rejects.toMatchObject({
      message: 'Malformed workspace JSON envelope.', status, code: 'temporarily_unavailable', retryable: false,
    })
  })

  it('forwards caller cancellation to requests and active subscriptions and prevents reconnects', async () => {
    const controller = new AbortController()
    const signals: AbortSignal[] = []
    const fetchImpl = vi.fn<typeof fetch>((_, init) => new Promise((_, reject) => {
      const signal = init!.signal!
      signals.push(signal)
      signal.addEventListener('abort', () => reject(signal.reason), { once: true })
    }))
    const client = createOfficeWorkspaceClient({ signal: controller.signal, fetchImpl })
    const onError = vi.fn()
    const sub = client.connectChatEvents('s', { onEvent: vi.fn(), onError })
    const pending = client.getProposal('id')
    await vi.waitFor(() => expect(signals).toHaveLength(2))
    controller.abort()
    await expect(pending).rejects.toBe(controller.signal.reason)
    await expect(client.listProposals()).rejects.toBe(controller.signal.reason)
    expect(signals.every(signal => signal.aborted)).toBe(true)
    expect(sub.closed).toBe(true)
    expect(onError).not.toHaveBeenCalled()
    expect(fetchImpl).toHaveBeenCalledTimes(2)
  })

  it('applies the transport deadline even with a caller signal', async () => {
    const controller = new AbortController()
    const client = createOfficeWorkspaceClient({
      timeoutMs: 5, signal: controller.signal,
      fetchImpl: (_, init) => new Promise((_, reject) => {
        const signal = init!.signal!
        signal.addEventListener('abort', () => reject(signal.reason), { once: true })
      }),
    })
    await expect(client.getRun('run')).rejects.toMatchObject({ name: 'TimeoutError' })
    expect(controller.signal.aborted).toBe(false)
  })

  it('uses the subscription retry budget and adapts stream failures without a JSON deadline', async () => {
    const fetchImpl = vi.fn<typeof fetch>().mockImplementation(async () => Response.json({
      error: { code: 'offline', retryable: true, next_action: 'retry' },
    }, { status: 503 }))
    const client = createOfficeWorkspaceClient({ fetchImpl, credentials: 'include', timeoutMs: 1 })
    const onError = vi.fn()
    const sub = client.connectChatEvents('s', { onEvent: vi.fn(), onError, maxReconnectAttempts: 0 })
    await vi.waitFor(() => expect(sub.closed).toBe(true))
    expect(fetchImpl).toHaveBeenCalledTimes(1)
    expect(fetchImpl.mock.calls[0][1]?.credentials).toBe('include')
    expect(fetchImpl.mock.calls[0][1]?.signal?.aborted).toBe(false)
    expect(onError).toHaveBeenCalledWith(expect.objectContaining({
      code: 'offline', retryable: true, nextAction: 'retry', cause: expect.any(VaulterApiError),
    }))
  })

  it('reports an unavailable fetch once and leaves the subscription closed', async () => {
    vi.stubGlobal('fetch', undefined)
    try {
      const client = createOfficeWorkspaceClient()
      const onError = vi.fn()
      const sub = client.connectChatEvents('s', { onEvent: vi.fn(), onError })
      await expect(client.listProposals()).rejects.toMatchObject({
        status: 0, code: 'temporarily_unavailable', retryable: true, nextAction: 'retry',
      })
      expect(sub.closed).toBe(true)
      expect(onError).toHaveBeenCalledTimes(1)
    } finally {
      vi.unstubAllGlobals()
    }
  })
})
