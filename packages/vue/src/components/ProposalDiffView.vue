<script setup lang="ts">
import { computed } from 'vue'
import type { ProposalDiff, TextSegment, TextSegmentMark } from '../api/types'
import { isSupportedProposalDiff } from '../api/types'

const props = defineProps<{
  diff: ProposalDiff | null
  summary?: string
}>()

const hasSectionPath = computed(() => {
  const diff = props.diff
  if (!diff) {
    return false
  }
  return (
    (diff.kind === 'text_replace' || diff.kind === 'text_comment' || diff.kind === 'text_insert' || diff.kind === 'text_delete')
    && Array.isArray(diff.section_path)
    && diff.section_path.length > 0
  )
})

const unknownHeader = computed<{ title: string; summary: string }>(() => {
  const diff = props.diff as (Record<string, unknown> | null)
  if (!diff) {
    return { title: '', summary: props.summary || '' }
  }
  const command = typeof diff.command === 'string' && diff.command !== '' ? diff.command : ''
  const kind = typeof diff.kind === 'string' ? diff.kind : ''
  const summary = typeof diff.summary === 'string' && diff.summary !== '' ? diff.summary : (props.summary || '')
  return { title: command || kind, summary }
})

const unknownFields = computed<Array<{ key: string; value: string }>>(() => {
  const diff = props.diff
  if (!diff || isSupportedProposalDiff(diff)) {
    return []
  }
  const entries: Array<{ key: string; value: string }> = []
  for (const [key, raw] of Object.entries(diff)) {
    if (key === 'kind' || key === 'command' || key === 'summary' || raw === null || raw === undefined || raw === '') {
      continue
    }
    if (Array.isArray(raw) && raw.length === 0) {
      continue
    }
    entries.push({
      key,
      value: typeof raw === 'string' ? raw : JSON.stringify(raw),
    })
  }
  return entries
})

function segmentStyle(marks: TextSegmentMark[]): Record<string, string> {
  const style: Record<string, string> = {}
  const decorations: string[] = []
  for (const mark of marks) {
    if (mark.type === 'bold' || mark.type === 'strong') {
      style.fontWeight = '700'
    } else if (mark.type === 'italic' || mark.type === 'em') {
      style.fontStyle = 'italic'
    } else if (mark.type === 'underline') {
      decorations.push('underline')
    } else if (mark.type === 'strike') {
      decorations.push('line-through')
    } else if (mark.type === 'code') {
      style.fontFamily = 'monospace'
    }
  }
  if (decorations.length > 0) {
    style.textDecoration = decorations.join(' ')
  }
  return style
}

function linkHref(marks: TextSegmentMark[]): string | null {
  for (const mark of marks) {
    if (mark.type === 'link' && mark.attrs && typeof mark.attrs.href === 'string') {
      const href = mark.attrs.href.trim()
      if (href.startsWith('https://') || href.startsWith('http://') || href.startsWith('/')) {
        return href
      }
    }
  }
  return null
}

function markBadge(marks: TextSegmentMark[]): string {
  if (marks.length === 0) {
    return ''
  }
  return marks.map((m) => m.type).join(',')
}

function normalizedSegments(segments: TextSegment[]): TextSegment[] {
  return segments.filter((s) => s.text.length > 0)
}
</script>

<template>
  <div class="vai-diff" data-testid="proposal-diff">
    <div v-if="!diff" class="vai-diff__empty" data-diff-state="unavailable">
      {{ summary || 'Фрагмент изменений недоступен.' }}
    </div>

    <div v-else-if="diff.kind === 'text_replace'" class="vai-diff__text">
      <div class="vai-diff__location">
        <span v-if="hasSectionPath" class="vai-diff__section" data-testid="diff-section">
          {{ diff.section_path.join(' / ') }}
        </span>
        <span class="vai-diff__block" data-testid="diff-block-id">блок {{ diff.block_id }}</span>
      </div>

      <div class="vai-diff__row vai-diff__row--before" data-testid="diff-before">
        <span class="vai-diff__label">Было:</span>
        <span class="vai-diff__segments">
          <template v-for="(seg, idx) in normalizedSegments(diff.before_segments)" :key="`b-${idx}`">
            <a
              v-if="linkHref(seg.marks)"
              :href="linkHref(seg.marks) ?? undefined"
              target="_blank"
              rel="noopener noreferrer"
              class="vai-diff__segment"
              :style="segmentStyle(seg.marks)"
              :data-marks="markBadge(seg.marks) || undefined"
            >{{ seg.text }}</a>
            <span
              v-else
              class="vai-diff__segment"
              :style="segmentStyle(seg.marks)"
              :data-marks="markBadge(seg.marks) || undefined"
            >{{ seg.text }}</span>
          </template>
        </span>
      </div>

      <div class="vai-diff__row vai-diff__row--after" data-testid="diff-after">
        <span class="vai-diff__label">Станет:</span>
        <span class="vai-diff__segments">
          <template v-for="(seg, idx) in normalizedSegments(diff.after_segments)" :key="`a-${idx}`">
            <a
              v-if="linkHref(seg.marks)"
              :href="linkHref(seg.marks) ?? undefined"
              target="_blank"
              rel="noopener noreferrer"
              class="vai-diff__segment"
              :style="segmentStyle(seg.marks)"
              :data-marks="markBadge(seg.marks) || undefined"
            >{{ seg.text }}</a>
            <span
              v-else
              class="vai-diff__segment"
              :style="segmentStyle(seg.marks)"
              :data-marks="markBadge(seg.marks) || undefined"
            >{{ seg.text }}</span>
          </template>
        </span>
      </div>
    </div>

    <div v-else-if="diff.kind === 'text_comment'" class="vai-diff__comment">
      <div class="vai-diff__location">
        <span v-if="hasSectionPath" class="vai-diff__section" data-testid="diff-section">
          {{ diff.section_path.join(' / ') }}
        </span>
        <span class="vai-diff__block" data-testid="diff-block-id">блок {{ diff.block_id }}</span>
      </div>
      <div v-if="diff.excerpt" class="vai-diff__row vai-diff__row--before" data-testid="diff-comment-excerpt">
        <span class="vai-diff__label">Фрагмент:</span>
        <span>{{ diff.excerpt }}</span>
      </div>
      <div class="vai-diff__row vai-diff__row--after" data-testid="diff-comment-body">
        <span class="vai-diff__label">Комментарий:</span>
        <span>{{ diff.body }}</span>
      </div>
      <div v-if="diff.citation?.kind === 'sheet_ref' && diff.citation.comparison" data-testid="estimate-comparison">
        <strong>{{ diff.citation.comparison.before_total }} → {{ diff.citation.comparison.total }}</strong>
        <span> · изменение {{ diff.citation.comparison.difference }}</span>
        <div>
          {{ diff.citation.comparison.quantity }} ×
          ({{ diff.citation.comparison.price }} − {{ diff.citation.comparison.before_price }})
          = {{ diff.citation.comparison.difference }}
        </div>
        <small>Расчёты версий {{ diff.citation.comparison.before_calculated_position }} и {{ diff.citation.calculated_position }}</small>
      </div>
      <div v-if="diff.citation" class="vai-diff__location" data-testid="diff-comment-citation">
        <span v-if="diff.citation.kind === 'sheet_ref'">
          Таблица {{ diff.citation.resource_id }} · {{ diff.citation.sheet_id }}/{{ diff.citation.table_id }}
          [{{ diff.citation.row_id }}, {{ diff.citation.column_id }}]
          <template v-if="diff.citation.display_value"> = {{ diff.citation.display_value }}</template>
        </span>
        <span v-else-if="diff.citation.kind === 'document_block'">
          Документ {{ diff.citation.resource_id }} · блок {{ diff.citation.block_id }}
        </span>
        <span v-else>
          Ресурс {{ diff.citation.resource_id }} · {{ diff.citation.kind }}
          <template v-if="diff.citation.label"> · {{ diff.citation.label }}</template>
        </span>
      </div>
    </div>

    <div v-else-if="diff.kind === 'sheet_fill_formula'" class="vai-diff__sheet">
      <div class="vai-diff__location" data-testid="diff-sheet-location">
        Лист {{ diff.sheet_id }} · таблица {{ diff.table_id }} · колонка {{ diff.destination_column_letter }}
        · формула <code>{{ diff.formula_template }}</code>
      </div>
      <div class="vai-diff__rows" data-testid="diff-sheet-rows">
        <strong>{{ diff.row_ids.length }} стр.</strong>
        <template v-if="diff.scope === 'current_rows'">
          Все текущие строки. При изменении состава потребуется новое решение.
        </template>
        <template v-else>
          Только выбранные строки. Новые строки в запись не попадут.
        </template>
        {{ diff.row_ids.join(', ') }}
      </div>
      <template v-for="input in diff.inputs" :key="input.row_id">
        <div v-if="input.change" class="vai-diff__row" data-testid="diff-sheet-change">
          <strong>{{ input.row_id }} · {{ input.change.address }}</strong>
          <span v-if="input.change.protected" role="status">Строка защищена. Пакет не будет записан.</span>
          <span>Было <code>{{ input.change.before ?? 'пусто' }}</code></span>
          <span>Формула <code>{{ input.change.expression }}</code></span>
          <span data-testid="diff-sheet-result">
            {{ input.row_id }}: {{ input.left }} {{ input.change.operator }} {{ input.right }} = {{ input.change.result }}
          </span>
        </div>
        <div v-else-if="input.expected_after !== undefined" data-testid="diff-sheet-result">
          {{ input.row_id }}: {{ input.left }} + {{ input.right }} = {{ input.expected_after }}
        </div>
      </template>
    </div>

    <div v-else-if="diff.kind === 'text_insert'" class="vai-diff__text-insert" data-testid="diff-text-insert">
      <div class="vai-diff__location">
        <span v-if="hasSectionPath" class="vai-diff__section" data-testid="diff-section">
          {{ diff.section_path?.join(' / ') }}
        </span>
        <span class="vai-diff__block" data-testid="diff-block-id">
          {{ diff.position }} {{ diff.anchor_block_id }}
        </span>
        <span>
          {{ diff.block_type }}<template v-if="diff.level"> H{{ diff.level }}</template>
        </span>
      </div>
      <div v-if="diff.anchor_excerpt" class="vai-diff__row vai-diff__row--before" data-testid="diff-insert-anchor">
        <span class="vai-diff__label">Якорь:</span>
        <span>{{ diff.anchor_excerpt }}</span>
      </div>
      <div class="vai-diff__row vai-diff__row--after" data-testid="diff-insert-text">
        <span class="vai-diff__label">Вставка:</span>
        <span>{{ diff.text }}</span>
      </div>
      <div v-if="diff.marks && diff.marks.length > 0" class="vai-diff__location" data-testid="diff-insert-marks">
        Стиль: {{ diff.marks.join(', ') }}
      </div>
    </div>

    <div v-else-if="diff.kind === 'text_delete'" class="vai-diff__text-delete" data-testid="diff-text-delete">
      <div class="vai-diff__location">
        <span v-if="hasSectionPath" class="vai-diff__section" data-testid="diff-section">
          {{ diff.section_path?.join(' / ') }}
        </span>
        <span class="vai-diff__block" data-testid="diff-block-id">блок {{ diff.block_id }}</span>
      </div>
      <div class="vai-diff__row vai-diff__row--before" data-testid="diff-delete-before">
        <span class="vai-diff__label">Удаляется:</span>
        <span class="vai-diff__segments">
          <span
            v-for="(seg, idx) in normalizedSegments(diff.before_segments)"
            :key="`d-${idx}`"
            class="vai-diff__segment"
            :style="segmentStyle(seg.marks)"
            :data-marks="markBadge(seg.marks) || undefined"
          >{{ seg.text }}</span>
        </span>
      </div>
    </div>

    <div v-else-if="diff.kind === 'mail_create_draft'" class="vai-diff__mail" data-testid="diff-mail-create-draft">
      <div class="vai-diff__row"><span class="vai-diff__label">Кому:</span><span>{{ diff.to.join(', ') }}</span></div>
      <div v-if="diff.cc && diff.cc.length > 0" class="vai-diff__row"><span class="vai-diff__label">Копия:</span><span>{{ diff.cc.join(', ') }}</span></div>
      <div class="vai-diff__row"><span class="vai-diff__label">Тема:</span><span>{{ diff.subject }}</span></div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Текст:</span><span>{{ diff.body }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'mail_draft_reply'" class="vai-diff__mail" data-testid="diff-mail-draft-reply">
      <div class="vai-diff__location">
        Ответ на <code>{{ diff.message_id }}</code>
        <template v-if="diff.thread_id"> · тред <code>{{ diff.thread_id }}</code></template>
        <template v-if="diff.reply_all"> · ответить всем</template>
      </div>
      <div v-if="Array.isArray(diff.resolved_to) && diff.resolved_to.length" class="vai-diff__row"><span class="vai-diff__label">Кому:</span><span>{{ diff.resolved_to.join(', ') }}</span></div>
      <div v-if="Array.isArray(diff.resolved_cc) && diff.resolved_cc.length" class="vai-diff__row"><span class="vai-diff__label">Копия:</span><span>{{ diff.resolved_cc.join(', ') }}</span></div>
      <div v-if="diff.subject" class="vai-diff__row"><span class="vai-diff__label">Тема:</span><span>{{ diff.subject }}</span></div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Текст:</span><span>{{ diff.body }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'slides_replace_text'" class="vai-diff__slides" data-testid="diff-slides-replace-text">
      <div class="vai-diff__location">Слайд <code>{{ diff.slide_id }}</code> · фигура <code>{{ diff.shape_id }}</code></div>
      <div class="vai-diff__row vai-diff__row--before"><span class="vai-diff__label">Было:</span><span>{{ diff.expected }}</span></div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Станет:</span><span>{{ diff.replacement }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'slides_update_notes'" class="vai-diff__slides" data-testid="diff-slides-update-notes">
      <div class="vai-diff__location">Слайд <code>{{ diff.slide_id }}</code></div>
      <div v-if="diff.previous_notes !== null && diff.previous_notes !== undefined" class="vai-diff__row vai-diff__row--before">
        <span class="vai-diff__label">Было:</span><span>{{ diff.previous_notes }}</span>
      </div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Заметки:</span><span>{{ diff.notes }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'slides_add_slide'" class="vai-diff__slides" data-testid="diff-slides-add-slide">
      <div class="vai-diff__location">
        Новый слайд
        <template v-if="diff.after_slide_id"> после <code>{{ diff.after_slide_id }}</code></template>
        <template v-if="diff.layout"> · макет <code>{{ diff.layout }}</code></template>
      </div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Заголовок:</span><span>{{ diff.title }}</span></div>
      <div v-if="diff.notes" class="vai-diff__row"><span class="vai-diff__label">Заметки:</span><span>{{ diff.notes }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'board_add_node'" class="vai-diff__board" data-testid="diff-board-add-node">
      <div class="vai-diff__location">
        Узел <code>{{ diff.node_type }}</code>
        <template v-if="diff.frame_id"> · фрейм <code>{{ diff.frame_id }}</code></template>
        <template v-if="diff.x !== null && diff.x !== undefined && diff.y !== null && diff.y !== undefined"> · ({{ diff.x }}, {{ diff.y }})</template>
      </div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Текст:</span><span>{{ diff.label }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'board_update_node'" class="vai-diff__board" data-testid="diff-board-update-node">
      <div class="vai-diff__location">
        Узел <code>{{ diff.node_id }}</code>
        <template v-if="diff.x !== null && diff.x !== undefined && diff.y !== null && diff.y !== undefined"> · ({{ diff.x }}, {{ diff.y }})</template>
      </div>
      <div v-if="diff.label !== null && diff.label !== undefined" class="vai-diff__row vai-diff__row--after">
        <span class="vai-diff__label">Текст:</span><span>{{ diff.label }}</span>
      </div>
    </div>

    <div v-else-if="diff.kind === 'board_connect_nodes'" class="vai-diff__board" data-testid="diff-board-connect-nodes">
      <div class="vai-diff__location">
        Связь <code>{{ diff.from_node_id }}</code> → <code>{{ diff.to_node_id }}</code>
      </div>
      <div v-if="diff.label" class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Подпись:</span><span>{{ diff.label }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'cloud_create_folder'" class="vai-diff__cloud" data-testid="diff-cloud-create-folder">
      <div class="vai-diff__location">Папка-родитель «{{ diff.parent_name || 'имя недоступно' }}» <code>{{ diff.parent_id }}</code></div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Новая папка:</span><span>{{ diff.name }}</span></div>
    </div>

    <div v-else-if="diff.kind === 'cloud_rename_node'" class="vai-diff__cloud" data-testid="diff-cloud-rename-node">
      <div class="vai-diff__location">
        {{ diff.node_kind === 'folder' ? 'Папка' : diff.node_kind === 'file' ? 'Файл' : 'Элемент' }} <code>{{ diff.node_id }}</code>
        <template v-if="diff.parent_name"> · в папке «{{ diff.parent_name }}»</template>
      </div>
      <div class="vai-diff__row vai-diff__row--before">
        <span class="vai-diff__label">Было:</span><span>{{ diff.previous_name || 'Имя недоступно' }}</span>
      </div>
      <div class="vai-diff__row vai-diff__row--after"><span class="vai-diff__label">Станет:</span><span>{{ diff.new_name }}</span></div>
    </div>

    <div v-else class="vai-diff__command" data-testid="diff-unknown">
      <p class="vai-diff__notice" role="status" data-testid="diff-unknown-notice">
        Подробное отображение изменений для этой команды пока не поддерживается.
      </p>
      <div><code>{{ unknownHeader.title }}</code> · {{ unknownHeader.summary }}</div>
      <dl v-if="unknownFields.length > 0" class="vai-diff__fields" data-testid="diff-unknown-fields">
        <template v-for="entry in unknownFields" :key="entry.key">
          <dt>{{ entry.key }}</dt>
          <dd>{{ entry.value }}</dd>
        </template>
      </dl>
    </div>
  </div>
</template>
