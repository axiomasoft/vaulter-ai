<script setup lang="ts">
import { computed } from 'vue'
import '../style.css'
import type { NavigateRefPayload, ProposalCardMessages, ProposalDetails } from '../api/types'
import { isSupportedProposalDiff } from '../api/types'
import ProposalDiffView from './ProposalDiffView.vue'

const DEFAULT_MESSAGES: ProposalCardMessages = {
  statusDraft: 'Черновик',
  statusPending: 'Ожидает решения человека',
  statusApprovedByHuman: 'Принято человеком',
  statusAutomatic: 'Автоматически',
  statusApprovedPendingExecution: 'Согласовано, ожидает записи',
  statusApprovedCommitted: 'Сохранено владельцем',
  statusOwnerRunning: 'Сохраняется владельцем',
  statusApprovedFailed: 'Ошибка выполнения',
  statusRejectedByHuman: 'Отклонено человеком',
  statusRejectedByOwner: 'Согласовано, применить не удалось',
  statusOwnerNotStarted: 'Не отправлено владельцу',
  statusVerifyPassed: 'Изменение проверено',
  statusVerifyFailed: 'Проверка не пройдена',
  statusVerifyUnverified: 'Не проверено',
  decisionWon: 'Решение принято',
  receiptLabel: 'Квитанция:',
  errorLabel: 'Ошибка:',
  ownerRejectionLabel: 'Причина отказа владельца:',
  detailsShow: 'Показать детали',
  detailsHide: 'Скрыть детали',
  acceptButton: 'Принять предложение',
  rejectButton: 'Отклонить',
  approvingButton: 'Отправка…',
  rejectingButton: 'Отклонение…',
  initiatorLabel: 'Инициатор:',
  reviewerLabel: 'Рецензент:',
  resourceLabel: 'Ресурс:',
  proposalIdLabel: 'Предложение:',
  commandIdLabel: 'command_id:',
  digestLabel: 'Digest:',
  expiresLabel: 'Истекает:',
  expiredNote: 'Срок предложения истёк.',
  readonlyNote: 'Нет права согласования для текущего пользователя.',
}

const props = withDefaults(defineProps<{
  proposal: ProposalDetails
  submitting?: boolean
  allowUnknownDiff?: boolean
  messages?: Partial<ProposalCardMessages>
}>(), {
  submitting: false,
  allowUnknownDiff: false,
  messages: () => ({}),
})

const m = computed<ProposalCardMessages>(() => ({
  ...DEFAULT_MESSAGES,
  ...props.messages,
}))

const emit = defineEmits<{
  decide: [payload: { proposalId: string; digest: string; approved: boolean }]
  'navigate-ref': [payload: NavigateRefPayload]
}>()

const hasReceiptPill = computed(() => Boolean(
  props.proposal.execution.receipt_id
  || props.proposal.execution.owner_key
  || props.proposal.execution.marker,
))

const receiptMarkerLabel = computed(() => {
  const marker = props.proposal.execution.marker
  return marker ? `v${marker.generation}.${marker.position}` : null
})

const navTarget = computed<NavigateRefPayload | null>(() => {
  const diff = props.proposal.diff
  const resourceId = props.proposal.resource.resource_id
  if (diff?.kind === 'text_replace' || diff?.kind === 'text_comment' || diff?.kind === 'text_delete') {
    return { resource_id: resourceId, block_id: diff.block_id }
  }
  if (diff?.kind === 'text_insert') {
    return { resource_id: resourceId, block_id: diff.anchor_block_id }
  }
  if (diff?.kind === 'sheet_fill_formula') {
    return {
      resource_id: resourceId,
      sheet_ref: {
        sheet_id: diff.sheet_id,
        table_id: diff.table_id,
        column_id: diff.destination_column_id,
      },
    }
  }
  return null
})

const navCitation = computed<NavigateRefPayload | null>(() => {
  const diff = props.proposal.diff
  if (diff?.kind !== 'text_comment' || !diff.citation) {
    return null
  }
  if (diff.citation.kind === 'sheet_ref') {
    return {
      resource_id: diff.citation.resource_id,
      sheet_ref: {
        sheet_id: diff.citation.sheet_id,
        table_id: diff.citation.table_id,
        row_id: diff.citation.row_id,
        column_id: diff.citation.column_id,
        ...(diff.citation.comparison && diff.citation.revision_id ? {
          revision_id: diff.citation.revision_id,
          calculated_position: diff.citation.calculated_position,
          value_digest: diff.citation.value_digest,
          row_ids: [...diff.citation.comparison.row_ids],
          column_ids: [diff.citation.comparison.quantity_column_id, diff.citation.column_id],
        } : {}),
      },
    }
  }
  if (diff.citation.kind === 'document_block') {
    return {
      resource_id: diff.citation.resource_id,
      block_id: diff.citation.block_id,
    }
  }
  return {
    resource_id: diff.citation.resource_id,
  }
})

const humanStatusLabel = computed(() => {
  switch (props.proposal.approval.human_status) {
    case 'approved':
      return m.value.statusApprovedByHuman
    case 'rejected':
      return m.value.statusRejectedByHuman
    case 'automatic':
      return m.value.statusAutomatic
    default:
      return m.value.statusPending
  }
})

const ownerStatusLabel = computed(() => {
  switch (props.proposal.execution.owner_status) {
    case 'committed':
      return m.value.statusApprovedCommitted
    case 'pending_dispatch':
      return m.value.statusApprovedPendingExecution
    case 'running':
      return m.value.statusOwnerRunning
    case 'rejected':
      return m.value.statusRejectedByOwner
    default:
      return m.value.statusOwnerNotStarted
  }
})

const verificationStatusLabel = computed(() => {
  switch (props.proposal.verification.status) {
    case 'passed':
      return m.value.statusVerifyPassed
    case 'failed':
      return m.value.statusVerifyFailed
    default:
      return m.value.statusVerifyUnverified
  }
})

const approveBlockedByUnknownDiff = computed(() => (
  !props.allowUnknownDiff && !isSupportedProposalDiff(props.proposal.diff)
))

const canApprove = computed(() => (
  !props.submitting && props.proposal.approval.can_approve && !approveBlockedByUnknownDiff.value
))

const canReject = computed(() => (
  !props.submitting && props.proposal.approval.can_reject
))

const canDecide = computed(() => (
  canApprove.value || canReject.value
))

function submitDecision(approved: boolean): void {
  if (approved ? !canApprove.value : !canReject.value) {
    return
  }
  emit('decide', {
    proposalId: props.proposal.proposal_id,
    digest: props.proposal.digest,
    approved,
  })
}
</script>

<template>
  <article
    class="vai-proposal-card vaulter-ai-proposal-card"
    :data-proposal-id="proposal.proposal_id"
    :data-digest="proposal.digest"
    :data-decision="proposal.approval.decision"
  >
    <slot name="header" :proposal="proposal" :messages="m">
      <header class="vai-proposal-card__header">
        <div>
          <h3 class="vai-proposal-card__title" data-testid="proposal-resource-title">
            {{ proposal.resource.title || proposal.resource.resource_id }}
          </h3>
          <div class="vai-proposal-card__meta">
            <span data-testid="proposal-resource-id">{{ m.resourceLabel }} {{ proposal.resource.resource_id }}</span>
            <span data-testid="proposal-initiator">{{ m.initiatorLabel }} {{ proposal.initiator }}</span>
            <span v-if="proposal.approval.reviewer" data-testid="proposal-reviewer">
              {{ m.reviewerLabel }} {{ proposal.approval.reviewer }}
            </span>
          </div>
        </div>

        <slot name="status" :proposal="proposal" :human-status-label="humanStatusLabel" :owner-status-label="ownerStatusLabel" :verification-status-label="verificationStatusLabel">
          <div class="vai-proposal-card__badges">
            <span
              class="vai-badge vai-badge--human"
              data-testid="status-human"
              :data-human-status="proposal.approval.human_status"
            >
              {{ humanStatusLabel }}
            </span>
            <span
              class="vai-badge vai-badge--owner"
              data-testid="status-owner"
              :data-owner-status="proposal.execution.owner_status"
            >
              {{ ownerStatusLabel }}
            </span>
            <span
              class="vai-badge vai-badge--verify"
              data-testid="status-verification"
              :data-verification-status="proposal.verification.status"
            >
              {{ verificationStatusLabel }}
            </span>
          </div>
        </slot>
      </header>
    </slot>

    <slot name="meta" :proposal="proposal" :messages="m">
      <div class="vai-proposal-card__identity">
        <span data-testid="proposal-id">{{ m.proposalIdLabel }} <code>{{ proposal.proposal_id }}</code></span>
        <span data-testid="proposal-digest">{{ m.digestLabel }} <code>{{ proposal.digest }}</code></span>
        <span v-if="proposal.execution.command_id" data-testid="proposal-command-id">
          {{ m.commandIdLabel }} <code>{{ proposal.execution.command_id }}</code>
        </span>
        <span v-if="proposal.execution.receipt_id" data-testid="proposal-receipt-id">
          {{ m.receiptLabel }} <code>{{ proposal.execution.receipt_id }}</code>
        </span>
      </div>
    </slot>

    <slot name="diff" :proposal="proposal">
      <ProposalDiffView :diff="proposal.diff" :summary="proposal.summary" />
    </slot>

    <div
      v-if="hasReceiptPill"
      class="vai-proposal-card__receipt-pill"
      data-testid="proposal-receipt-pill"
      :data-verification-status="proposal.verification.status"
    >
      <span v-if="proposal.execution.receipt_id" data-testid="proposal-receipt-pill-id">
        {{ m.receiptLabel }} <code>{{ proposal.execution.receipt_id }}</code>
      </span>
      <span v-if="proposal.execution.owner_key" data-testid="proposal-receipt-pill-owner">
        · owner <code>{{ proposal.execution.owner_key }}</code>
      </span>
      <span v-if="receiptMarkerLabel" data-testid="proposal-receipt-pill-marker">
        · <code>{{ receiptMarkerLabel }}</code>
      </span>
      <span data-testid="proposal-receipt-pill-verify">
        · {{ verificationStatusLabel }}
      </span>
    </div>

    <div v-if="navTarget || navCitation" class="vai-proposal-card__nav" data-testid="proposal-nav-links">
      <button
        v-if="navTarget"
        type="button"
        class="vai-btn vai-btn--link"
        data-testid="proposal-nav-target"
        data-action="navigate-ref"
        @click="emit('navigate-ref', navTarget)"
      >
        Перейти к цели ({{ navTarget.block_id || navTarget.sheet_ref?.table_id || navTarget.resource_id }})
      </button>
      <button
        v-if="navCitation"
        type="button"
        class="vai-btn vai-btn--link"
        data-testid="proposal-nav-citation"
        data-action="navigate-citation"
        @click="emit('navigate-ref', navCitation)"
      >
        Перейти к источнику ({{ navCitation.block_id || navCitation.sheet_ref?.table_id || navCitation.resource_id }})
      </button>
    </div>

    <div v-if="proposal.execution.rejection_reason" class="vai-proposal-card__error vaulter-ai-banner vaulter-ai-banner--error" data-testid="proposal-owner-error">
      {{ m.ownerRejectionLabel }} <code>{{ proposal.execution.rejection_reason }}</code>
    </div>

    <p v-if="proposal.compatibility?.state === 'conflict'" role="status" data-testid="proposal-compatibility-hint">
      <template v-if="proposal.diff?.kind === 'text_comment' && proposal.diff.citation?.kind === 'sheet_ref'">
        Сверьте строку сметы и целевой абзац. Для подтверждения нужно новое предложение.
      </template>
      <template v-else-if="proposal.diff?.kind === 'sheet_fill_formula'">
        Перечитайте строки и сравните новый состав, значения и формулы перед подтверждением.
      </template>
      <template v-else>Цель изменилась. Перечитайте блок, чтобы подготовить новое предложение.</template>
      <template v-if="proposal.compatibility.reason"> ({{ proposal.compatibility.reason }})</template>
      <template v-if="proposal.compatibility.next_action === 'reread'"> [reread]</template>
    </p>
    <p v-else-if="proposal.compatibility?.state === 'projection_pending'" role="status" data-testid="proposal-compatibility-hint">
      Ожидается обновление документа.
      <template v-if="proposal.compatibility.reason"> ({{ proposal.compatibility.reason }})</template>
    </p>
    <p v-else-if="proposal.compatibility?.state === 'unavailable'" role="status" data-testid="proposal-compatibility-hint">
      Цель недоступна.
      <template v-if="proposal.compatibility.reason"> ({{ proposal.compatibility.reason }})</template>
    </p>

    <footer class="vai-proposal-card__actions vaulter-ai-proposal-card__actions">
      <slot name="actions" :proposal="proposal" :can-decide="canDecide" :submitting="submitting" :decide="submitDecision" :messages="m">
        <template v-if="proposal.approval.can_approve || proposal.approval.can_reject">
          <button
            v-if="proposal.approval.can_approve"
            type="button"
            class="vai-btn vai-btn--approve vaulter-ai-btn vaulter-ai-btn--primary"
            data-action="approve"
            :disabled="submitting || approveBlockedByUnknownDiff"
            @click="submitDecision(true)"
          >
            {{ submitting ? m.approvingButton : m.acceptButton }}
          </button>
          <button
            v-if="proposal.approval.can_reject"
            type="button"
            class="vai-btn vai-btn--reject vaulter-ai-btn vaulter-ai-btn--danger"
            data-action="reject"
            :disabled="submitting"
            @click="submitDecision(false)"
          >
            {{ submitting ? m.rejectingButton : m.rejectButton }}
          </button>
          <span
            v-if="proposal.approval.can_approve && approveBlockedByUnknownDiff"
            role="status"
            data-testid="proposal-unsupported-diff-note"
          >
            Согласование недоступно: клиент не поддерживает отображение деталей этой команды.
          </span>
        </template>
        <span v-else-if="proposal.approval.decision === 'pending' && proposal.approval.expired" data-testid="proposal-expired-note">
          {{ m.expiredNote }}
        </span>
        <span v-else-if="proposal.approval.decision === 'pending'" data-testid="proposal-readonly-note">
          {{ m.readonlyNote }}
        </span>
      </slot>
    </footer>
  </article>
</template>
