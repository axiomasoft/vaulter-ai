import { computed, getCurrentInstance, getCurrentScope, onScopeDispose, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import {
  normalizeChatSelection,
  OfficeWorkspaceApiError,
  type ChatEventSubscription,
  type OfficeChatClient,
  type OfficeWorkspaceClient,
} from '../api/client'
import type {
  CancelChatRunResult,
  ChatEditorSelection,
  ChatMessage,
  VisibleChatMessage,
  ChatProviderOption,
  ChatProviderStatus,
  ChatRule,
  ChatRunSummary,
  ChatSessionDetails,
  ChatSessionListResult,
  ChatSessionSummary,
  ChatSseEvent,
  ChatSummary,
  ChatToolCallSummary,
  ProposalDecisionResult,
  ProposalDetails,
  RetryChatRunResult,
} from '../api/types'

export interface ChatLiveFragment {
  id: string
  run_id: string | null
  text: string
  seqs: number[]
  interrupted: boolean
  reason?: 'provider_unavailable'
  hidden: boolean
  finished: boolean
}

export interface UseOfficeChatOptions {
  onAccessInvalidated?: () => void
  onSessionChange?: () => void
  sessionId?: string | null
  initialSession?: ChatSessionDetails | null
  resourceIds?: string[]
  initialSelection?: ChatEditorSelection | null
  autoLoadProposals?: boolean
  baseReconnectDelayMs?: number
  maxReconnectAttempts?: number
  workspaceId?: string | null
  recipient?: string | null
  fetchMissingEvents?: (sessionId: string, afterSeq: number) => Promise<ChatSseEvent[]>
}

export interface DocumentTurn {
  messageId: string
  content: string
  selection?: { excerpt: string; block_id?: string } | null
  document_text: string
  outline: string[]
  signal?: AbortSignal
}

export type DocumentChatClient = Omit<OfficeChatClient, 'connectChatEvents' | 'postChatMessage'> & {
  postDocumentTurn(sessionId: string, input: DocumentTurn): Promise<{
    session_id: string
    user_message_id: string
    assistant: VisibleChatMessage
  }>
}

export type OfficeChatCompatibleClient = (OfficeChatClient | DocumentChatClient) & Partial<Pick<OfficeWorkspaceClient, 'getProposal' | 'decideProposal' | 'getCapabilities'>>

function normalizeError(err: unknown): OfficeWorkspaceApiError {
  if (err instanceof OfficeWorkspaceApiError) {
    return err
  }
  const message = err instanceof Error ? err.message : 'Unexpected chat error.'
  const status = (err as { status?: number })?.status
  if (status && [401, 403, 404, 410].includes(status)) return new OfficeWorkspaceApiError(message, status, 'resource_unavailable', false, 'stop')
  return new OfficeWorkspaceApiError(message, 0, 'temporarily_unavailable', true, 'retry')
}

function generateMessageId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `msg-${Date.now()}-${Math.random().toString(16).slice(2, 10)}`
}

export function useOfficeChat(client: OfficeChatCompatibleClient, options: UseOfficeChatOptions = {}) {
  const session = shallowRef<ChatSessionDetails | null>(options.initialSession ?? null)
  const sessionId = ref<string | null>(options.initialSession?.session_id ?? options.sessionId ?? null)
  const activeRunId = ref<string | null>(
    options.initialSession?.runs.at(-1)?.run_id ?? null,
  )
  const messages = ref<ChatMessage[]>(options.initialSession?.messages ? [...options.initialSession.messages] : [])
  const runs = ref<ChatRunSummary[]>(options.initialSession?.runs ? [...options.initialSession.runs] : [])
  const toolCalls = ref<ChatToolCallSummary[]>(options.initialSession?.tool_calls ? [...options.initialSession.tool_calls] : [])
  const provider = ref<ChatProviderStatus | null>(options.initialSession?.provider ?? null)
  const rules = ref<ChatRule[]>(options.initialSession?.rules ? [...options.initialSession.rules] : [])
  const summary = ref<ChatSummary | null>(options.initialSession?.summary ?? null)
  const providers = ref<ChatProviderOption[]>([])
  const selectedProvider = ref<string | null>(options.initialSession?.selected_provider ?? null)
  const selectedModel = ref<string | null>(options.initialSession?.selected_model ?? null)
  const draftsByThread = ref<Record<string, string>>({})
  const showArchived = ref(false)
  const loadingOlder = ref(false)
  const nextBefore = ref<string | null>(options.initialSession?.next_before ?? null)
  const hasOlder = computed(() => !!nextBefore.value)
  const lastSeq = ref<number>(options.initialSession?.last_seq ?? 0)
  const tabId = generateMessageId()
  let opening: Promise<string> | null = null
  let listTicket = 0
  let providerTicket = 0
  let pendingClientRequestId: string | null = null
  let syncChannel: BroadcastChannel | null = null

  function broadcastSync(type: 'threads_updated' | 'messages_updated', targetSessionId: string | null): void {
    try {
      syncChannel?.postMessage({ type, sessionId: targetSessionId, tabId })
    } catch {
      // Ignore unavailable BroadcastChannel environments.
    }
  }

  function setupSyncChannel(): void {
    if (disposed || typeof BroadcastChannel === 'undefined') return
    syncChannel?.close()
    syncChannel = null
    const resourceKey = resourceIds.value[0]
    if (!workspaceId.value || !resourceKey) return
    try {
      syncChannel = new BroadcastChannel(`vaulter-ai-chat:${workspaceId.value}:${resourceKey}`)
      const channel = syncChannel
      channel.onmessage = (event) => {
        if (channel !== syncChannel) return
        const data = event.data as { type?: string; sessionId?: string | null; tabId?: string } | null
        if (!data || data.tabId === tabId || disposed) return
        if (data.type === 'threads_updated') {
          void loadSessions().catch(() => {})
          if (data.sessionId && data.sessionId === sessionId.value) void refreshSession(data.sessionId).catch(() => {})
        } else if (data.type === 'messages_updated' && data.sessionId && data.sessionId === sessionId.value) {
          void refreshSession(data.sessionId).catch(() => {})
        }
      }
    } catch {
      syncChannel = null
    }
  }

  const liveFragments = ref<ChatLiveFragment[]>([])
  const proposalsById = ref<Record<string, ProposalDetails>>({})
  const selection = ref<ChatEditorSelection | null>(normalizeChatSelection(options.initialSelection))
  const resourceIds = ref<string[]>(options.resourceIds ? [...options.resourceIds] : [])

  const loading = ref(false)
  const sending = ref(false)
  const streamConnected = ref(false)
  const submittingProposalIds = ref<string[]>([])
  const error = ref<OfficeWorkspaceApiError | null>(null)
  const lastDecisionWon = ref<boolean | null>(null)
  const resetCount = ref(0)
  const hasHiddenContent = ref(false)
  const workspaceId = ref<string | null>(options.workspaceId ?? null)
  const recipient = ref<string | null>(options.recipient ?? null)
  const consentedRecipient = ref<string | null>(null)
  const requiresReconsent = computed<boolean>(() => (
    recipient.value !== null && recipient.value !== consentedRecipient.value
  ))
  const pendingEventsBySeq = new Map<number, ChatSseEvent>()
  let workspaceEpoch = 0
  let catalogLoaded = false
  let selectionTicket = 0
  let gapRecoveryInFlight = false

  // Separate explicit UI status flags (interrupted vs waiting approval vs owner committed vs verified)
  const approvalWaitingByRun = ref<Record<string, boolean>>({})
  const ownerCommittedByRun = ref<Record<string, boolean>>({})
  const verifiedByRun = ref<Record<string, boolean>>({})
  const verificationFailedByRun = ref<Record<string, boolean>>({})
  const verifiedOutcomeByRun = ref<Record<string, string | null>>({})
  const interruptedByRun = ref<Record<string, boolean>>({})

  let subscription: ChatEventSubscription | null = null
  let fragmentCounter = 0
  let sessionGeneration = 0
  let snapshotTicket = 0
  const proposalTickets = new Map<string, number>()
  const recoveryAttempts = new Map<string, number>()
  let recoveryTimer: ReturnType<typeof setTimeout> | null = null
  let proposalEpoch = 0
  let disposed = false
  setupSyncChannel()
  if (getCurrentScope()) onScopeDispose(() => {
    disposed = true
    resetAll()
  })
  let streamGeneration = 0

  const autoLoadProposals = options.autoLoadProposals ?? true

  function setSelection(nextSelection: ChatEditorSelection | null): void {
    selection.value = normalizeChatSelection(nextSelection)
  }

  function setResourceIds(ids: string[]): void {
    const next = Array.from(new Set(ids.filter((id) => id.trim() !== '')))
    if (next.length === resourceIds.value.length && next.every((id, i) => resourceIds.value[i] === id)) return
    const boundToOtherResource = session.value?.resource_id != null && !next.includes(session.value.resource_id)
    if (
      boundToOtherResource
      || workspaceId.value !== null
      || sessions.value.length > 0
      || rules.value.length > 0
      || summary.value !== null
    ) {
      resetAll()
    }
    resourceIds.value = next
    setupSyncChannel()
  }

  function grantConsent(targetRecipient: string): void {
    if (!targetRecipient || targetRecipient !== recipient.value) return
    consentedRecipient.value = targetRecipient
  }

  function setRecipient(nextRecipient: string | null): void {
    if (recipient.value !== nextRecipient) consentedRecipient.value = null
    recipient.value = nextRecipient
  }

  function setWorkspaceScope(nextWorkspaceId: string | null): void {
    if (nextWorkspaceId === workspaceId.value) return
    resetAll()
    workspaceId.value = nextWorkspaceId
    setupSyncChannel()
  }

  function verifiedReceipt(call: ChatToolCallSummary): boolean {
    if (call.hidden === true || !call.receipt_id) {
      return false
    }
    return call.receipt_verified ?? (call.state === 'verified' && call.tool === 'office.commit')
  }

  function applySessionSnapshot(details: ChatSessionDetails, resetCursor = false): void {
    if (disposed) return
    const sameSession = sessionId.value === details.session_id
    const canRestoreFragments = resetCursor || !sameSession || details.last_seq >= lastSeq.value
    if (!canRestoreFragments && !details.tool_calls.some((c) => c.hidden)
      && !details.messages.some((m) => 'hidden' in m && m.hidden)
      && !details.live_fragments?.some((f) => f.hidden)) return
    session.value = details
    sessionId.value = details.session_id
    provider.value = details.provider
    runs.value = [...details.runs]
    lastSeq.value = sameSession && !resetCursor ? Math.max(lastSeq.value, details.last_seq) : details.last_seq

    const hiddenRunIds = new Set<string>()
    const completedAssistantRuns = new Set<string>()
    let foundHidden = false

    messages.value = details.messages.map((msg) => {
      if ('hidden' in msg && msg.hidden === true) {
        foundHidden = true
        return { message_id: msg.message_id, hidden: true }
      }
      if (msg.role === 'assistant' && msg.run_id) {
        completedAssistantRuns.add(msg.run_id)
      }
      return msg
    })

    const nextWaiting: Record<string, boolean> = {}
    const nextCommitted: Record<string, boolean> = {}
    const nextVerified: Record<string, boolean> = {}
    const nextFailedVerify: Record<string, boolean> = {}

    toolCalls.value = details.tool_calls.map((tc) => {
      if ('hidden' in tc && tc.hidden === true) {
        foundHidden = true
        hiddenRunIds.add(tc.run_id)
        return { call_id: tc.call_id, run_id: tc.run_id, hidden: true }
      }
      if (tc.state === 'awaiting_approval') {
        nextWaiting[tc.run_id] = true
      }
      if (tc.receipt_id !== null && (tc.state === 'committed' || tc.state === 'verified')) {
        nextCommitted[tc.run_id] = true
      }
      if (verifiedReceipt(tc)) {
        nextVerified[tc.run_id] = true
      }
      if (tc.receipt_verification_failed === true) {
        nextFailedVerify[tc.run_id] = true
      }
      return tc
    })

    if (details.live_fragments?.some((fragment) => fragment.hidden)) {
      foundHidden = true
    }
    hasHiddenContent.value = foundHidden
    if (foundHidden) {
      options.onAccessInvalidated?.()
      selection.value = null
      proposalEpoch += 1
      // Scrub cached selection & proposal cards associated with hidden runs or revoked scope.
      const nextProposals: Record<string, ProposalDetails> = {}
      for (const [pid, prop] of Object.entries(proposalsById.value)) {
        const propRunId = prop.run?.run_id
        const isVisibleCall = details.tool_calls.some(
          (tc) => !('hidden' in tc && tc.hidden === true) && tc.proposal_id === pid,
        )
        if (isVisibleCall && (!propRunId || !hiddenRunIds.has(propRunId))) {
          nextProposals[pid] = prop
        }
      }
      proposalsById.value = nextProposals
    }

    if (details.live_fragments && canRestoreFragments) {
      liveFragments.value = details.live_fragments.map((fragment) => ({
        ...fragment,
        id: `snapshot-${fragment.seqs[0]}`,
        finished: !!fragment.run_id && completedAssistantRuns.has(fragment.run_id),
      }))
      interruptedByRun.value = {}
    } else if (resetCursor || !sameSession) {
      liveFragments.value = []
      interruptedByRun.value = {}
    } else {
      liveFragments.value = liveFragments.value
        .filter((frag) => !frag.run_id || !completedAssistantRuns.has(frag.run_id) || frag.hidden || frag.interrupted)
        .map((frag) => foundHidden ? { ...frag, text: '', hidden: true } : frag)
      if (foundHidden) {
        interruptedByRun.value = {}
      }
    }

    approvalWaitingByRun.value = nextWaiting
    ownerCommittedByRun.value = nextCommitted
    verifiedByRun.value = nextVerified
    verificationFailedByRun.value = nextFailedVerify
    if (foundHidden) verifiedOutcomeByRun.value = {}
    if (!sameSession || !activeRunId.value || !details.runs.some((run) => run.run_id === activeRunId.value)) {
      activeRunId.value = details.runs.at(-1)?.run_id ?? null
    }

    const visible = new Set<string>()
    for (const call of details.tool_calls) {
      if (!call.hidden && call.proposal_id) visible.add(call.proposal_id)
    }
    const kept: Record<string, ProposalDetails> = {}
    proposalEpoch += 1
    proposalTickets.clear()
    for (const id of visible) {
      const card = proposalsById.value[id]
      const receipt = knownReceipt(id)
      if (card && (!receipt || card.execution.receipt_id === receipt)) kept[id] = card
      if (autoLoadProposals && (!kept[id] || card?.approval.decision === 'pending'
        || card?.execution.owner_status !== 'committed' || card.verification.status === 'unverified')) {
        void fetchProposalSafe(id)
      }
    }
    if (details.rules !== undefined) {
      rules.value = [...details.rules]
    }
    if (details.summary !== undefined) {
      summary.value = details.summary
    }
    if (details.next_before !== undefined) {
      nextBefore.value = details.next_before
    }
    if (details.selected_provider !== undefined) {
      selectedProvider.value = details.selected_provider
    }
    if (details.selected_model !== undefined) {
      selectedModel.value = details.selected_model
    }
    if (details.consented_recipient !== undefined) {
      consentedRecipient.value = details.consented_recipient
    }
    syncRecipient()
    if (foundHidden) {
      rules.value = []
      summary.value = null
      draftsByThread.value = {}
      sessions.value = []
      consentedRecipient.value = null
      session.value = { ...details, title: null, rules: [], summary: null, consented_recipient: null }
    }
    proposalsById.value = kept
  }

  function dropPendingCard(id: string): void {
    if (proposalsById.value[id]?.approval.decision !== 'pending') return
    const cards = { ...proposalsById.value }
    delete cards[id]
    proposalsById.value = cards
  }

  function knownReceipt(id: string): string | null {
    for (const call of toolCalls.value) {
      if (!call.hidden && call.proposal_id === id && call.receipt_id) return call.receipt_id
    }
    return null
  }

  // The model stream is optional after approval. Reconcile only through authenticated reads.
  function recoverReceipt(id: string): void {
    if (!recoveryAttempts.has(id)) recoveryAttempts.set(id, 0)
    scheduleRecovery()
  }

  function scheduleRecovery(): void {
    if (recoveryTimer !== null || disposed || !sessionId.value) return
    const pending = Array.from(recoveryAttempts).filter(([id, attempt]) => (
      attempt < 5 && !knownReceipt(id) && proposalsById.value[id]?.execution.owner_status !== 'rejected'
    ))
    if (!pending.length) return
    const generation = sessionGeneration
    const delay = 500 * (2 ** Math.min(...pending.map(([, attempt]) => attempt)))
    recoveryTimer = setTimeout(async () => {
      if (generation !== sessionGeneration || disposed) return
      let needed = false
      for (const [id, attempt] of recoveryAttempts) {
        if (attempt < 5 && !knownReceipt(id) && proposalsById.value[id]?.execution.owner_status !== 'rejected') {
          recoveryAttempts.set(id, attempt + 1)
          needed = true
        }
      }
      try {
        if (needed) await refreshSession()
      } catch {
        // A transient read can be retried within the same bounded window.
      } finally {
        if (generation === sessionGeneration) {
          recoveryTimer = null
          scheduleRecovery()
        }
      }
    }, delay)
  }

  async function fetchProposalSafe(proposalId: string, observedReceipt?: string): Promise<void> {
    if (typeof client.getProposal !== 'function') {
      return
    }
    const epoch = proposalEpoch
    const ticket = (proposalTickets.get(proposalId) ?? 0) + 1
    proposalTickets.set(proposalId, ticket)
    const current = () => !disposed && epoch === proposalEpoch && proposalTickets.get(proposalId) === ticket
    try {
      const prop = await client.getProposal(proposalId)
      if (!current()) return
      const receipt = knownReceipt(proposalId) ?? observedReceipt
      if (prop.proposal_id !== proposalId || (receipt && receipt !== prop.execution.receipt_id)) return
      proposalsById.value = {
        ...proposalsById.value,
        [proposalId]: prop,
      }
      if (prop.approval.decision === 'approved' && !receipt && prop.execution.owner_status !== 'rejected') {
        recoverReceipt(proposalId)
      }
      const rid = prop.run?.run_id
      if (rid) {
        if (prop.approval.decision === 'pending' && prop.approval.mode === 'human') {
          approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [rid]: true }
        } else if (prop.approval.decision !== 'pending') {
          approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [rid]: false }
        }
        if (prop.execution.owner_status === 'committed' && prop.execution.receipt_id) {
          ownerCommittedByRun.value = { ...ownerCommittedByRun.value, [rid]: true }
        }
        if (prop.verification.status === 'passed' && prop.verification.mode === 'at_commit' && prop.execution.receipt_id) {
          verifiedByRun.value = { ...verifiedByRun.value, [rid]: true }
        } else if (prop.verification.status === 'failed') {
          verificationFailedByRun.value = { ...verificationFailedByRun.value, [rid]: true }
        }
      }
    } catch {
      if (!current()) return
      const copy = { ...proposalsById.value }
      delete copy[proposalId]
      proposalsById.value = copy
    }
  }

  async function ensureSession(retentionSeconds?: number): Promise<string> {
    if (disposed) throw new Error('Chat disposed.')
    if (!syncChannel) setupSyncChannel()
    if (sessionId.value) return sessionId.value
    if (opening) return opening
    const task = createSession(retentionSeconds)
    opening = task
    try {
      return await task
    } finally {
      if (opening === task) opening = null
    }
  }

  async function createSession(retentionSeconds?: number): Promise<string> {
    if (sessionId.value) {
      return sessionId.value
    }
    const generation = sessionGeneration
    loading.value = true
    error.value = null
    if (!pendingClientRequestId) {
      pendingClientRequestId = generateMessageId()
    }
    try {
      const created = await client.createChatSession({
        ...(retentionSeconds !== undefined ? { retentionSeconds } : {}),
        ...(workspaceId.value && resourceIds.value[0] ? { resourceId: resourceIds.value[0] } : {}),
        clientRequestId: pendingClientRequestId,
        ...(selectedProvider.value ? { provider: selectedProvider.value } : {}),
        ...(selectedModel.value ? { model: selectedModel.value } : {}),
        ...(consentedRecipient.value ? { consentedRecipient: consentedRecipient.value } : {}),
      })
      if (disposed || generation !== sessionGeneration) throw new Error('Chat session changed.')
      pendingClientRequestId = null
      if (generation === sessionGeneration) {
        applySessionSnapshot(created)
        if (!sessions.value.some((s) => s.session_id === created.session_id)) {
          sessions.value = [
            {
              session_id: created.session_id,
              state: created.state,
              last_seq: created.last_seq,
              resource_id: created.resource_id ?? resourceIds.value[0] ?? null,
              title: created.title ?? 'Новый диалог',
              selected_provider: created.selected_provider ?? selectedProvider.value,
              selected_model: created.selected_model ?? selectedModel.value,
              consented_recipient: created.consented_recipient ?? consentedRecipient.value,
              last_activity_at: created.last_activity_at ?? new Date().toISOString(),
            },
            ...sessions.value,
          ]
        }
        broadcastSync('threads_updated', created.session_id)
      }
      return created.session_id
    } catch (err) {
      if (generation === sessionGeneration) error.value = normalizeError(err)
      throw normalizeError(err)
    } finally {
      if (generation === sessionGeneration) loading.value = false
    }
  }

  async function refreshSession(
    targetSessionId?: string,
    fromStream?: { generation: number; resetCursor?: boolean; preserveErrorOnStart?: boolean },
  ): Promise<ChatSessionDetails> {
    const id = targetSessionId ?? sessionId.value
    if (!id) {
      throw new OfficeWorkspaceApiError('No chat session id specified.', 400, 'invalid_input', false, 'fail')
    }
    if (id !== sessionId.value && !fromStream) beginSessionChange(id)
    const ticket = ++snapshotTicket
    const current = () => !disposed && ticket === snapshotTicket && sessionId.value === id
      && (!fromStream || fromStream.generation === streamGeneration)
    loading.value = true
    if (!fromStream?.preserveErrorOnStart) {
      error.value = null
    }
    try {
      const details = await client.getChatSession(id)
      if (details.session_id !== id) throw new Error('Chat session ID mismatch.')
      if (current()) {
        error.value = null
        applySessionSnapshot(details, fromStream?.resetCursor)
      }
      return details
    } catch (err) {
      const apiError = normalizeError(err)
      if (current()) {
        error.value = apiError
        if ([401, 403, 404, 410].includes(apiError.status)) {
          clearSessionContent()
        }
      }
      throw apiError
    } finally {
      if (ticket === snapshotTicket) loading.value = false
    }
  }

  function drainBufferedEvents(): void {
    while (pendingEventsBySeq.has(lastSeq.value + 1)) {
      const next = pendingEventsBySeq.get(lastSeq.value + 1)!
      pendingEventsBySeq.delete(lastSeq.value + 1)
      applySseEvent(next)
    }
  }

  async function requestGapRecovery(): Promise<void> {
    const id = sessionId.value
    if (!id || gapRecoveryInFlight || typeof options.fetchMissingEvents !== 'function') return
    gapRecoveryInFlight = true
    const capturedEpoch = workspaceEpoch
    const capturedGen = sessionGeneration
    try {
      const missing = await options.fetchMissingEvents(id, lastSeq.value)
      if (disposed || capturedEpoch !== workspaceEpoch || capturedGen !== sessionGeneration || sessionId.value !== id) {
        return
      }
      for (const item of missing) {
        if (item.seq !== null && item.seq > lastSeq.value && !pendingEventsBySeq.has(item.seq)) {
          pendingEventsBySeq.set(item.seq, item)
        }
      }
      drainBufferedEvents()
    } catch {
      // Gap recovery will be retried on the next event or refresh.
    } finally {
      if (capturedEpoch === workspaceEpoch && capturedGen === sessionGeneration) {
        gapRecoveryInFlight = false
      }
    }
  }

  function handleSseEvent(event: ChatSseEvent, eventEpoch = workspaceEpoch): void {
    if (disposed || eventEpoch !== workspaceEpoch) {
      return
    }
    if (event.type !== 'hidden' && event.type !== 'reset' && event.seq !== null) {
      if (event.seq <= lastSeq.value) {
        return
      }
      if (event.seq > lastSeq.value + 1) {
        if (!pendingEventsBySeq.has(event.seq)) {
          pendingEventsBySeq.set(event.seq, event)
        }
        void requestGapRecovery()
        return
      }
    }
    applySseEvent(event)
    drainBufferedEvents()
  }

  function applySseEvent(event: ChatSseEvent): void {
    if (event.type !== 'hidden' && event.type !== 'reset' && event.seq !== null && event.seq <= lastSeq.value) {
      return
    }
    if (event.seq !== null && event.seq > lastSeq.value) {
      lastSeq.value = event.seq
    }

    const eventRunId = typeof event.data.run_id === 'string' && event.data.run_id !== ''
      ? event.data.run_id
      : activeRunId.value

    if (eventRunId && !activeRunId.value) {
      activeRunId.value = eventRunId
    }

    switch (event.type) {
      case 'assistant.delta': {
        const chunk = typeof event.data.text === 'string' ? event.data.text : ''
        if (chunk === '') {
          return
        }
        const tail = liveFragments.value[liveFragments.value.length - 1]
        if (tail && tail.run_id === eventRunId && !tail.interrupted && !tail.hidden && !tail.finished) {
          const updated: ChatLiveFragment = {
            ...tail,
            text: tail.text + chunk,
            seqs: event.seq !== null ? [...tail.seqs, event.seq] : tail.seqs,
          }
          liveFragments.value = [
            ...liveFragments.value.slice(0, -1),
            updated,
          ]
        } else {
          fragmentCounter += 1
          liveFragments.value = [
            ...liveFragments.value,
            {
              id: `frag-${fragmentCounter}`,
              run_id: eventRunId ?? null,
              text: chunk,
              seqs: event.seq !== null ? [event.seq] : [],
              interrupted: false,
              hidden: false,
              finished: false,
            },
          ]
        }
        return
      }

      case 'assistant.interrupted': {
        const cause = event.data.reason === 'provider_unavailable' ? { reason: 'provider_unavailable' as const } : {}
        if (eventRunId) {
          interruptedByRun.value = { ...interruptedByRun.value, [eventRunId]: true }
        }
        let markedExisting = false
        liveFragments.value = liveFragments.value.map((frag, idx) => {
          if (idx === liveFragments.value.length - 1 && frag.run_id === eventRunId && !frag.hidden) {
            markedExisting = true
            return { ...frag, ...cause, interrupted: true }
          }
          return frag
        })
        if (!markedExisting) {
          fragmentCounter += 1
          liveFragments.value = [
            ...liveFragments.value,
            {
              id: `frag-int-${fragmentCounter}`,
              run_id: eventRunId ?? null,
              text: '',
              seqs: event.seq !== null ? [event.seq] : [],
              interrupted: true,
              ...cause,
              hidden: false,
              finished: false,
            },
          ]
        }
        return
      }

      case 'tool.requested': {
        const callId = typeof event.data.call_id === 'string' ? event.data.call_id : ''
        const toolName = typeof event.data.tool === 'string' ? event.data.tool : ''
        if (callId !== '' && !toolCalls.value.some((tc) => tc.call_id === callId && tc.run_id === eventRunId)) {
          toolCalls.value = [
            ...toolCalls.value,
            {
              call_id: callId,
              run_id: eventRunId ?? '',
              step_id: toolCalls.value.length + 1,
              tool: toolName,
              tool_version: '1',
              state: 'requested',
              resource_id: null,
              proposal_id: null,
              command_id: null,
              receipt_id: null,
            },
          ]
        }
        return
      }

      case 'approval.required': {
        const callId = typeof event.data.call_id === 'string' ? event.data.call_id : ''
        const proposalId = typeof event.data.proposal_id === 'string' ? event.data.proposal_id : ''
        if (eventRunId) {
          approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [eventRunId]: true }
          activeRunId.value = eventRunId
        }
        toolCalls.value = toolCalls.value.map((tc) => (
          tc.call_id === callId && tc.run_id === eventRunId && !('hidden' in tc && tc.hidden === true)
            ? { ...tc, state: 'awaiting_approval', proposal_id: proposalId || tc.proposal_id }
            : tc
        ))
        if (proposalId !== '' && autoLoadProposals) {
          void fetchProposalSafe(proposalId)
        }
        return
      }

      case 'tool.committed': {
        const callId = typeof event.data.call_id === 'string' ? event.data.call_id : ''
        const proposalId = typeof event.data.proposal_id === 'string' ? event.data.proposal_id : null
        const commandId = typeof event.data.command_id === 'string' ? event.data.command_id : null
        const receiptId = typeof event.data.receipt_id === 'string' ? event.data.receipt_id : null
        if (!receiptId) return
        if (proposalId) dropPendingCard(proposalId)
        if (eventRunId) {
          approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [eventRunId]: false }
          ownerCommittedByRun.value = { ...ownerCommittedByRun.value, [eventRunId]: true }
        }
        toolCalls.value = toolCalls.value.map((tc) => (
          tc.call_id === callId && tc.run_id === eventRunId && !('hidden' in tc && tc.hidden === true)
            ? {
              ...tc,
              state: 'committed',
              proposal_id: proposalId ?? tc.proposal_id,
              command_id: commandId ?? tc.command_id,
              receipt_id: receiptId ?? tc.receipt_id,
            }
            : tc
        ))
        if (proposalId && autoLoadProposals) {
          void fetchProposalSafe(proposalId, receiptId)
        }
        return
      }

      case 'tool.verified': {
        const callId = typeof event.data.call_id === 'string' ? event.data.call_id : ''
        const proposalId = typeof event.data.proposal_id === 'string' ? event.data.proposal_id : null
        const commandId = typeof event.data.command_id === 'string' ? event.data.command_id : null
        const receiptId = typeof event.data.receipt_id === 'string' ? event.data.receipt_id : null
        const verification = (event.data.verification ?? {}) as Record<string, unknown>
        const nestedResult = (verification.result ?? verification) as Record<string, unknown>
        const outcome = typeof nestedResult.outcome === 'string' ? nestedResult.outcome : null
        if (!receiptId || (nestedResult.mode && nestedResult.mode !== 'at_commit')
          || (nestedResult.receipt_id && nestedResult.receipt_id !== receiptId)) return
        if (proposalId) dropPendingCard(proposalId)
        const verified = outcome === 'passed' && verification.ok === true
        if (eventRunId) {
          approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [eventRunId]: false }
          ownerCommittedByRun.value = { ...ownerCommittedByRun.value, [eventRunId]: true }
          verifiedOutcomeByRun.value = { ...verifiedOutcomeByRun.value, [eventRunId]: outcome }
          if (verified) {
            verifiedByRun.value = { ...verifiedByRun.value, [eventRunId]: true }
          } else if (outcome !== 'passed') {
            verificationFailedByRun.value = { ...verificationFailedByRun.value, [eventRunId]: true }
          }
        }
        toolCalls.value = toolCalls.value.map((tc) => (
          tc.call_id === callId && tc.run_id === eventRunId && !('hidden' in tc && tc.hidden === true)
            ? {
              ...tc,
              state: verified ? 'verified' : 'committed',
              proposal_id: proposalId ?? tc.proposal_id,
              command_id: commandId ?? tc.command_id,
              receipt_id: receiptId ?? tc.receipt_id,
              receipt_verified: verified,
              receipt_verification_failed: !verified,
            }
            : tc
        ))
        if (proposalId && autoLoadProposals) {
          void fetchProposalSafe(proposalId, receiptId)
        }
        return
      }

      case 'run.finished': {
        const state = typeof event.data.state === 'string' ? event.data.state : 'completed'
        if (eventRunId) {
          if (state === 'rejected') {
            approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [eventRunId]: false }
          }
          runs.value = runs.value.map((r) => (
            r.run_id === eventRunId ? { ...r, state } : r
          ))
        }
        liveFragments.value = liveFragments.value.map((frag) => (
          frag.run_id === eventRunId ? { ...frag, finished: true } : frag
        ))
        if (sessionId.value) {
          void refreshSession(sessionId.value).catch(() => undefined)
        }
        return
      }

      case 'hidden': {
        options.onAccessInvalidated?.()
        hasHiddenContent.value = true
        proposalEpoch += 1
        recoveryAttempts.clear()
        proposalsById.value = {}
        toolCalls.value = []
        selection.value = null
        ownerCommittedByRun.value = {}
        verifiedByRun.value = {}
        verificationFailedByRun.value = {}
        approvalWaitingByRun.value = {}
        const targetSeq = event.seq
        let collapsedAny = false
        liveFragments.value = liveFragments.value.map((frag) => {
          if (targetSeq !== null && frag.seqs.includes(targetSeq)) {
            collapsedAny = true
            return { ...frag, text: '', hidden: true }
          }
          return frag
        })
        if (!collapsedAny) {
          // If hidden frame arrived without a specific cursor match, mark redacted & collapse non-hidden live fragments.
          liveFragments.value = liveFragments.value.map((frag) => ({
            ...frag,
            text: '',
            hidden: true,
          }))
        }
        if (sessionId.value) {
          void refreshSession(sessionId.value).catch(() => undefined)
        }
        return
      }

      case 'reset': {
        resetCount.value += 1
        return
      }
    }
  }

  function disconnectStream(): void {
    streamGeneration += 1
    subscription?.close()
    subscription = null
    streamConnected.value = false
  }

  function connectStream(targetSessionId?: string, startCursor?: number): void {
    if (disposed) return
    const id = targetSessionId ?? sessionId.value
    if (!id || id !== sessionId.value) {
      return
    }
    disconnectStream()

    const generation = streamGeneration
    const subscribe = (cursor: number, recoveredCursor?: number): void => {
      let needsSnapshot = false
      if (!('connectChatEvents' in client)) return
      subscription = client.connectChatEvents(id, {
        cursor,
        snapshotCursor: () => lastSeq.value,
        baseReconnectDelayMs: options.baseReconnectDelayMs,
        maxReconnectAttempts: options.maxReconnectAttempts,
        onOpen: async () => {
          if (generation !== streamGeneration) return
          if (needsSnapshot) {
            await refreshSession(id, { generation })
          }
          needsSnapshot = true
          if (generation === streamGeneration) {
            streamConnected.value = true
          }
        },
        onEvent: (event) => {
          if (generation === streamGeneration) handleSseEvent(event)
        },
        onReset: async () => {
          if (generation !== streamGeneration) return
          streamConnected.value = false
          try {
            const refreshed = await refreshSession(id, { generation, resetCursor: true })
            if (generation !== streamGeneration) {
              return
            }
            if (refreshed.last_seq === recoveredCursor) {
              error.value = new OfficeWorkspaceApiError('Chat cursor could not be restored.', 410, 'cursor_expired', false, 'fail')
              return
            }
            subscribe(refreshed.last_seq, refreshed.last_seq)
          } catch {
            // refreshSession records the failure for the panel.
          }
        },
        onClose: () => {
          if (generation !== streamGeneration) return
          needsSnapshot = true
          if (generation === streamGeneration) {
            streamConnected.value = false
          }
          void refreshSession(id, { generation }).catch(() => undefined)
        },
        onError: (apiError) => {
          if (generation !== streamGeneration) return
          needsSnapshot = true
          streamConnected.value = false
          error.value = apiError
          if ([401, 403, 404, 410].includes(apiError.status)) {
            clearSessionContent()
          } else if (apiError.retryable) {
            void refreshSession(id, { generation, preserveErrorOnStart: true }).catch(() => undefined)
          }
        },
      })
    }
    subscribe(startCursor ?? lastSeq.value)
  }

  function beginSessionChange(id: string | null): void {
    clearSessionContent(false)
    error.value = null
    sessionId.value = id
  }

  function clearSessionContent(revoked = true): void {
    disconnectStream()
    if (revoked) {
      forgetWorkspace()
      sessionId.value = null
      options.onAccessInvalidated?.()
    }
    pendingEventsBySeq.clear()
    gapRecoveryInFlight = false
    opening = null
    pendingClientRequestId = null
    loadingOlder.value = false
    nextBefore.value = null
    rules.value = []
    summary.value = null
    selectedProvider.value = null
    selectedModel.value = null
    recipient.value = null
    consentedRecipient.value = null
    if (recoveryTimer !== null) clearTimeout(recoveryTimer)
    recoveryTimer = null
    recoveryAttempts.clear()
    sessionGeneration += 1
    options.onSessionChange?.()
    snapshotTicket += 1
    proposalTickets.clear()
    provider.value = null
    lastSeq.value = 0
    lastDecisionWon.value = null
    hasHiddenContent.value = revoked
    sending.value = false
    loading.value = false
    submittingProposalIds.value = []
    cancellingRunIds.value = {}
    retryingRunIds.value = {}
    proposalEpoch += 1
    session.value = null
    activeRunId.value = null
    messages.value = []
    runs.value = []
    liveFragments.value = []
    toolCalls.value = []
    proposalsById.value = {}
    selection.value = null
    approvalWaitingByRun.value = {}
    ownerCommittedByRun.value = {}
    verifiedByRun.value = {}
    verifiedOutcomeByRun.value = {}
    verificationFailedByRun.value = {}
    interruptedByRun.value = {}
  }

  async function sendMessage(content: string, customSelection?: ChatEditorSelection | null, customMessageId?: string): Promise<string> {
    const trimmed = content.trim()
    if (trimmed === '') {
      throw new OfficeWorkspaceApiError('Message cannot be empty.', 400, 'invalid_input', false, 'fail')
    }
    assertProviderReady()

    const generation = sessionGeneration
    sending.value = true
    error.value = null
    try {
      const id = await ensureSession()
      if (disposed || generation !== sessionGeneration) throw new Error('Chat session is no longer active.')
      assertProviderReady()
      const msgId = customMessageId ?? generateMessageId()
      const activeSelection = normalizeChatSelection(customSelection !== undefined ? customSelection : selection.value)
      const scope = new Set(resourceIds.value)
      if (activeSelection) {
        scope.add(activeSelection.resource_id)
      }
      const scopeList = Array.from(scope)

      if (!('postChatMessage' in client)) throw new Error('Streaming chat unavailable.')
      const result = await client.postChatMessage(id, {
        messageId: msgId,
        content,
        resourceIds: scopeList,
        selection: activeSelection,
      })

      if (disposed || generation !== sessionGeneration) return result.run_id
      activeRunId.value = result.run_id
      approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [result.run_id]: false }
      ownerCommittedByRun.value = { ...ownerCommittedByRun.value, [result.run_id]: false }
      verifiedByRun.value = { ...verifiedByRun.value, [result.run_id]: false }
      verificationFailedByRun.value = { ...verificationFailedByRun.value, [result.run_id]: false }
      interruptedByRun.value = { ...interruptedByRun.value, [result.run_id]: false }

      if (!messages.value.some((m) => m.message_id === msgId)) {
        messages.value = [
          ...messages.value,
          {
            message_id: msgId,
            role: 'user',
            run_id: result.run_id,
            content,
            ...(activeSelection ? { selection: activeSelection } : {}),
          },
        ]
      }

      if (!subscription || subscription.closed) {
        connectStream(id, lastSeq.value)
      }

      return result.run_id
    } catch (err) {
      const normalized = normalizeError(err)
      if (generation === sessionGeneration) {
        if (normalized.code === 'consent_required') {
          consentedRecipient.value = null
        }
        error.value = normalized
      }
      throw normalized
    } finally {
      if (generation === sessionGeneration) sending.value = false
    }
  }

  async function decideProposal(proposalId: string, digest: string, approved: boolean, commandId?: string): Promise<ProposalDecisionResult> {
    if (typeof client.decideProposal !== 'function') {
      throw new OfficeWorkspaceApiError('Proposal decision client method is unavailable.', 500, 'temporarily_unavailable', false, 'fail')
    }
    if (!submittingProposalIds.value.includes(proposalId)) {
      submittingProposalIds.value = [...submittingProposalIds.value, proposalId]
    }
    error.value = null
    const generation = sessionGeneration
    try {
      const assigned = proposalsById.value[proposalId]?.execution.command_id
      const res = await client.decideProposal(proposalId, { digest, approved, commandId: commandId ?? assigned ?? undefined })
      if (disposed || generation !== sessionGeneration || (hasHiddenContent.value && !proposalsById.value[proposalId])) return res
      proposalTickets.set(proposalId, (proposalTickets.get(proposalId) ?? 0) + 1)
      const receipt = knownReceipt(proposalId)
      if (receipt && receipt !== res.proposal.execution.receipt_id) return res
      if (res.proposal.approval.decision === 'approved' && !receipt) recoverReceipt(proposalId)
      lastDecisionWon.value = res.won
      proposalsById.value = {
        ...proposalsById.value,
        [proposalId]: res.proposal,
      }
      const rid = res.proposal.run?.run_id ?? activeRunId.value
      if (rid) {
        approvalWaitingByRun.value = { ...approvalWaitingByRun.value, [rid]: false }
        if (res.proposal.execution.owner_status === 'committed' && res.proposal.execution.receipt_id) {
          ownerCommittedByRun.value = { ...ownerCommittedByRun.value, [rid]: true }
        }
        if (res.proposal.verification.status === 'passed' && res.proposal.verification.mode === 'at_commit' && res.proposal.execution.receipt_id) {
          verifiedByRun.value = { ...verifiedByRun.value, [rid]: true }
        }
      }
      return res
    } catch (err) {
      if (generation === sessionGeneration) error.value = normalizeError(err)
      throw normalizeError(err)
    } finally {
      if (generation === sessionGeneration) submittingProposalIds.value = submittingProposalIds.value.filter((id) => id !== proposalId)
    }
  }

  const activeRun = computed<ChatRunSummary | null>(() => {
    if (!activeRunId.value) {
      return runs.value[runs.value.length - 1] ?? null
    }
    return runs.value.find((r) => r.run_id === activeRunId.value) ?? null
  })

  const currentInterrupted = computed<boolean>(() => {
    const rid = activeRunId.value
    if (rid && interruptedByRun.value[rid]) {
      return true
    }
    return liveFragments.value.some((f) => (!rid || f.run_id === rid) && f.interrupted && !f.hidden)
  })

  const currentWaitingApproval = computed<boolean>(() => {
    const rid = activeRunId.value
    if (rid && approvalWaitingByRun.value[rid]) {
      return true
    }
    return Object.values(proposalsById.value).some(
      (p) => (!rid || p.run?.run_id === rid) && p.approval.mode === 'human' && p.approval.decision === 'pending',
    )
  })

  const currentOwnerCommitted = computed<boolean>(() => {
    const rid = activeRunId.value
    if (rid && ownerCommittedByRun.value[rid]) {
      return true
    }
    return toolCalls.value.some(
      (tc) => !('hidden' in tc && tc.hidden === true) && (!rid || tc.run_id === rid) && tc.receipt_id !== null,
    )
  })

  const currentVerified = computed<boolean>(() => {
    const rid = activeRunId.value
    if (rid && verifiedByRun.value[rid]) {
      return true
    }
    return toolCalls.value.some(
      (tc) => (!rid || tc.run_id === rid) && verifiedReceipt(tc),
    )
  })

  const currentVerificationFailed = computed<boolean>(() => {
    const rid = activeRunId.value
    return rid ? Boolean(verificationFailedByRun.value[rid]) && !currentVerified.value : false
  })

  const activeProposals = computed<ProposalDetails[]>(() => {
    const rid = activeRunId.value
    return Object.values(proposalsById.value).filter(
      (p) => !rid || !p.run?.run_id || p.run.run_id === rid,
    )
  })

  if (options.initialSession) {
    applySessionSnapshot(options.initialSession)
  }

  if (getCurrentInstance()) {
    const restoreVisibleSession = () => {
      if (!document.hidden && sessionId.value && !disposed) {
        void refreshSession().catch(() => undefined)
      }
    }
    onMounted(() => {
      document.addEventListener('visibilitychange', restoreVisibleSession)
      window.addEventListener('focus', restoreVisibleSession)
    })
    onBeforeUnmount(() => {
      document.removeEventListener('visibilitychange', restoreVisibleSession)
      window.removeEventListener('focus', restoreVisibleSession)
      if (recoveryTimer !== null) clearTimeout(recoveryTimer)
      disposed = true
      disconnectStream()
    })
  }

  const sessions = ref<ChatSessionSummary[]>([])
  const sessionsNextCursor = ref<string | null>(null)
  const loadingSessions = ref(false)
  const cancellingRunIds = ref<Record<string, boolean>>({})
  const retryingRunIds = ref<Record<string, boolean>>({})

  const cancelling = computed(() => Object.values(cancellingRunIds.value).some(Boolean))
  const retrying = computed(() => Object.values(retryingRunIds.value).some(Boolean))

  const canCancelActiveRun = computed(() => {
    const run = activeRun.value
    if (!run) {
      return false
    }
    return !['completed', 'rejected', 'cancelled', 'failed', 'cancelling'].includes(run.state)
  })

  const canRetryLatestRun = computed(() => {
    const run = activeRun.value
    if (!run) {
      return false
    }
    return ['rejected', 'failed', 'cancelled'].includes(run.state)
  })

  async function loadSessions(loadOptions?: { cursor?: string | null; limit?: number; append?: boolean; state?: 'active' | 'archived' | null }): Promise<ChatSessionListResult> {
    if (!client.listChatSessions) {
      return { sessions: sessions.value, next_cursor: sessionsNextCursor.value }
    }
    if (!syncChannel) setupSyncChannel()
    const ticket = ++listTicket
    loadingSessions.value = true
    error.value = null
    try {
      const result = await client.listChatSessions({
        cursor: loadOptions?.cursor ?? null,
        limit: loadOptions?.limit,
        ...(resourceIds.value[0] ? { resourceId: resourceIds.value[0] } : {}),
        ...(loadOptions?.state !== undefined
          ? { state: loadOptions.state }
          : showArchived.value
            ? { state: 'archived' as const }
            : ('postDocumentTurn' in client ? { state: 'active' as const } : {})),
      })
      if (disposed || ticket !== listTicket) return { sessions: [], next_cursor: null }
      sessions.value = loadOptions?.append ? [...sessions.value, ...result.sessions] : result.sessions
      sessionsNextCursor.value = result.next_cursor
      return result
    } catch (caught) {
      const problem = normalizeError(caught)
      if (ticket === listTicket) {
        if ([401, 403, 404, 410].includes(problem.status)) clearSessionContent()
        error.value = problem
      }
      throw problem
    } finally {
      if (ticket === listTicket) loadingSessions.value = false
    }
  }

  function startNewDraftThread(): void {
    pendingClientRequestId = null
    beginSessionChange(null)
    rules.value = []
    summary.value = null
    nextBefore.value = null
  }

  async function renameSession(targetSessionId: string, title: string): Promise<void> {
    if (!client.updateChatSession) return
    const generation = sessionGeneration
    const updated = await client.updateChatSession(targetSessionId, { title })
    if (generation !== sessionGeneration || disposed) return
    sessions.value = sessions.value.map((s) => (s.session_id === targetSessionId ? { ...s, title: updated.title ?? title } : s))
    if (session.value?.session_id === targetSessionId) {
      session.value = { ...session.value, title: updated.title ?? title }
    }
    broadcastSync('threads_updated', targetSessionId)
  }

  async function unarchiveSession(targetSessionId?: string): Promise<void> {
    const sid = targetSessionId ?? sessionId.value
    if (!sid || !client.unarchiveChatSession) return
    const generation = sessionGeneration
    await client.unarchiveChatSession(sid)
    if (generation !== sessionGeneration || disposed) return
    sessions.value = sessions.value.map((s) => (s.session_id === sid ? { ...s, state: 'active' } : s))
    if (session.value?.session_id === sid) {
      session.value = { ...session.value, state: 'active' }
    }
    broadcastSync('threads_updated', sid)
  }

  async function deleteSession(targetSessionId?: string): Promise<void> {
    const sid = targetSessionId ?? sessionId.value
    if (!sid || !client.deleteChatSession) return
    const generation = sessionGeneration
    await client.deleteChatSession(sid)
    if (generation !== sessionGeneration || disposed) return
    sessions.value = sessions.value.filter((s) => s.session_id !== sid)
    if (draftsByThread.value[sid] !== undefined) {
      const copy = { ...draftsByThread.value }
      delete copy[sid]
      draftsByThread.value = copy
    }
    if (sessionId.value === sid) {
      startNewDraftThread()
    }
    broadcastSync('threads_updated', sid)
  }

  async function loadOlderMessages(): Promise<void> {
    const sid = sessionId.value
    const before = nextBefore.value
    if (!sid || !before || loadingOlder.value) return
    const generation = sessionGeneration
    loadingOlder.value = true
    try {
      const older = await client.getChatSession(sid, { before })
      if (sessionGeneration !== generation || older.session_id !== sid) return
      const existingIds = new Set(messages.value.map((m) => m.message_id))
      const prepended = older.messages.filter((m) => !existingIds.has(m.message_id))
      messages.value = [...prepended, ...messages.value]
      nextBefore.value = older.next_before ?? null
    } finally {
      if (generation === sessionGeneration) loadingOlder.value = false
    }
  }

  async function addRule(body: string, pinned = true): Promise<ChatRule | null> {
    const sid = await ensureSession()
    if (sid !== sessionId.value || !client.addChatRule) return null
    const generation = sessionGeneration
    const rule = await client.addChatRule(sid, body, pinned)
    if (generation !== sessionGeneration || disposed) return null
    rules.value = [...rules.value, rule]
    broadcastSync('messages_updated', sid)
    return rule
  }

  async function updateRule(ruleId: string, patch: { body?: string; pinned?: boolean }): Promise<void> {
    const sid = sessionId.value
    if (!sid || !client.updateChatRule) return
    const generation = sessionGeneration
    const updated = await client.updateChatRule(sid, ruleId, patch)
    if (generation !== sessionGeneration || disposed) return
    rules.value = rules.value.map((r) => (r.rule_id === ruleId ? updated : r))
    broadcastSync('messages_updated', sid)
  }

  async function deleteRule(ruleId: string): Promise<void> {
    const sid = sessionId.value
    if (!sid || !client.deleteChatRule) return
    const generation = sessionGeneration
    await client.deleteChatRule(sid, ruleId)
    if (generation !== sessionGeneration || disposed) return
    rules.value = rules.value.filter((r) => r.rule_id !== ruleId)
    broadcastSync('messages_updated', sid)
  }

  async function confirmProposalLink(
    messageId: string,
    input: { applied_revision_id: string; applied_block_id?: string | null; command_id?: string | null },
  ): Promise<void> {
    const sid = sessionId.value
    if (!sid || !client.confirmChatProposal) return
    const generation = sessionGeneration
    await client.confirmChatProposal(sid, messageId, input)
    if (generation !== sessionGeneration || disposed) return
    messages.value = messages.value.map((m) => {
      if (m.message_id !== messageId || m.hidden) return m
      return {
        ...m,
        applied_revision_id: input.applied_revision_id,
        applied_block_id: input.applied_block_id ?? null,
        proposal: m.proposal
          ? { ...m.proposal, status: 'applied', applied_revision_id: input.applied_revision_id, applied_block_id: input.applied_block_id ?? null }
          : m.proposal,
      }
    })
    broadcastSync('messages_updated', sid)
  }

  async function rejectProposalLink(messageId: string): Promise<void> {
    const sid = sessionId.value
    if (!sid || !client.rejectChatProposal) return
    const generation = sessionGeneration
    await client.rejectChatProposal(sid, messageId)
    if (generation !== sessionGeneration || disposed) return
    messages.value = messages.value.map((m) => {
      if (m.message_id !== messageId || m.hidden) return m
      return {
        ...m,
        proposal: m.proposal ? { ...m.proposal, status: 'rejected' } : m.proposal,
      }
    })
    broadcastSync('messages_updated', sid)
  }

  function selectedOption() {
    return providers.value.find(p => p.id === selectedProvider.value && p.model === selectedModel.value)
  }

  function syncRecipient() {
    if (!catalogLoaded || !selectedProvider.value) return
    const option = selectedOption()
    recipient.value = option?.recipient ?? null
    if (!option?.available || recipient.value !== consentedRecipient.value) consentedRecipient.value = null
  }

  function assertProviderReady() {
    if (catalogLoaded && selectedProvider.value) {
      const option = selectedOption()
      if (!option?.available || (option.external && !option.recipient))
        throw new OfficeWorkspaceApiError('Provider unavailable.', 412, 'precondition_failed', false, 'stop')
    }
    if (requiresReconsent.value)
      throw new OfficeWorkspaceApiError('Recipient consent required.', 412, 'precondition_failed', false, 'stop')
  }

  // Only the writer announces host-confirmed changes. Passive refreshes never rebroadcast.
  async function refreshAfterMutation(sid: string): Promise<void> {
    if (disposed || sid !== sessionId.value) return
    broadcastSync('messages_updated', sid)
    await refreshSession(sid)
  }

  async function loadProviders(): Promise<ChatProviderOption[]> {
    if (!client.listChatProviders) return providers.value
    const ticket = ++providerTicket
    const result = await client.listChatProviders()
    if (ticket !== providerTicket || disposed) return []
    providers.value = result.providers
    catalogLoaded = true
    syncRecipient()
    return result.providers
  }

  async function selectProvider(
    providerId: string,
    model: string,
    targetRecipient: string | null,
    consented = false,
  ): Promise<void> {
    const generation = sessionGeneration
    const option = providers.value.find(p => p.id === providerId && p.model === model)
    if (catalogLoaded && (!option?.available || (option.external && !option.recipient) || (option.recipient ?? null) !== targetRecipient))
      throw new Error('Provider unavailable.')
    const ticket = ++selectionTicket
    if (sessionId.value && client.updateChatSession) {
      await client.updateChatSession(sessionId.value, {
        provider: providerId,
        model,
        recipient: targetRecipient,
        consentedRecipient: consented && targetRecipient ? targetRecipient : null,
      })
    }
    if (generation !== sessionGeneration || disposed || ticket !== selectionTicket) return
    selectedProvider.value = providerId
    selectedModel.value = model
    recipient.value = targetRecipient
    consentedRecipient.value = consented ? targetRecipient : null
  }

  function forgetWorkspace(): void {
    workspaceEpoch++
    listTicket++
    providerTicket++
    syncChannel?.close()
    syncChannel = null
    loadingSessions.value = false
    showArchived.value = false
    providers.value = []
    catalogLoaded = false
    sessions.value = []
    sessionsNextCursor.value = null
    rules.value = []
    summary.value = null
    nextBefore.value = null
    draftsByThread.value = {}
    selection.value = null
    consentedRecipient.value = null
  }

  function resetAll(): void {
    forgetWorkspace()
    beginSessionChange(null)
  }

  async function postDocumentTurn(input: DocumentTurn): Promise<VisibleChatMessage | null> {
    if (!('postDocumentTurn' in client) || sending.value || requiresReconsent.value) return null
    const generation = sessionGeneration
    sending.value = true
    try {
      const sid = await ensureSession()
      if (generation !== sessionGeneration || input.signal?.aborted || disposed) return null
      assertProviderReady()
      const result = await client.postDocumentTurn(sid, input)
      if (generation !== sessionGeneration || input.signal?.aborted || disposed) return null
      if (result.session_id !== sid || result.user_message_id !== input.messageId || result.assistant?.role !== 'assistant')
        throw new Error('Unexpected chat receipt.')
      snapshotTicket++
      loading.value = false
      const incoming: VisibleChatMessage[] = [
        { message_id: input.messageId, role: 'user', run_id: null, content: input.content },
        result.assistant,
      ]
      const ids = new Set(messages.value.map(m => m.message_id))
      messages.value = [...messages.value, ...incoming.filter(m => !ids.has(m.message_id))]
      broadcastSync('threads_updated', sid)
      return result.assistant
    } catch (caught) {
      if (generation !== sessionGeneration || input.signal?.aborted || disposed) return null
      const problem = normalizeError(caught)
      if ([401, 403, 404, 410].includes(problem.status)) clearSessionContent()
      error.value = problem
      throw caught
    } finally {
      if (generation === sessionGeneration) sending.value = false
    }
  }

  async function switchSession(targetSessionId: string, connect = true): Promise<ChatSessionDetails> {
    if (!targetSessionId) {
      throw new Error('Target session ID is required.')
    }
    beginSessionChange(targetSessionId)
    const generation = sessionGeneration
    const details = await refreshSession(targetSessionId)
    if (connect && generation === sessionGeneration) connectStream(targetSessionId)
    return details
  }

  async function openNewSession(): Promise<ChatSessionDetails> {
    beginSessionChange(null)
    const generation = sessionGeneration
    const created = await client.createChatSession()
    if (disposed || generation !== sessionGeneration) return created
    applySessionSnapshot(created)
    if (!sessions.value.some((s) => s.session_id === created.session_id)) {
      sessions.value = [{ session_id: created.session_id, state: created.state, last_seq: created.last_seq }, ...sessions.value]
    }
    connectStream(created.session_id)
    return created
  }

  async function archiveSession(targetSessionId?: string): Promise<void> {
    const sid = targetSessionId ?? sessionId.value
    if (!sid || !client.archiveChatSession) {
      return
    }
    const generation = sessionGeneration
    error.value = null
    try {
      await client.archiveChatSession(sid)
      if (generation !== sessionGeneration) return
      broadcastSync('threads_updated', sid)
      sessions.value = sessions.value.map((s) => (s.session_id === sid ? { ...s, state: 'archived' } : s))
      if (session.value?.session_id === sid) {
        session.value = { ...session.value, state: 'archived' }
      }
    } catch (caught) {
      if (generation !== sessionGeneration) throw caught
      error.value = caught instanceof OfficeWorkspaceApiError
        ? caught
        : new OfficeWorkspaceApiError(caught instanceof Error ? caught.message : String(caught), 500, 'unknown', false, 'stop')
      throw caught
    }
  }

  async function cancelRun(targetRunId?: string): Promise<CancelChatRunResult | null> {
    const sid = sessionId.value
    const rid = targetRunId ?? activeRunId.value
    if (!sid || !rid || !client.cancelChatRun) {
      return null
    }
    cancellingRunIds.value = { ...cancellingRunIds.value, [rid]: true }
    const generation = sessionGeneration
    error.value = null
    try {
      const result = await client.cancelChatRun(sid, rid)
      if (generation !== sessionGeneration) return result
      runs.value = runs.value.map((r) => (r.run_id === rid ? { ...r, state: result.state } : r))
      return result
    } catch (caught) {
      if (generation !== sessionGeneration) throw caught
      error.value = caught instanceof OfficeWorkspaceApiError
        ? caught
        : new OfficeWorkspaceApiError(caught instanceof Error ? caught.message : String(caught), 500, 'unknown', false, 'stop')
      throw caught
    } finally {
      if (generation === sessionGeneration) cancellingRunIds.value = { ...cancellingRunIds.value, [rid]: false }
    }
  }

  async function retryRun(targetRunId?: string): Promise<RetryChatRunResult | null> {
    const sid = sessionId.value
    const rid = targetRunId ?? activeRunId.value
    if (!sid || !rid || !client.retryChatRun) {
      return null
    }
    retryingRunIds.value = { ...retryingRunIds.value, [rid]: true }
    const generation = sessionGeneration
    error.value = null
    try {
      const result = await client.retryChatRun(sid, rid)
      if (generation !== sessionGeneration) return result
      activeRunId.value = result.run_id
      await refreshSession(sid)
      if (generation === sessionGeneration) connectStream(sid)
      return result
    } catch (caught) {
      if (generation !== sessionGeneration) throw caught
      error.value = caught instanceof OfficeWorkspaceApiError
        ? caught
        : new OfficeWorkspaceApiError(caught instanceof Error ? caught.message : String(caught), 500, 'unknown', false, 'stop')
      throw caught
    } finally {
      if (generation === sessionGeneration) retryingRunIds.value = { ...retryingRunIds.value, [rid]: false }
    }
  }

  return {
    session,
    sessionId,
    sessions,
    sessionsNextCursor,
    loadingSessions,
    activeRunId,
    activeRun,
    messages,
    liveFragments,
    runs,
    toolCalls,
    proposalsById,
    activeProposals,
    provider,
    rules,
    summary,
    providers,
    selectedProvider,
    selectedModel,
    draftsByThread,
    showArchived,
    loadingOlder,
    nextBefore,
    hasOlder,
    selection,
    resourceIds,
    lastSeq,
    resetCount,
    hasHiddenContent,
    currentInterrupted,
    currentWaitingApproval,
    currentOwnerCommitted,
    currentVerified,
    currentVerificationFailed,
    canCancelActiveRun,
    canRetryLatestRun,
    loading,
    sending,
    cancelling,
    retrying,
    streamConnected,
    submittingProposalIds,
    error,
    lastDecisionWon,
    workspaceId,
    recipient,
    consentedRecipient,
    requiresReconsent,
    setSelection,
    setResourceIds,
    grantConsent,
    setRecipient,
    setWorkspaceScope,
    ensureSession,
    refreshSession,
    refreshAfterMutation,
    loadSessions,
    startNewDraftThread,
    switchSession,
    openNewSession,
    renameSession,
    archiveSession,
    unarchiveSession,
    deleteSession,
    loadOlderMessages,
    addRule,
    updateRule,
    deleteRule,
    confirmProposalLink,
    rejectProposalLink,
    loadProviders,
    selectProvider,
    resetAll,
    cancelRun,
    retryRun,
    connectStream,
    disconnectStream,
    sendMessage,
    postDocumentTurn,
    decideProposal,
  }
}
