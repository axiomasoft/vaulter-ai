export type ResourceWriteMode = 'snapshot' | 'journal' | 'read_only'

export type OfficeResourceType = 'text' | 'sheet' | 'pdf' | 'html' | 'slides' | 'board' | 'mail' | 'cloud' | (string & {})

export interface ResourceCapabilities {
  version: number
  resource_id: string
  resource_type: OfficeResourceType
  write_mode?: ResourceWriteMode | string
  read_only?: boolean
  selectors: string[]
  commands: string[]
  command_permissions?: Record<string, string>
  approval?: string
  unavailable_reason?: string
  operations: string[]
  limits: {
    read_max_rows: number
    read_max_bytes: number
    range_max_cells: number | null
  }
  input_schema?: Record<string, unknown>
}

export interface NavigateRefPayload {
  resource_id: string
  block_id?: string
  sheet_ref?: {
    sheet_id: string
    table_id: string
    row_id?: string
    column_id?: string
    revision_id?: string
    calculated_position?: number
    value_digest?: string
    row_ids?: string[]
    column_ids?: string[]
  }
}

export interface OfficeMarker {
  generation: number
  position: number
}

export interface TextSegmentMark {
  type: string
  attrs?: Record<string, unknown>
}

export interface TextSegment {
  text: string
  marks: TextSegmentMark[]
}

export interface TextReplaceDiff {
  kind: 'text_replace'
  block_id: string
  section_path: string[]
  expected: string
  replacement: string
  start_utf16: number
  before_segments: TextSegment[]
  after_segments: TextSegment[]
}

export interface SheetFormulaInputRow {
  row_id: string
  left: number | null
  right: number | null
  expected_after?: number
  change?: {
    address: string
    before: string | number | boolean | null
    expression: string
    operator: '+' | '-'
    result: number
    protected: boolean
  }
}

export interface SheetFillFormulaDiff {
  kind: 'sheet_fill_formula'
  sheet_id: string
  table_id: string
  scope: string
  row_ids: string[]
  destination_column_id: string
  destination_column_letter: string
  left_column_letter: string
  right_column_letter: string
  formula_template: string
  inputs: SheetFormulaInputRow[]
}

export interface SheetCitationRef {
  kind: 'sheet_ref'
  resource_id: string
  sheet_id: string
  table_id: string
  row_id: string
  column_id: string
  revision_marker: OfficeMarker
  display_value?: string | null
  revision_id?: string
  calculated_position?: number
  value_digest?: string
  comparison?: {
    before_revision_id: string
    before_calculated_position: number
    before_value_digest: string
    row_ids: string[]
    quantity_column_id: string
    quantity: number
    before_price: number
    price: number
    before_total: number
    total: number
    difference: number
  }
}

export interface DocumentBlockCitationRef {
  kind: 'document_block'
  resource_id: string
  block_id: string
  revision_marker?: OfficeMarker | null
}

export type OfficeCitationKind =
  | 'pdf_page'
  | 'html_section'
  | 'slides_slide'
  | 'board_node'
  | 'mail_message'
  | 'cloud_node'

export interface OfficeCitationRef {
  kind: OfficeCitationKind
  resource_id: string
  label?: string | null
  snippet?: string | null
  revision_marker?: OfficeMarker | null
  [key: string]: unknown
}

export type CommentCitation = SheetCitationRef | DocumentBlockCitationRef | OfficeCitationRef

export interface TextCommentDiff {
  kind: 'text_comment'
  block_id: string
  section_path: string[]
  body: string
  parent_id?: string | null
  excerpt?: string | null
  citation?: CommentCitation | null
}

export interface CommandFallbackDiff {
  kind: 'command'
  command: string
  targets: string[]
  summary: string
  [key: string]: unknown
}

export interface TextInsertDiff {
  kind: 'text_insert'
  command?: string
  anchor_block_id: string
  new_block_id?: string | null
  position: string
  block_type: string
  level?: number | null
  text: string
  marks?: string[]
  anchor_excerpt?: string | null
  section_path?: string[]
  summary?: string
}

export interface TextDeleteDiff {
  kind: 'text_delete'
  command?: string
  block_id: string
  section_path?: string[]
  before_segments: TextSegment[]
  summary?: string
}

export interface MailCreateDraftDiff {
  kind: 'mail_create_draft'
  command?: string
  to: string[]
  cc?: string[]
  subject: string
  body: string
  folder_id?: string | null
  send?: boolean
  summary?: string
}

export interface MailDraftReplyDiff {
  kind: 'mail_draft_reply'
  command?: string
  message_id: string
  thread_id?: string | null
  reply_all?: boolean
  resolved_to?: string[]
  resolved_cc?: string[]
  subject?: string | null
  body: string
  send?: boolean
  summary?: string
}

export interface SlidesReplaceTextDiff {
  kind: 'slides_replace_text'
  command?: string
  slide_id: string
  shape_id: string
  expected: string
  replacement: string
  summary?: string
}

export interface SlidesUpdateNotesDiff {
  kind: 'slides_update_notes'
  command?: string
  slide_id: string
  previous_notes?: string | null
  notes: string
  summary?: string
}

export interface SlidesAddSlideDiff {
  kind: 'slides_add_slide'
  command?: string
  title: string
  layout?: string | null
  after_slide_id?: string | null
  notes?: string | null
  summary?: string
}

export interface BoardAddNodeDiff {
  kind: 'board_add_node'
  command?: string
  node_type: string
  label: string
  frame_id?: string | null
  x?: number | null
  y?: number | null
  width?: number | null
  height?: number | null
  summary?: string
}

export interface BoardUpdateNodeDiff {
  kind: 'board_update_node'
  command?: string
  node_id: string
  label?: string | null
  x?: number | null
  y?: number | null
  width?: number | null
  height?: number | null
  summary?: string
}

export interface BoardConnectNodesDiff {
  kind: 'board_connect_nodes'
  command?: string
  from_node_id: string
  to_node_id: string
  label?: string | null
  summary?: string
}

export interface CloudCreateFolderDiff {
  kind: 'cloud_create_folder'
  command?: string
  parent_id: string
  parent_name?: string | null
  name: string
  summary?: string
}

export interface CloudRenameNodeDiff {
  kind: 'cloud_rename_node'
  command?: string
  node_id: string
  node_kind?: 'file' | 'folder' | null
  parent_id?: string | null
  parent_name?: string | null
  previous_name?: string | null
  new_name: string
  summary?: string
}

export type StructuredProposalDiff =
  | MailCreateDraftDiff
  | MailDraftReplyDiff
  | SlidesReplaceTextDiff
  | SlidesUpdateNotesDiff
  | SlidesAddSlideDiff
  | BoardAddNodeDiff
  | BoardUpdateNodeDiff
  | BoardConnectNodesDiff
  | CloudCreateFolderDiff
  | CloudRenameNodeDiff

export type StructuredProposalDiffKind = StructuredProposalDiff['kind']

export const SUPPORTED_PROPOSAL_DIFF_KINDS = [
  'text_replace',
  'text_comment',
  'text_insert',
  'text_delete',
  'sheet_fill_formula',
  'mail_create_draft',
  'mail_draft_reply',
  'slides_replace_text',
  'slides_update_notes',
  'slides_add_slide',
  'board_add_node',
  'board_update_node',
  'board_connect_nodes',
  'cloud_create_folder',
  'cloud_rename_node',
] as const

export type SupportedProposalDiffKind = (typeof SUPPORTED_PROPOSAL_DIFF_KINDS)[number]

const SUPPORTED_DIFF_KIND_SET: ReadonlySet<string> = new Set(SUPPORTED_PROPOSAL_DIFF_KINDS)

export function isSupportedProposalDiff(diff: ProposalDiff | null | undefined): boolean {
  if (diff?.kind === 'cloud_create_folder' || diff?.kind === 'cloud_rename_node') {
    const name = diff.kind === 'cloud_create_folder' ? diff.parent_name : diff.previous_name
    return typeof name === 'string' && name.trim() !== ''
  }
  if (diff?.kind === 'mail_draft_reply') {
    return Array.isArray(diff.resolved_to) && diff.resolved_to.length > 0 && Array.isArray(diff.resolved_cc)
  }
  return diff !== null && diff !== undefined && typeof diff.kind === 'string' && SUPPORTED_DIFF_KIND_SET.has(diff.kind)
}

export type ProposalDiff =
  | TextReplaceDiff
  | TextCommentDiff
  | TextInsertDiff
  | TextDeleteDiff
  | SheetFillFormulaDiff
  | StructuredProposalDiff
  | CommandFallbackDiff

export type HumanStatus = 'pending' | 'approved' | 'rejected' | 'automatic'

export type OwnerStatus = 'not_started' | 'pending_dispatch' | 'running' | 'committed' | 'rejected'

export type VerificationStatus = 'unverified' | 'passed' | 'failed'

export interface ProposalResourceRef {
  resource_id: string
  resource_type: OfficeResourceType
  title: string
}

export interface ProposalApprovalState {
  mode: 'human' | 'automatic' | string
  decision: 'pending' | 'approved' | 'rejected' | string
  human_status: HumanStatus | string
  reviewer: string | null
  decided_at: string | null
  expires_at: string
  expired: boolean
  can_approve: boolean
  can_reject: boolean
}

export interface ProposalExecutionState {
  owner_status: OwnerStatus | string
  command_id: string | null
  owner_key: string | null
  dispatch_state: string | null
  receipt_id: string | null
  marker: OfficeMarker | null
  rejection_reason: string | null
}

export interface ProposalVerificationState {
  status: VerificationStatus | string
  mode: string | null
  outcome: string | null
  marker: OfficeMarker | null
  checks: unknown
}

export interface ProposalRunRef {
  run_id: string
  state: string
  step_id: number
}

export interface ProposalDetails {
  compatibility?: {
    state: 'compatible' | 'projection_pending' | 'conflict' | 'unavailable'
    reason: string | null
    next_action: 'reread' | null
  }
  proposal_id: string
  digest: string
  initiator: string
  tenant_id: string
  project_scope: string
  resource: ProposalResourceRef
  command: string
  base: OfficeMarker
  targets: string[]
  summary: string
  diff: ProposalDiff | null
  approval: ProposalApprovalState
  execution: ProposalExecutionState
  verification: ProposalVerificationState
  run: ProposalRunRef | null
}

export interface ProposalDecisionResult {
  won: boolean
  proposal: ProposalDetails
}

export interface RunReadSnapshot {
  step_id: number
  marker: OfficeMarker | null
  data: Record<string, unknown> | null
}

export interface RunResourceStatus {
  resource_id: string
  visible: boolean
  resource_type?: string
  title?: string
  base?: OfficeMarker | null
  latest_read?: RunReadSnapshot | null
  proposal?: ProposalDetails | null
  execution?: ProposalExecutionState
  verification?: ProposalVerificationState
  status: string
  error?: string | null
  requires_reread: boolean
  can_continue: boolean
  draft_configured?: boolean
}

export interface RunSummaryCounts {
  total_resources: number
  confirmed_count: number
  remaining_count: number
  awaiting_approval_count: number
  conflict_count: number
}

export interface RunStepSummary {
  step_id: number
  operation: string
  resource_id: string | null
  proposal_id: string | null
  command_id: string | null
  receipt_id: string | null
  state: string
  safe_error: string | null
  created_at: string
  updated_at: string
}

export interface RunDetails {
  run_id: string
  tenant_id: string
  project_scope: string
  initiator: string
  channel: string
  profile_revision: string
  state: string
  created_at: string
  updated_at: string
  can_resume: boolean
  summary: RunSummaryCounts
  confirmed_steps: RunResourceStatus[]
  remaining_steps: RunResourceStatus[]
  resources: RunResourceStatus[]
  steps: RunStepSummary[]
}

export interface DecideProposalInput {
  digest: string
  approved: boolean
  commandId?: string
}

export interface ResumeRunOptions {
  argumentsByResource?: Record<string, Record<string, unknown>>
  rereadOnly?: boolean
}

export interface ChatTextBlockSelection {
  kind: 'text_block'
  resource_id: string
  block_id: string
  excerpt?: string | null
  start_utf16?: number | null
  end_utf16?: number | null
}

export interface ChatSheetRangeSelection {
  kind: 'sheet_range'
  resource_id: string
  sheet_id: string
  table_id: string
  row_ids?: string[] | null
  columns?: string[] | null
}

export interface ChatSheetTableSelection {
  kind: 'sheet_table'
  resource_id: string
  sheet_id: string
  table_id?: string | null
  row_ids?: string[] | null
  columns?: string[] | null
}

export type ChatOfficeSelectionKind =
  | 'pdf_page'
  | 'html_section'
  | 'slides_slide'
  | 'board_frame'
  | 'mail_message'
  | 'cloud_node'

export interface ChatOfficeSelection {
  kind: ChatOfficeSelectionKind
  resource_id: string
  excerpt?: string | null
  [key: string]: unknown
}

export type ChatEditorSelection =
  | ChatTextBlockSelection
  | ChatSheetRangeSelection
  | ChatSheetTableSelection
  | ChatOfficeSelection

export interface ChatProviderStatus {
  configured: boolean
  connection: string
  driver: string | null
  model: string | null
  hint: string | null
}

export interface ChatRunSummary {
  run_id: string
  state: string
  channel: string
  created_at: string
  updated_at: string
}

export interface VisibleChatToolCall {
  call_id: string
  run_id: string
  step_id: number
  tool: string
  tool_version: string
  state: string
  resource_id: string | null
  proposal_id: string | null
  command_id: string | null
  receipt_id: string | null
  hidden?: false
  receipt_verified?: boolean
  receipt_verification_failed?: boolean
}

export interface HiddenChatToolCall {
  call_id: string
  run_id: string
  hidden: true
}

export type ChatToolCallSummary = VisibleChatToolCall | HiddenChatToolCall

export interface VisibleChatMessage {
  message_id: string
  role: 'user' | 'assistant' | string
  run_id: string | null
  content: string
  selection?: ChatEditorSelection
  hidden?: false
  proposal?: Record<string, unknown> | null
  applied_revision_id?: string | null
  applied_block_id?: string | null
  usage?: ChatMessageUsage | null
  provider?: string | null
  model?: string | null
}

export interface ChatMessageUsage {
  input_tokens?: number | null
  cached_tokens?: number | null
  output_tokens?: number | null
  unknown_cost?: boolean
}

export interface ChatRule {
  rule_id: string
  body: string
  pinned: boolean
  updated_at?: string | null
}

export interface ChatSummary {
  summary: string
  covered_message_count: number
  updated_at?: string | null
}

export interface ChatProviderOption {
  id: string
  label: string
  model: string
  external: boolean
  recipient?: string | null
  disclosure?: string | null
  available: boolean
}

export interface ChatHistoryLinkPayload {
  revisionId?: string | null
  blockId?: string | null
}

export interface HiddenChatMessage {
  message_id: string
  hidden: true
}

export type ChatMessage = VisibleChatMessage | HiddenChatMessage

export interface ChatSnapshotFragment {
  run_id: string | null
  seqs: number[]
  text: string
  interrupted: boolean
  reason?: 'provider_unavailable'
  hidden: boolean
}

export interface RunReportSummary {
  run_id: string
  state: string
  outcome: string
  limit_reason: string | null
  unconfirmed_steps?: number
  wait_seconds: number
  cost?: number | null
  unknown_cost?: boolean
  unknownCost?: boolean
}

export interface ChatSessionDetails {
  session_id: string
  state: string
  profile_revision: string
  last_seq: number
  provider: ChatProviderStatus
  runs: ChatRunSummary[]
  tool_calls: ChatToolCallSummary[]
  messages: ChatMessage[]
  next_before?: string | null
  live_fragments?: ChatSnapshotFragment[]
  resource_id?: string | null
  title?: string | null
  selected_provider?: string | null
  selected_model?: string | null
  consented_recipient?: string | null
  last_activity_at?: string | null
  rules?: ChatRule[]
  summary?: ChatSummary | null
}

export interface CreateChatSessionInput {
  retentionSeconds?: number
  resourceId?: string | null
  title?: string | null
  clientRequestId?: string | null
  provider?: string | null
  model?: string | null
  consentedRecipient?: string | null
}

export interface UpdateChatSessionInput {
  title?: string
  provider?: string | null
  model?: string | null
  recipient?: string | null
  consentedRecipient?: string | null
}

export interface PostChatMessageInput {
  messageId: string
  content: string
  resourceIds?: string[]
  selection?: ChatEditorSelection | null
}

export interface PostChatMessageResult {
  message_id: string
  run_id: string
}

export type ChatSseEventType =
  | 'assistant.delta'
  | 'assistant.interrupted'
  | 'tool.requested'
  | 'approval.required'
  | 'tool.committed'
  | 'tool.verified'
  | 'run.finished'
  | 'hidden'
  | 'reset'
  | (string & {})

export interface ChatSseEvent {
  seq: number | null
  type: ChatSseEventType
  data: Record<string, unknown>
}

export interface ChatSessionSummary {
  session_id: string
  state: string
  last_seq: number
  resource_id?: string | null
  title?: string | null
  selected_provider?: string | null
  selected_model?: string | null
  consented_recipient?: string | null
  last_activity_at?: string | null
  updated_at?: string | null
}

export interface ChatSessionListResult {
  sessions: ChatSessionSummary[]
  next_cursor: string | null
}

export interface ArchiveChatSessionResult {
  session_id: string
  state: string
}

export interface CancelChatRunResult {
  run_id: string
  state: string
}

export interface RetryChatRunResult {
  run_id: string
}

export interface ProposalCardMessages {
  statusDraft: string
  statusPending: string
  statusApprovedByHuman: string
  statusAutomatic: string
  statusApprovedPendingExecution: string
  statusApprovedCommitted: string
  statusOwnerRunning: string
  statusApprovedFailed: string
  statusRejectedByHuman: string
  statusRejectedByOwner: string
  statusOwnerNotStarted: string
  statusVerifyPassed: string
  statusVerifyFailed: string
  statusVerifyUnverified: string
  decisionWon: string
  receiptLabel: string
  errorLabel: string
  ownerRejectionLabel: string
  detailsShow: string
  detailsHide: string
  acceptButton: string
  rejectButton: string
  approvingButton: string
  rejectingButton: string
  initiatorLabel: string
  reviewerLabel: string
  resourceLabel: string
  proposalIdLabel: string
  commandIdLabel: string
  digestLabel: string
  expiresLabel: string
  expiredNote: string
  readonlyNote: string
}

export interface ProposalReviewPanelMessages {
  title: string
  emptyState: string
  refreshButton: string
  refreshingButton: string
  refreshRunButton: string
  resumeRunButton: string
  filterAll: string
  filterOpen: string
  filterResolved: string
  errorPrefix: string
  lostRaceNotice: string
  runTitle: string
  runStateLabel: string
  runInitiatorLabel: string
  runChannelLabel: string
  confirmedStepsTitle: string
  remainingStepsTitle: string
  stepStatusLabel: string
  receiptInlineLabel: string
  verifiedInlineLabel: string
  requiresRereadBadge: string
  card?: Partial<ProposalCardMessages>
}

export interface ChatPanelMessages {
  readOnlyMode?: string
  permissionRequired?: string
  noSupportedCommands?: string
  journalMode?: string
  commentsAvailable?: string
  humanApproval?: string
  title: string
  sessionLabel: string
  newSessionFallback: string
  newSessionButton: string
  sessionsLoading: string
  sessionsEmpty: string
  sessionSwitchLabel: string
  archiveSessionButton: string
  resetHistoryNotice: string
  hiddenNotice: string
  inputPlaceholder: string
  sendButton: string
  sendingButton: string
  refreshButton: string
  cancelRunButton: string
  cancellingRunButton: string
  retryRunButton: string
  retryingRunButton: string
  selectionLabel: string
  toolCallsTitle: string
  proposalsTitle: string
  errorPrefix: string
  streamConnectedLabel: string
  streamDisconnectedLabel: string
  providerLabel: string
  providerConfigured: string
  providerOffline: string
  runIdLabel: string
  runStateLabel: string
  cursorLabel: string
  userRoleLabel: string
  assistantRoleLabel: string
  runLabel: string
  hiddenMessageNotice: string
  hiddenFragmentNotice: string
  hiddenToolCallPrefix: string
  hiddenToolCallSuffix: string
  receiptInlineLabel: string
  documentLabel: string
  blockLabel: string
  sheetLabel: string
  tableLabel: string
  tabLabel: string
  statusRunning: string
  statusWaitingApproval: string
  statusOwnerCommitted: string
  statusVerified: string
  statusVerificationFailed: string
  statusInterrupted: string
  statusCancelled: string
  statusFailed: string
  proposalCard?: Partial<ProposalCardMessages>
}
