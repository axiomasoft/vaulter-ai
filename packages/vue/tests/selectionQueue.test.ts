import { describe, expect, it } from 'vitest'
import {
  liveItems,
  MAX_SELECTION_QUEUE_ITEMS,
  RESELECT_PROMPT,
  resolveQueueItem,
  SelectionQueue,
} from '../src/tiptap/SelectionQueue'

describe('SelectionQueue', () => {
  it('enforces a maximum of 10 queued items', () => {
    const queue = new SelectionQueue()
    for (let i = 0; i < MAX_SELECTION_QUEUE_ITEMS; i += 1) {
      expect(
        queue.add({
          id: `item-${i}`,
          blockId: 'p1',
          start: 0,
          end: 4,
          expectedText: 'test',
          instruction: 'review',
        }),
      ).toBe(true)
    }

    expect(
      queue.add({
        id: 'item-overflow',
        blockId: 'p1',
        start: 0,
        end: 4,
        expectedText: 'test',
        instruction: 'review',
      }),
    ).toBe(false)
    expect(queue.all()).toHaveLength(10)
  })

  it('marks deleted first anchor as lost and resolves moved second anchor without substituting neighbors', () => {
    const first = {
      id: 'sel-1',
      blockId: 'p1',
      start: 0,
      end: 11,
      expectedText: 'first chunk',
      instruction: 'tighten wording',
    }
    const second = {
      id: 'sel-2',
      blockId: 'p2',
      start: 0,
      end: 12,
      expectedText: 'second chunk',
      instruction: 'verify claim',
    }

    const updatedBlocks = [
      { blockId: 'p1', text: 'neighbor text only' },
      { blockId: 'p3', text: 'moved here: second chunk!' },
    ]

    const resolvedFirst = resolveQueueItem(first, updatedBlocks)
    expect(resolvedFirst.status).toBe('lost')
    expect(resolvedFirst.range).toBeUndefined()
    expect(resolvedFirst.message).toBe(RESELECT_PROMPT)

    const resolvedSecond = resolveQueueItem(second, updatedBlocks)
    expect(resolvedSecond.status).toBe('live')
    expect(resolvedSecond.blockId).toBe('p3')
    expect(resolvedSecond.range).toEqual({
      start: 12,
      end: 24,
      text: 'second chunk',
    })

    const live = liveItems([first, second], updatedBlocks)
    expect(live).toHaveLength(1)
    expect(live[0].id).toBe('sel-2')
  })
})
