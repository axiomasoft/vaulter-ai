import { createTransport, VaulterApiError, type RequestInitLike } from '@vaulter/vue'
import type {
  ArchiveChatSessionResult,
  CancelChatRunResult,
  ChatEditorSelection,
  ChatProviderOption,
  ChatRule,
  ChatSessionDetails,
  ChatSessionListResult,
  ChatSseEvent,
  CreateChatSessionInput,
  DecideProposalInput,
  PostChatMessageInput,
  PostChatMessageResult,
  ProposalDecisionResult,
  ProposalDetails,
  ResourceCapabilities,
  ResumeRunOptions,
  RetryChatRunResult,
  RunDetails,
  UpdateChatSessionInput,
} from './types'

export interface WorkspaceWireErrorPayload {
  error?: {
    code?: string
    retryable?: boolean
    next_action?: string
  }
}

/** Compatibility adapter for v1. Office callers expect a boolean retryable flag. */
export class OfficeWorkspaceApiError extends Error {
  declare readonly cause?: VaulterApiError
  readonly code: string
  readonly status: number
  readonly retryable: boolean
  readonly nextAction: string

  constructor(message: string, status: number, code: string, retryable = false, nextAction = 'fail', cause?: VaulterApiError) {
    super(message, { cause })
    this.name = 'OfficeWorkspaceApiError'
    this.status = status
    this.code = code
    this.retryable = retryable
    this.nextAction = nextAction
  }
}

export interface OfficeWorkspaceClientOptions {
  baseUrl?: string
  workspacePrefix?: string
  apiPrefix?: string
  capabilitiesEndpoint?: string
  headers?: () => Record<string, string> | Promise<Record<string, string>>
  credentials?: RequestCredentials
  fetchImpl?: typeof fetch
  /** Cancel requests and close active chat subscriptions. */
  signal?: AbortSignal
  /** Deadline for JSON requests, including header preparation, retries and response bodies. */
  timeoutMs?: number
}

export interface ListProposalsOptions {
  resourceId?: string
  decision?: string
}

export interface ConnectChatEventsOptions {
  snapshotCursor?: () => number
  cursor?: number
  maxReconnectAttempts?: number
  baseReconnectDelayMs?: number
  maxReconnectDelayMs?: number
  onEvent: (event: ChatSseEvent) => void
  onReset?: () => void | Promise<void>
  onClose?: () => void | Promise<void>
  onError?: (error: OfficeWorkspaceApiError) => void
  onOpen?: () => void | Promise<void>
}

export interface ChatEventSubscription {
  close(): void
  readonly closed: boolean
  readonly lastSeq: number
}

export interface OfficeWorkspaceClient {
  listProposals(options?: ListProposalsOptions): Promise<ProposalDetails[]>
  getProposal(proposalId: string): Promise<ProposalDetails>
  decideProposal(proposalId: string, input: DecideProposalInput): Promise<ProposalDecisionResult>
  getRun(runId: string): Promise<RunDetails>
  resumeRun(runId: string, options?: ResumeRunOptions): Promise<RunDetails>
  getCapabilities?(resourceId: string, options?: { schemaFor?: string }): Promise<ResourceCapabilities>
}

export interface OfficeChatClient {
  createChatSession(input?: CreateChatSessionInput): Promise<ChatSessionDetails>
  getChatSession(sessionId: string, options?: { before?: string | null }): Promise<ChatSessionDetails>
  postChatMessage(sessionId: string, input: PostChatMessageInput): Promise<PostChatMessageResult>
  connectChatEvents(sessionId: string, options: ConnectChatEventsOptions): ChatEventSubscription
  listChatSessions?(options?: { cursor?: string | null; limit?: number; resourceId?: string | null; state?: 'active' | 'archived' | null }): Promise<ChatSessionListResult>
  updateChatSession?(sessionId: string, input: UpdateChatSessionInput): Promise<ChatSessionDetails>
  archiveChatSession?(sessionId: string): Promise<ArchiveChatSessionResult>
  unarchiveChatSession?(sessionId: string): Promise<{ session_id: string; state: string }>
  deleteChatSession?(sessionId: string): Promise<{ session_id: string; state: string; provider_cleanup_state?: string | null }>
  listChatRules?(sessionId: string): Promise<{ rules: ChatRule[] }>
  addChatRule?(sessionId: string, body: string, pinned?: boolean): Promise<ChatRule>
  updateChatRule?(sessionId: string, ruleId: string, input: { body?: string; pinned?: boolean }): Promise<ChatRule>
  deleteChatRule?(sessionId: string, ruleId: string): Promise<void>
  confirmChatProposal?(sessionId: string, proposalId: string, input: { applied_revision_id: string; applied_block_id?: string | null; command_id?: string | null }): Promise<{ message_id: string; applied_revision_id: string; applied_block_id?: string | null; status: string }>
  rejectChatProposal?(sessionId: string, proposalId: string): Promise<{ message_id: string; status: string }>
  listChatProviders?(): Promise<{ providers: ChatProviderOption[] }>
  cancelChatRun?(sessionId: string, runId: string): Promise<CancelChatRunResult>
  retryChatRun?(sessionId: string, runId: string): Promise<RetryChatRunResult>
}

export type OfficeWorkspaceChatClient = OfficeWorkspaceClient & OfficeChatClient

const MAX_SELECTION_EXCERPT_BYTES = 2048
const MAX_SELECTION_ID_BYTES = 255
const MAX_SELECTION_ITEMS = 20

function truncateUtf8Bytes(value: string, maxBytes: number): string {
  const encoder = new TextEncoder()
  if (encoder.encode(value).byteLength <= maxBytes) {
    return value
  }
  let low = 0
  let high = value.length
  while (low < high) {
    const mid = Math.ceil((low + high) / 2)
    if (encoder.encode(value.slice(0, mid)).byteLength <= maxBytes) {
      low = mid
    } else {
      high = mid - 1
    }
  }
  return value.slice(0, low)
}

export function normalizeChatSelection(selection?: ChatEditorSelection | null): ChatEditorSelection | null {
  if (!selection) {
    return null
  }
  if (selection.kind === 'text_block') {
    const out: ChatEditorSelection = {
      kind: 'text_block',
      resource_id: truncateUtf8Bytes(selection.resource_id, MAX_SELECTION_ID_BYTES),
      block_id: truncateUtf8Bytes(selection.block_id, MAX_SELECTION_ID_BYTES),
    }
    if (typeof selection.excerpt === 'string' && selection.excerpt.length > 0) {
      out.excerpt = truncateUtf8Bytes(selection.excerpt, MAX_SELECTION_EXCERPT_BYTES)
    }
    if (typeof selection.start_utf16 === 'number' && typeof selection.end_utf16 === 'number'
      && Number.isInteger(selection.start_utf16) && Number.isInteger(selection.end_utf16)
      && selection.start_utf16 >= 0 && selection.end_utf16 >= selection.start_utf16) {
      out.start_utf16 = selection.start_utf16
      out.end_utf16 = Math.min(selection.end_utf16, selection.start_utf16 + MAX_SELECTION_EXCERPT_BYTES)
    }
    return out
  }

  if (selection.kind === 'sheet_range' || selection.kind === 'sheet_table') {
    const out: ChatEditorSelection = {
      kind: 'sheet_range',
      resource_id: truncateUtf8Bytes(selection.resource_id, MAX_SELECTION_ID_BYTES),
      sheet_id: truncateUtf8Bytes(selection.sheet_id, MAX_SELECTION_ID_BYTES),
      table_id: truncateUtf8Bytes(selection.table_id ?? '', MAX_SELECTION_ID_BYTES),
    }
    if (Array.isArray(selection.row_ids)) {
      out.row_ids = selection.row_ids.slice(0, MAX_SELECTION_ITEMS).map((id) => truncateUtf8Bytes(id, MAX_SELECTION_ID_BYTES))
    }
    if (Array.isArray(selection.columns)) {
      out.columns = selection.columns.slice(0, MAX_SELECTION_ITEMS).map((col) => truncateUtf8Bytes(col, MAX_SELECTION_ID_BYTES))
    }
    return out
  }

  const out: ChatEditorSelection = {
    kind: selection.kind,
    resource_id: truncateUtf8Bytes(selection.resource_id, MAX_SELECTION_ID_BYTES),
  }
  if (typeof selection.excerpt === 'string' && selection.excerpt.length > 0) {
    out.excerpt = truncateUtf8Bytes(selection.excerpt, MAX_SELECTION_EXCERPT_BYTES)
  }
  return out
}

function parseSseBlock(block: string): ChatSseEvent | null {
  const lines = block.split('\n')
  let eventType = 'message'
  let idRaw: string | null = null
  const dataLines: string[] = []

  for (const rawLine of lines) {
    const line = rawLine.endsWith('\r') ? rawLine.slice(0, -1) : rawLine
    if (line === '' || line.startsWith(':')) {
      continue
    }
    const colon = line.indexOf(':')
    const field = colon === -1 ? line : line.slice(0, colon)
    let value = colon === -1 ? '' : line.slice(colon + 1)
    if (value.startsWith(' ')) {
      value = value.slice(1)
    }
    if (field === 'event') {
      eventType = value || 'message'
    } else if (field === 'data') {
      dataLines.push(value)
    } else if (field === 'id') {
      idRaw = value
    }
  }

  if (dataLines.length === 0 && eventType === 'message' && idRaw === null) {
    return null
  }

  const seq = idRaw !== null && /^(?:0|[1-9][0-9]*)$/.test(idRaw) ? Number.parseInt(idRaw, 10) : null
  const rawData = dataLines.join('\n')
  let parsedData: Record<string, unknown> = {}
  if (rawData !== '') {
    try {
      const candidate = JSON.parse(rawData) as unknown
      if (typeof candidate === 'object' && candidate !== null && !Array.isArray(candidate)) {
        parsedData = candidate as Record<string, unknown>
      }
    } catch {
      parsedData = {}
    }
  }

  return {
    seq,
    type: eventType,
    data: parsedData,
  }
}

function normalizeSegment(value: string, fallback: string): string {
  const trimmed = value.replace(/^\/+|\/+$/g, '')
  return trimmed === '' ? fallback : trimmed
}

export function createOfficeWorkspaceClient(options: OfficeWorkspaceClientOptions = {}): OfficeWorkspaceChatClient {
  const baseUrl = (options.baseUrl ?? '').replace(/\/+$/, '')
  const prefix = normalizeSegment(options.workspacePrefix ?? 'office', 'office')
  const apiPrefix = normalizeSegment(options.apiPrefix ?? 'api/vaulter-ai/v1', 'api/vaulter-ai/v1')
  const capabilitiesBase = (options.capabilitiesEndpoint ?? `${baseUrl}/${apiPrefix}/capabilities`).replace(/\/+$/, '')
  const rootPath = `${baseUrl}/${prefix}`
  const credentials = options.credentials ?? 'same-origin'
  const fetchFn = options.fetchImpl ?? globalThis.fetch?.bind(globalThis)

  // The transport consumes JSON failures as problem documents. Keep the nested
  // Office envelope available for the fallback http_<status> case.
  const errorBodies = new WeakMap<Response, Response>()
  const fetchOffice: typeof fetch = async (input, init) => {
    if (typeof fetchFn !== 'function') {
      throw new OfficeWorkspaceApiError('Fetch API is unavailable in this environment.', 0, 'temporarily_unavailable', true, 'retry')
    }
    const response = await fetchFn(input, { ...init, credentials })
    if (!response.ok && /json/i.test(response.headers.get('Content-Type') ?? '')) {
      errorBodies.set(response, response.clone())
    }
    return response
  }
  const transport = createTransport({ baseUrl: '', fetch: fetchOffice })

  async function officeError(cause: VaulterApiError, context: string): Promise<OfficeWorkspaceApiError> {
    const { response, status } = cause
    const fallback = cause.code === `http_${status}`
    let wire: WorkspaceWireErrorPayload['error']
    if (fallback && response) {
      const body = errorBodies.get(response) ?? response
      const payload: WorkspaceWireErrorPayload | null = await body.json().catch(() => null)
      wire = payload?.error
    }
    const code = typeof wire?.code === 'string' && wire.code !== '' ? wire.code : cause.code
    const defaultRetryable = fallback ? status >= 500 : cause.retryable !== 'never'
    const retryable = typeof wire?.retryable === 'boolean' ? wire.retryable : defaultRetryable
    const nextAction = typeof wire?.next_action === 'string' ? wire.next_action : 'fail'
    return new OfficeWorkspaceApiError(`${context} request failed (${code}).`, status, code, retryable, nextAction, cause)
  }

  const decisionCommands = new Map<string, string>()

  function decisionCommand(proposalId: string, input: DecideProposalInput): string {
    const key = `vaulter-ai:decision:${rootPath}:${proposalId}:${input.digest}`
    let previous = decisionCommands.get(key)
    try {
      previous ??= globalThis.sessionStorage?.getItem(key) ?? undefined
    } catch {
      // Storage may be unavailable on an embedded workspace.
    }
    const command = input.commandId ?? previous ?? `cmd-${Array.from(
      globalThis.crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0'),
    ).join('')}`
    decisionCommands.set(key, command)
    try {
      globalThis.sessionStorage?.setItem(key, command)
    } catch {
      // The workspace client still keeps the key for its lifetime.
    }
    return command
  }

  type WorkspaceRequestInit = RequestInitLike & { method: string; allowNoContent?: boolean }

  async function resolveJsonHeaders(signal?: AbortSignal): Promise<Record<string, string>> {
    if (!options.headers) return {}
    if (!signal) return options.headers()

    signal.throwIfAborted()
    let onAbort: () => void
    const aborted = new Promise<never>((_, reject) => {
      onAbort = () => reject(signal.reason)
      signal.addEventListener('abort', onAbort, { once: true })
    })
    try {
      return await Promise.race([options.headers(), aborted])
    } finally {
      signal.removeEventListener('abort', onAbort!)
    }
  }

  async function requestJson<T>(path: string, { method, allowNoContent, ...init }: WorkspaceRequestInit, base = rootPath): Promise<T> {
    let signal = options.signal
    if (options.timeoutMs !== undefined) {
      const timeout = AbortSignal.timeout(options.timeoutMs)
      signal = signal ? AbortSignal.any([signal, timeout]) : timeout
    }
    const customHeaders = options.headers ? await resolveJsonHeaders(signal) : {}
    signal?.throwIfAborted()
    const headers = { ...customHeaders, ...init.headers }
    if (init.json !== undefined) {
      headers['Content-Type'] = 'application/json'
    }
    if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) {
      const csrf = globalThis.document?.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
      if (csrf && !Object.keys(headers).some(name => ['x-csrf-token', 'x-xsrf-token'].includes(name.toLowerCase()))) {
        headers['X-CSRF-TOKEN'] = csrf
      }
    }

    // Keep the HTTP status for malformed Office envelopes, including empty 2xx responses.
    const response = await transport.raw(method, `${base}${path}`, {
      ...init,
      headers,
      signal,
    }).catch(async (error: unknown) => {
      if (error instanceof VaulterApiError) throw await officeError(error, 'Workspace')
      throw error
    })
    if (allowNoContent && response.status === 204) return undefined as T

    const parsed: unknown = await response.json().catch((error: unknown) => {
      if (error instanceof SyntaxError) return null
      throw error
    })
    if (typeof parsed !== 'object' || parsed === null || !('data' in parsed)) {
      throw new OfficeWorkspaceApiError('Malformed workspace JSON envelope.', response.status, 'temporarily_unavailable')
    }
    return (parsed as { data: T }).data
  }

  return {
    async listProposals(params?: ListProposalsOptions): Promise<ProposalDetails[]> {
      const search = new URLSearchParams()
      if (params?.resourceId) {
        search.set('resource_id', params.resourceId)
      }
      if (params?.decision) {
        search.set('decision', params.decision)
      }
      const suffix = search.toString()
      return requestJson<ProposalDetails[]>(suffix === '' ? '/proposals' : `/proposals?${suffix}`, { method: 'GET' })
    },

    async getProposal(proposalId: string): Promise<ProposalDetails> {
      return requestJson<ProposalDetails>(`/proposals/${encodeURIComponent(proposalId)}`, { method: 'GET' })
    },

    async decideProposal(proposalId: string, input: DecideProposalInput): Promise<ProposalDecisionResult> {
      return requestJson<ProposalDecisionResult>(`/proposals/${encodeURIComponent(proposalId)}/decision`, {
        method: 'POST',
        headers: { 'X-Vaulter-Decision-Replay': 'strict-v1' },
        json: {
          digest: input.digest,
          approved: input.approved,
          command_id: decisionCommand(proposalId, input),
        },
      })
    },

    async getRun(runId: string): Promise<RunDetails> {
      return requestJson<RunDetails>(`/runs/${encodeURIComponent(runId)}`, { method: 'GET' })
    },

    async resumeRun(runId: string, resumeOptions: ResumeRunOptions = {}): Promise<RunDetails> {
      return requestJson<RunDetails>(`/runs/${encodeURIComponent(runId)}/resume`, {
        method: 'POST',
        json: {
          ...(resumeOptions.argumentsByResource ? { arguments_by_resource: resumeOptions.argumentsByResource } : {}),
          ...(resumeOptions.rereadOnly !== undefined ? { reread_only: resumeOptions.rereadOnly } : {}),
        },
      })
    },

    async getCapabilities(resourceId: string, capOptions: { schemaFor?: string } = {}): Promise<ResourceCapabilities> {
      const search = new URLSearchParams({ resource_id: resourceId })
      if (capOptions.schemaFor) {
        search.set('schema_for', capOptions.schemaFor)
      }
      return requestJson<ResourceCapabilities>(`?${search.toString()}`, { method: 'GET' }, capabilitiesBase)
    },

    async createChatSession(input: CreateChatSessionInput = {}): Promise<ChatSessionDetails> {
      return requestJson<ChatSessionDetails>('/chat/sessions', {
        method: 'POST',
        json: {
          ...(input.retentionSeconds !== undefined ? { retention_seconds: input.retentionSeconds } : {}),
          ...(input.resourceId ? { resource_id: input.resourceId } : {}),
          ...(input.title ? { title: input.title } : {}),
          ...(input.clientRequestId ? { client_request_id: input.clientRequestId } : {}),
          ...(input.provider ? { provider: input.provider } : {}),
          ...(input.model ? { model: input.model } : {}),
          ...(input.consentedRecipient ? { consented_recipient: input.consentedRecipient } : {}),
        },
      })
    },

    async getChatSession(sessionId: string, options?: { before?: string | null }): Promise<ChatSessionDetails> {
      const q = options?.before ? `?before=${encodeURIComponent(options.before)}` : ''
      return requestJson<ChatSessionDetails>(`/chat/sessions/${encodeURIComponent(sessionId)}${q}`, { method: 'GET' })
    },

    async listChatSessions(options?: { cursor?: string | null; limit?: number; resourceId?: string | null; state?: 'active' | 'archived' | null }): Promise<ChatSessionListResult> {
      const params = new URLSearchParams()
      if (options?.cursor) {
        params.set('cursor', options.cursor)
      }
      if (typeof options?.limit === 'number' && options.limit > 0) {
        params.set('limit', String(options.limit))
      }
      if (options?.resourceId) {
        params.set('resource_id', options.resourceId)
      }
      if (options?.state) {
        params.set('state', options.state)
      }
      const query = params.toString()
      return requestJson<ChatSessionListResult>(`/chat/sessions${query ? `?${query}` : ''}`, { method: 'GET' })
    },

    async updateChatSession(sessionId: string, input: UpdateChatSessionInput): Promise<ChatSessionDetails> {
      return requestJson<ChatSessionDetails>(`/chat/sessions/${encodeURIComponent(sessionId)}`, {
        method: 'PATCH',
        json: {
          ...(input.title !== undefined ? { title: input.title } : {}),
          ...(input.provider !== undefined ? { provider: input.provider } : {}),
          ...(input.model !== undefined ? { model: input.model } : {}),
          ...(input.recipient !== undefined ? { recipient: input.recipient } : {}),
          ...(input.consentedRecipient !== undefined ? { consented_recipient: input.consentedRecipient } : {}),
        },
      })
    },

    async archiveChatSession(sessionId: string): Promise<ArchiveChatSessionResult> {
      return requestJson<ArchiveChatSessionResult>(`/chat/sessions/${encodeURIComponent(sessionId)}/archive`, {
        method: 'POST',
      })
    },

    async unarchiveChatSession(sessionId: string): Promise<{ session_id: string; state: string }> {
      return requestJson<{ session_id: string; state: string }>(`/chat/sessions/${encodeURIComponent(sessionId)}/unarchive`, {
        method: 'POST',
      })
    },

    async deleteChatSession(sessionId: string): Promise<{ session_id: string; state: string; provider_cleanup_state?: string | null }> {
      return requestJson<{ session_id: string; state: string; provider_cleanup_state?: string | null }>(`/chat/sessions/${encodeURIComponent(sessionId)}`, {
        method: 'DELETE',
      })
    },

    async listChatRules(sessionId: string): Promise<{ rules: ChatRule[] }> {
      return requestJson<{ rules: ChatRule[] }>(`/chat/sessions/${encodeURIComponent(sessionId)}/rules`, { method: 'GET' })
    },

    async addChatRule(sessionId: string, body: string, pinned = true): Promise<ChatRule> {
      return requestJson<ChatRule>(`/chat/sessions/${encodeURIComponent(sessionId)}/rules`, {
        method: 'POST',
        json: { body, pinned },
      })
    },

    async updateChatRule(sessionId: string, ruleId: string, input: { body?: string; pinned?: boolean }): Promise<ChatRule> {
      return requestJson<ChatRule>(`/chat/sessions/${encodeURIComponent(sessionId)}/rules/${encodeURIComponent(ruleId)}`, {
        method: 'PATCH',
        json: input,
      })
    },

    async deleteChatRule(sessionId: string, ruleId: string): Promise<void> {
      await requestJson<unknown>(`/chat/sessions/${encodeURIComponent(sessionId)}/rules/${encodeURIComponent(ruleId)}`, {
        method: 'DELETE',
        allowNoContent: true,
      })
    },

    async confirmChatProposal(sessionId: string, proposalId: string, input: { applied_revision_id: string; applied_block_id?: string | null; command_id?: string | null }) {
      return requestJson<{ message_id: string; applied_revision_id: string; applied_block_id?: string | null; status: string }>(
        `/chat/sessions/${encodeURIComponent(sessionId)}/proposals/${encodeURIComponent(proposalId)}/confirm`,
        { method: 'POST', json: input },
      )
    },

    async rejectChatProposal(sessionId: string, proposalId: string) {
      return requestJson<{ message_id: string; status: string }>(
        `/chat/sessions/${encodeURIComponent(sessionId)}/proposals/${encodeURIComponent(proposalId)}/reject`,
        { method: 'POST' },
      )
    },

    async cancelChatRun(sessionId: string, runId: string): Promise<CancelChatRunResult> {
      return requestJson<CancelChatRunResult>(
        `/chat/sessions/${encodeURIComponent(sessionId)}/runs/${encodeURIComponent(runId)}/cancel`,
        { method: 'POST' },
      )
    },

    async retryChatRun(sessionId: string, runId: string): Promise<RetryChatRunResult> {
      return requestJson<RetryChatRunResult>(
        `/chat/sessions/${encodeURIComponent(sessionId)}/runs/${encodeURIComponent(runId)}/retry`,
        { method: 'POST' },
      )
    },

    async postChatMessage(sessionId: string, input: PostChatMessageInput): Promise<PostChatMessageResult> {
      const normalizedSelection = normalizeChatSelection(input.selection)
      return requestJson<PostChatMessageResult>(`/chat/sessions/${encodeURIComponent(sessionId)}/messages`, {
        method: 'POST',
        json: {
          message_id: input.messageId,
          content: input.content,
          resource_ids: input.resourceIds ?? [],
          ...(normalizedSelection !== null ? { selection: normalizedSelection } : {}),
        },
      })
    },

    connectChatEvents(sessionId: string, eventOptions: ConnectChatEventsOptions): ChatEventSubscription {
      let currentSeq = Math.max(0, Math.trunc(eventOptions.cursor ?? 0))
      let isClosed = false
      let attempt = 0
      let activeAbort: AbortController | null = null
      let retryTimer: ReturnType<typeof setTimeout> | null = null

      const maxAttempts = eventOptions.maxReconnectAttempts ?? Number.POSITIVE_INFINITY
      const baseDelay = eventOptions.baseReconnectDelayMs ?? 150
      const maxDelay = eventOptions.maxReconnectDelayMs ?? 4000

      const waitReconnect = (delayMs: number): Promise<boolean> => new Promise((resolve) => {
        if (isClosed) {
          resolve(false)
          return
        }
        retryTimer = setTimeout(() => {
          retryTimer = null
          resolve(!isClosed)
        }, delayMs)
      })

      // SSE owns its reconnect budget and must outlive the JSON request deadline.
      const pump = async (): Promise<void> => {
        while (!isClosed) {
          activeAbort = new AbortController()
          let openedAt: number | undefined
          const resetIfStable = () => {
            if (openedAt !== undefined && performance.now() - openedAt >= 10_000) {
              attempt = 0
            }
            openedAt = undefined
          }
          try {
            const customHeaders = options.headers ? await options.headers() : {}
            if (isClosed) return
            currentSeq = Math.max(currentSeq, eventOptions.snapshotCursor?.() ?? 0)
            const headers: Record<string, string> = {
              Accept: 'text/event-stream',
              'Last-Event-ID': String(currentSeq),
              ...customHeaders,
            }

            const streamUrl = `${rootPath}/chat/sessions/${encodeURIComponent(sessionId)}/events?cursor=${currentSeq}`
            const response = await fetchOffice(streamUrl, {
              method: 'GET',
              headers,
              signal: activeAbort.signal,
            })

            if (isClosed) {
              return
            }

            if (!response.ok) {
              const apiError = await officeError(await VaulterApiError.fromResponse(response), 'Chat SSE')
              if (isClosed) return
              if (apiError.code === 'cursor_expired') {
                eventOptions.onEvent({ seq: null, type: 'reset', data: {} })
                await eventOptions.onReset?.()
                isClosed = true
                return
              }
              if (!apiError.retryable) {
                eventOptions.onError?.(apiError)
                isClosed = true
                return
              }
              throw apiError
            }

            openedAt = performance.now()
            await eventOptions.onOpen?.()
            if (isClosed) {
              return
            }

            let resetTriggered = false
            const processBuffer = async (input: string, flushAll: boolean): Promise<string> => {
              let normalized = input.replace(/\r\n/g, '\n')
              if (flushAll) normalized += '\n\n'
              while (true) {
                const boundary = normalized.indexOf('\n\n')
                if (boundary === -1) {
                  break
                }
                const block = normalized.slice(0, boundary)
                normalized = normalized.slice(boundary + 2)
                const parsedEvent = parseSseBlock(block)
                if (!parsedEvent) {
                  continue
                }
                if (parsedEvent.seq !== null && parsedEvent.seq > currentSeq) {
                  currentSeq = parsedEvent.seq
                }
                attempt = 0
                eventOptions.onEvent(parsedEvent)
                if (parsedEvent.type === 'reset') {
                  resetTriggered = true
                  await eventOptions.onReset?.()
                  isClosed = true
                  return ''
                }
              }

              return normalized
            }

            if (response.body && typeof response.body.getReader === 'function') {
              const reader = response.body.getReader()
              const decoder = new TextDecoder()
              let buffer = ''
              while (!isClosed) {
                const { done, value } = await reader.read()
                if (done) {
                  buffer += decoder.decode()
                  await processBuffer(buffer, true)
                  break
                }
                buffer += decoder.decode(value, { stream: true })
                buffer = await processBuffer(buffer, false)
                if (resetTriggered || isClosed) {
                  await reader.cancel().catch(() => undefined)
                  break
                }
              }
            } else {
              const bodyText = await response.text()
              await processBuffer(bodyText, true)
            }

            if (resetTriggered || isClosed) {
              return
            }

            resetIfStable()
            await eventOptions.onClose?.()
            if (isClosed) {
              return
            }

            if (attempt >= maxAttempts) {
              isClosed = true
              return
            }
            const delayMs = Math.min(maxDelay, baseDelay * (2 ** attempt))
            attempt += 1
            const shouldContinue = await waitReconnect(delayMs)
            if (!shouldContinue) {
              return
            }
          } catch (err) {
            if (isClosed) {
              return
            }
            if (err instanceof DOMException && err.name === 'AbortError') {
              return
            }
            resetIfStable()
            const apiError = err instanceof OfficeWorkspaceApiError
              ? err
              : new OfficeWorkspaceApiError(
                err instanceof Error ? err.message : 'Chat SSE connection interrupted.',
                0,
                'temporarily_unavailable',
                true,
                'retry',
              )
            eventOptions.onError?.(apiError)
            if (typeof fetchFn !== 'function' || !apiError.retryable || attempt >= maxAttempts) {
              isClosed = true
              return
            }
            const delayMs = Math.min(maxDelay, baseDelay * (2 ** attempt))
            attempt += 1
            const shouldContinue = await waitReconnect(delayMs)
            if (!shouldContinue) {
              return
            }
          } finally {
            activeAbort = null
          }
        }
      }

      function close(): void {
        if (isClosed) return
        isClosed = true
        if (retryTimer !== null) {
          clearTimeout(retryTimer)
          retryTimer = null
        }
        activeAbort?.abort()
        options.signal?.removeEventListener('abort', close)
      }

      if (options.signal?.aborted) {
        close()
      } else {
        options.signal?.addEventListener('abort', close, { once: true })
        void pump().finally(() => options.signal?.removeEventListener('abort', close))
      }

      return {
        close,
        get closed(): boolean {
          return isClosed
        },
        get lastSeq(): number {
          return currentSeq
        },
      }
    },
  }
}
