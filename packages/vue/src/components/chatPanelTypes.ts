import type { ChatEditorSelection, ChatHistoryLinkPayload, ChatPanelMessages, ChatSessionDetails, NavigateRefPayload, ResourceCapabilities } from '../api/types'
import type { OfficeChatCompatibleClient } from '../composables/useOfficeChat'

export interface ChatPanelProps {
  client: OfficeChatCompatibleClient
  sessionId?: string | null
  initialSession?: ChatSessionDetails | null
  resourceCapabilities?: ResourceCapabilities | null
  resourceIds?: string[]
  selection?: ChatEditorSelection | null
  autoConnect?: boolean
  autoLoadSessions?: boolean
  baseReconnectDelayMs?: number
  maxReconnectAttempts?: number
  messages?: Partial<ChatPanelMessages>
}

export type ChatPanelEvents = {
  sent: [payload: { runId: string; sessionId: string }]
  decided: [payload: { proposalId: string; approved: boolean; won: boolean }]
  error: [message: string]
  'navigate-ref': [payload: NavigateRefPayload]
  'navigate-history': [payload: ChatHistoryLinkPayload]
}
