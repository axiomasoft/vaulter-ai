export const MAX_SELECTION_QUEUE_ITEMS = 10
export const RESELECT_PROMPT = 'Выберите текст заново'

export interface SelectionAnchor {
  id: string
  blockId: string
  start: number
  end: number
  expectedText: string
  instruction: string
}

export interface DocumentBlockSnapshot {
  blockId: string
  text: string
}

export type ResolvedQueueStatus = 'live' | 'lost'

export interface ResolvedQueueItem {
  id: string
  blockId: string
  instruction: string
  status: ResolvedQueueStatus
  range?: {
    start: number
    end: number
    text: string
  }
  message?: string
}

/**
 * Re-resolves a single anchored selection against the current document blocks.
 * If the anchor text is missing or moved ambiguously, reports status `lost`
 * and asks the user to re-select without substituting neighboring text.
 */
export function resolveQueueItem(
  item: SelectionAnchor,
  blocks: readonly DocumentBlockSnapshot[],
): ResolvedQueueItem {
  const exactBlock = blocks.find((b) => b.blockId === item.blockId)
  if (exactBlock) {
    const atOriginal = exactBlock.text.slice(item.start, item.end)
    if (atOriginal === item.expectedText && item.expectedText.length > 0) {
      return {
        id: item.id,
        blockId: exactBlock.blockId,
        instruction: item.instruction,
        status: 'live',
        range: {
          start: item.start,
          end: item.end,
          text: atOriginal,
        },
      }
    }

    const foundInSame = exactBlock.text.indexOf(item.expectedText)
    if (foundInSame !== -1 && item.expectedText.length > 0) {
      return {
        id: item.id,
        blockId: exactBlock.blockId,
        instruction: item.instruction,
        status: 'live',
        range: {
          start: foundInSame,
          end: foundInSame + item.expectedText.length,
          text: item.expectedText,
        },
      }
    }
  }

  if (item.expectedText.length > 0) {
    for (const block of blocks) {
      if (block.blockId === item.blockId) {
        continue
      }
      const idx = block.text.indexOf(item.expectedText)
      if (idx !== -1) {
        return {
          id: item.id,
          blockId: block.blockId,
          instruction: item.instruction,
          status: 'live',
          range: {
            start: idx,
            end: idx + item.expectedText.length,
            text: item.expectedText,
          },
        }
      }
    }
  }

  return {
    id: item.id,
    blockId: item.blockId,
    instruction: item.instruction,
    status: 'lost',
    message: RESELECT_PROMPT,
  }
}

export function liveItems(
  items: readonly SelectionAnchor[],
  blocks: readonly DocumentBlockSnapshot[],
): ResolvedQueueItem[] {
  return items
    .map((item) => resolveQueueItem(item, blocks))
    .filter((resolved) => resolved.status === 'live')
}

export class SelectionQueue {
  private readonly items: SelectionAnchor[] = []

  add(item: SelectionAnchor): boolean {
    if (this.items.length >= MAX_SELECTION_QUEUE_ITEMS) {
      return false
    }
    this.items.push({ ...item })
    return true
  }

  remove(id: string): void {
    const index = this.items.findIndex((item) => item.id === id)
    if (index !== -1) {
      this.items.splice(index, 1)
    }
  }

  all(): readonly SelectionAnchor[] {
    return [...this.items]
  }

  resolveAll(blocks: readonly DocumentBlockSnapshot[]): ResolvedQueueItem[] {
    return this.items.map((item) => resolveQueueItem(item, blocks))
  }

  live(blocks: readonly DocumentBlockSnapshot[]): ResolvedQueueItem[] {
    return liveItems(this.items, blocks)
  }

  clear(): void {
    this.items.length = 0
  }
}
