import { afterEach, describe, expect, it, vi } from 'vitest'
import { createOfficeWorkspaceClient } from '../src/api/client'

describe('chat reconnect budget', () => {
  afterEach(() => { vi.useRealTimers() })

  async function reconnect(second: () => Response, onOpen?: () => Promise<void>) {
    vi.useFakeTimers()
    const fetchImpl = vi.fn(async () => new Response(''))
      .mockImplementationOnce(async () => new Response(''))
      .mockImplementationOnce(async () => second())
    const onEvent = vi.fn()
    const subscription = createOfficeWorkspaceClient({ fetchImpl }).connectChatEvents('s', {
      maxReconnectAttempts: 1,
      baseReconnectDelayMs: 5,
      onEvent,
      onOpen,
    })
    await vi.advanceTimersByTimeAsync(10_100)
    expect(subscription.closed).toBe(true)
    return { fetchImpl, onEvent }
  }

  it.each(['', ': heartbeat\n\n'])('stops after one retry for an unproductive stream %j', async body => {
    const { fetchImpl, onEvent } = await reconnect(() => new Response(body))
    expect(fetchImpl).toHaveBeenCalledTimes(2)
    expect(onEvent).not.toHaveBeenCalled()
  })

  it.each(['\n\n', ''])('renews the budget after an event ending in %j', async ending => {
    const { fetchImpl, onEvent } = await reconnect(() => new Response(`id: 1\ndata: {}${ending}`))
    expect(onEvent).toHaveBeenCalledOnce()
    expect(fetchImpl).toHaveBeenCalledTimes(3)
  })

  it('counts time spent in onOpen toward stream lifetime', async () => {
    const onOpen = vi.fn(async () => {})
      .mockImplementationOnce(async () => {})
      .mockImplementationOnce(() => new Promise<void>(resolve => setTimeout(resolve, 10_000)))
    const { fetchImpl } = await reconnect(() => new Response(''), onOpen)
    expect(fetchImpl).toHaveBeenCalledTimes(3)
  })

  it.each([
    [9999, false, 2],
    [10_000, false, 3],
    [9999, true, 2],
    [10_000, true, 3],
  ] as const)('checks stream lifetime (%i ms, read error %s)', async (duration, failed, calls) => {
    const { fetchImpl } = await reconnect(() => new Response(new ReadableStream({
      start(controller) {
        setTimeout(() => {
          if (failed) controller.error(new Error('disconnected'))
          else controller.close()
        }, duration)
      },
    })))
    expect(fetchImpl).toHaveBeenCalledTimes(calls)
  })
})

describe('JSON cancellation', () => {
  const pendingFetch: typeof fetch = async (_, init) => new Promise<Response>((_, reject) => {
    const signal = init!.signal!
    signal.throwIfAborted()
    signal.addEventListener('abort', () => reject(signal.reason), { once: true })
  })

  it.each(['AbortError', 'TimeoutError'])('rejects with %s while waiting for headers', async name => {
    const controller = new AbortController()
    const headers = vi.fn(() => new Promise<Record<string, string>>(() => {}))
    const fetchImpl = vi.fn<typeof fetch>()
    const client = createOfficeWorkspaceClient({ headers, fetchImpl, signal: controller.signal, timeoutMs: 20 })
    const pending = client.getRun('r')
    expect(headers).toHaveBeenCalledOnce()
    if (name === 'AbortError') controller.abort()
    await expect(pending).rejects.toMatchObject({ name })
    expect(fetchImpl).not.toHaveBeenCalled()
  })

  it.each([undefined, 1000])('honors caller cancellation with timeoutMs %s', async timeoutMs => {
    const controller = new AbortController()
    const client = createOfficeWorkspaceClient({ fetchImpl: pendingFetch, signal: controller.signal, timeoutMs })
    const pending = client.getRun('r')
    controller.abort()
    await expect(pending).rejects.toMatchObject({ name: 'AbortError' })
  })

  it('times out a capabilities request without aborting the caller signal', async () => {
    const { signal } = new AbortController()
    const client = createOfficeWorkspaceClient({ fetchImpl: pendingFetch, signal, timeoutMs: 5 })
    await expect(client.getCapabilities!('r')).rejects.toMatchObject({ name: 'TimeoutError' })
    expect(signal.aborted).toBe(false)
  })
})
