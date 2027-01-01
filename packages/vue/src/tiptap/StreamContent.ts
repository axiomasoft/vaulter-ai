import type { Editor } from '@tiptap/core'
import { DOMParser as PMDOMParser, Fragment, Slice, type Mark } from '@tiptap/pm/model'
import type { Transaction } from '@tiptap/pm/state'
import { Mapping } from '@tiptap/pm/transform'
import type { VaulterAiFormat, VaulterAiStreamResult } from './types'

export const STREAM_CONTENT_META = 'vaulterAiStreamContent'

const ALLOWED_TAGS = new Set([
  'P',
  'BR',
  'SPAN',
  'DIV',
  'STRONG',
  'B',
  'EM',
  'I',
  'U',
  'S',
  'STRIKE',
  'DEL',
  'INS',
  'CODE',
  'PRE',
  'BLOCKQUOTE',
  'H1',
  'H2',
  'H3',
  'H4',
  'H5',
  'H6',
  'UL',
  'OL',
  'LI',
  'A',
  'HR',
  'TABLE',
  'THEAD',
  'TBODY',
  'TFOOT',
  'TR',
  'TH',
  'TD',
  'SUP',
  'SUB',
  'MARK',
  'SMALL',
  'IMG',
])

const DROP_CONTENT_TAGS = new Set([
  'SCRIPT',
  'STYLE',
  'IFRAME',
  'OBJECT',
  'EMBED',
  'APPLET',
  'FRAME',
  'FRAMESET',
  'META',
  'LINK',
  'BASE',
  'NOSCRIPT',
  'TEMPLATE',
  'SVG',
  'MATH',
  'FORM',
  'INPUT',
  'TEXTAREA',
  'SELECT',
  'OPTION',
  'BUTTON',
  'HEAD',
  'TITLE',
  'NOEMBED',
  'NOFRAMES',
])

const GLOBAL_ALLOWED_ATTRS = new Set(['class', 'title', 'dir', 'lang', 'style'])

const TAG_ALLOWED_ATTRS: Record<string, ReadonlySet<string>> = Object.assign(Object.create(null), {
  A: new Set(['href', 'target', 'rel']),
  IMG: new Set(['src', 'alt', 'width', 'height']),
  TD: new Set(['colspan', 'rowspan']),
  TH: new Set(['colspan', 'rowspan']),
  OL: new Set(['start']),
})

const ALLOWED_CSS_PROPERTIES = new Set([
  'color',
  'background-color',
  'font-weight',
  'font-style',
  'font-size',
  'font-family',
  'text-align',
  'text-decoration',
  'line-height',
  'letter-spacing',
  'white-space',
  'vertical-align',
  'margin',
  'margin-top',
  'margin-bottom',
  'margin-left',
  'margin-right',
  'padding',
  'padding-top',
  'padding-bottom',
  'padding-left',
  'padding-right',
])

const SAFE_CSS_VALUE_RE = /^[a-zA-Z0-9\s.,#%+\-/'"]+$/
const SAFE_CSS_COLOR_FN_RE = /^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.%\s,/]+\)$/i

function isSafeUrl(rawValue: string): boolean {
  const trimmed = rawValue.trim()
  if (trimmed === '') {
    return false
  }
  const normalized = trimmed.replace(/[\u0000-\u0020\u007F]+/g, '').toLowerCase()
  if (normalized === '' || normalized.startsWith('//') || normalized.startsWith('/\\')) {
    return false
  }
  const schemeMatch = /^([a-z][a-z0-9+.-]*):/.exec(normalized)
  if (!schemeMatch) {
    // Relative path, fragment, or query without a scheme.
    return !normalized.includes('\\')
  }
  const scheme = schemeMatch[1]
  if (scheme === 'https' || scheme === 'http') {
    return true
  }
  if (scheme === 'mailto') {
    return true
  }
  return false
}

function isSafeStylePropertyValue(value: string): boolean {
  const trimmed = value.trim()
  if (trimmed === '' || trimmed.length > 200) {
    return false
  }
  if (
    trimmed.includes('\\')
    || trimmed.includes('/*')
    || trimmed.includes('*/')
    || trimmed.includes('<')
    || trimmed.includes('>')
  ) {
    return false
  }
  const lower = trimmed.toLowerCase()
  if (
    lower.includes('expression')
    || lower.includes('url(')
    || lower.includes('javascript')
    || lower.includes('vbscript')
    || lower.includes('data:')
    || lower.includes('-moz-binding')
    || lower.includes('behavior')
    || lower.includes('@import')
  ) {
    return false
  }
  if (trimmed.includes('(') || trimmed.includes(')')) {
    return SAFE_CSS_COLOR_FN_RE.test(trimmed)
  }
  return SAFE_CSS_VALUE_RE.test(trimmed)
}

function sanitizeStyleValue(rawStyle: string): string {
  if (rawStyle.includes('\\') || rawStyle.includes('/*')) {
    return ''
  }
  const safeDeclarations: string[] = []
  for (const part of rawStyle.split(';')) {
    const colon = part.indexOf(':')
    if (colon === -1) {
      continue
    }
    const prop = part.slice(0, colon).trim().toLowerCase()
    const val = part.slice(colon + 1).trim()
    if (!ALLOWED_CSS_PROPERTIES.has(prop)) {
      continue
    }
    if (!isSafeStylePropertyValue(val)) {
      continue
    }
    safeDeclarations.push(`${prop}: ${val}`)
  }
  return safeDeclarations.join('; ')
}

function allowedImageUrl(src: string | null, origins: readonly string[]): string | null {
  if (!src?.trim() || origins.length === 0) return null
  try {
    const url = new URL(src, document.baseURI)
    if ((url.protocol === 'https:' || url.protocol === 'http:') && origins.includes(url.origin)) {
      return url.href
    }
  } catch {
    // Invalid image URLs fall back to alt text.
  }
  return null
}

function sanitizeElementTree(root: Element | DocumentFragment, allowedImageOrigins: readonly string[]): void {
  const nodes = Array.from(root.childNodes)
  for (const node of nodes) {
    if (node.nodeType === 8) {
      // Drop HTML comments.
      node.parentNode?.removeChild(node)
      continue
    }
    if (node.nodeType !== 1) {
      continue
    }

    const child = node as Element
    const tag = child.tagName.toUpperCase()
    if (DROP_CONTENT_TAGS.has(tag)) {
      child.remove()
      continue
    }

    if (!ALLOWED_TAGS.has(tag)) {
      sanitizeElementTree(child, allowedImageOrigins)
      while (child.firstChild) {
        root.insertBefore(child.firstChild, child)
      }
      child.remove()
      continue
    }

    if (tag === 'IMG') {
      const src = allowedImageUrl(child.getAttribute('src'), allowedImageOrigins)
      if (!src) {
        const alt = child.getAttribute('alt')
        if (alt) child.replaceWith(child.ownerDocument.createTextNode(alt))
        else child.remove()
        continue
      }
      child.setAttribute('src', src)
    }

    const tagAttrs = TAG_ALLOWED_ATTRS[tag]
    const attrs = Array.from(child.attributes)
    for (const attr of attrs) {
      const name = attr.name.toLowerCase()
      const allowed = GLOBAL_ALLOWED_ATTRS.has(name) || (tagAttrs !== undefined && tagAttrs.has(name))
      if (!allowed) {
        child.removeAttribute(attr.name)
        continue
      }
      if (name === 'href') {
        if (!isSafeUrl(attr.value)) {
          child.removeAttribute(attr.name)
        }
        continue
      }
      if (name === 'target') {
        const val = attr.value.trim().toLowerCase()
        if (val !== '_blank' && val !== '_self') {
          child.removeAttribute(attr.name)
        }
        continue
      }
      if (name === 'width' || name === 'height' || name === 'colspan' || name === 'rowspan' || name === 'start') {
        if (!/^\d{1,5}$/.test(attr.value.trim())) {
          child.removeAttribute(attr.name)
        }
        continue
      }
      if (name === 'style') {
        const safeStyle = sanitizeStyleValue(attr.value)
        if (safeStyle === '') {
          child.removeAttribute(attr.name)
        } else if (safeStyle !== attr.value) {
          child.setAttribute(attr.name, safeStyle)
        }
      }
    }

    if (tag === 'A' && child.getAttribute('target') === '_blank') {
      child.setAttribute('rel', 'noopener noreferrer')
    }

    sanitizeElementTree(child, allowedImageOrigins)
  }
}

export function sanitizeHtmlFragment(
  html: string,
  { allowedImageOrigins = [] }: Pick<StreamContentOptions, 'allowedImageOrigins'> = {},
): HTMLElement {
  // Template contents stay inert while untrusted image sources are filtered.
  const template = document.createElement('template')
  template.innerHTML = html
  sanitizeElementTree(template.content, allowedImageOrigins)
  const body = template.content.ownerDocument.createElement('body')
  body.appendChild(template.content)
  return body
}

function escapeTrailingLessThan(text: string): string {
  return text.replace(/</g, '&lt;')
}

/**
 * Splits `accumulated` into a safe `renderable` HTML prefix and a `pending`
 * trailing incomplete `<...` tag (if any) so partial tags like `<sp` or `<`
 * are never fed prematurely to the HTML parser.
 */
function splitIncompleteTagTail(accumulated: string): { renderable: string; pending: string } {
  let i = 0
  const len = accumulated.length

  while (i < len) {
    const lt = accumulated.indexOf('<', i)
    if (lt === -1) {
      return { renderable: accumulated, pending: '' }
    }

    if (lt === len - 1) {
      return { renderable: accumulated.slice(0, lt), pending: accumulated.slice(lt) }
    }

    const nextChar = accumulated[lt + 1]
    const isTagLike = /[a-zA-Z/?!]/.test(nextChar)
    if (!isTagLike) {
      i = lt + 1
      continue
    }

    let j = lt + 2
    let quote: '"' | "'" | null = null
    let closed = false

    while (j < len) {
      const ch = accumulated[j]
      if (quote !== null) {
        if (ch === quote) {
          quote = null
        }
      } else if (ch === '"' || ch === "'") {
        quote = ch
      } else if (ch === '>') {
        closed = true
        break
      }
      j += 1
    }

    if (!closed) {
      return { renderable: accumulated.slice(0, lt), pending: accumulated.slice(lt) }
    }

    i = j + 1
  }

  return { renderable: accumulated, pending: '' }
}

export class HtmlStreamBuffer {
  private readonly decoder = new TextDecoder('utf-8', { fatal: false })
  private raw = ''
  private renderable = ''
  private pending = ''
  private finished = false

  push(chunk: string | Uint8Array): string {
    if (this.finished) {
      return this.renderable
    }
    const text = typeof chunk === 'string'
      ? chunk
      : this.decoder.decode(chunk, { stream: true })
    if (text === '') {
      return this.renderable
    }
    this.raw += text
    const split = splitIncompleteTagTail(this.raw)
    this.renderable = split.renderable
    this.pending = split.pending
    return this.renderable
  }

  finish(): string {
    if (this.finished) {
      return this.renderable
    }
    this.finished = true
    const tail = this.decoder.decode()
    if (tail !== '') {
      this.raw += tail
    }
    const split = splitIncompleteTagTail(this.raw)
    this.renderable = split.pending !== ''
      ? split.renderable + escapeTrailingLessThan(split.pending)
      : split.renderable
    this.pending = ''
    return this.renderable
  }

  getRenderable(): string {
    return this.renderable
  }

  getPending(): string {
    return this.pending
  }

  getRaw(): string {
    return this.raw
  }
}

export interface StreamContentOptions {
  from: number
  to: number
  format?: VaulterAiFormat
  allowedImageOrigins?: string[]
  marks?: readonly Mark[]
  addToHistory?: boolean
  extraMeta?: Record<string, unknown>
}

export class StreamContent {
  private static nextId = 1

  private readonly editor: Editor
  private readonly streamId: string
  private readonly format: VaulterAiFormat
  private readonly allowedImageOrigins: string[]
  private readonly marks: readonly Mark[]
  private readonly addToHistory: boolean
  private readonly extraMeta: Record<string, unknown>
  private readonly buffer = new HtmlStreamBuffer()

  private anchorFrom: number
  private anchorTo: number
  private pendingMapping = new Mapping()
  private lastRendered = ''
  private hasWritten = false
  private destroyed = false

  private readonly onTransaction = ({ transaction }: { transaction: Transaction }): void => {
    if (this.destroyed) {
      return
    }
    if (transaction.getMeta(STREAM_CONTENT_META) === this.streamId) {
      return
    }
    if (transaction.docChanged) {
      this.pendingMapping.appendMapping(transaction.mapping)
    }
  }

  constructor(editor: Editor, options: StreamContentOptions) {
    this.editor = editor
    this.streamId = `stream-${StreamContent.nextId++}`
    this.format = options.format ?? 'rich-text'
    this.allowedImageOrigins = options.allowedImageOrigins ?? []
    this.marks = options.marks ?? []
    this.addToHistory = options.addToHistory ?? false
    this.extraMeta = options.extraMeta ?? {}
    this.anchorFrom = Math.max(0, Math.min(editor.state.doc.content.size, options.from))
    this.anchorTo = Math.max(this.anchorFrom, Math.min(editor.state.doc.content.size, options.to))

    this.editor.on('transaction', this.onTransaction)
  }

  getMappedRange(): { from: number; to: number } {
    const docSize = this.editor.state.doc.content.size
    const mappedFrom = this.pendingMapping.map(this.anchorFrom, 1)
    const mappedTo = this.anchorFrom === this.anchorTo
      ? mappedFrom
      : this.pendingMapping.map(this.anchorTo, -1)

    const from = Math.max(0, Math.min(docSize, mappedFrom))
    const to = Math.max(from, Math.min(docSize, mappedTo))
    return { from, to }
  }

  getRawText(): string {
    return this.buffer.getRaw()
  }

  push(chunk: string | Uint8Array): boolean {
    if (this.destroyed || this.editor.isDestroyed) {
      return false
    }
    if (this.format === 'plain-text') {
      const decoded = typeof chunk === 'string'
        ? chunk
        : new TextDecoder('utf-8', { fatal: false }).decode(chunk, { stream: true })
      const prev = this.buffer.getRaw()
      this.buffer.push(decoded)
      const next = this.buffer.getRaw()
      if (next === prev && this.hasWritten) {
        return false
      }
      return this.applyContent(next)
    }

    const renderable = this.buffer.push(chunk)
    if (renderable === this.lastRendered) {
      return false
    }
    if (renderable === '' && !this.hasWritten) {
      return false
    }
    return this.applyContent(renderable)
  }

  finish(): { from: number; to: number } {
    if (this.destroyed || this.editor.isDestroyed) {
      return this.getMappedRange()
    }
    if (this.format === 'rich-text') {
      const finalHtml = this.buffer.finish()
      if (finalHtml !== this.lastRendered && (finalHtml !== '' || this.hasWritten)) {
        this.applyContent(finalHtml)
      }
    }
    return this.getMappedRange()
  }

  destroy(): void {
    if (this.destroyed) {
      return
    }
    this.destroyed = true
    this.editor.off('transaction', this.onTransaction)
  }

  buildSlice(content: string): Slice | null {
    const schema = this.editor.schema
    if (this.format === 'plain-text') {
      if (content === '') {
        return Slice.empty
      }
      const lines = content.split(/\r?\n/)
      if (lines.length === 1) {
        const textNode = schema.text(lines[0], this.marks.length > 0 ? [...this.marks] : undefined)
        return new Slice(Fragment.from(textNode), 0, 0)
      }
      const paragraphType = schema.nodes.paragraph
      if (!paragraphType) {
        return new Slice(Fragment.from(schema.text(content)), 0, 0)
      }
      const blocks = lines.map((line) =>
        line === ''
          ? paragraphType.create()
          : paragraphType.create(null, schema.text(line, this.marks.length > 0 ? [...this.marks] : undefined)),
      )
      return new Slice(Fragment.fromArray(blocks), 1, 1)
    }

    const sanitized = sanitizeHtmlFragment(content, { allowedImageOrigins: this.allowedImageOrigins })
    const parsed = PMDOMParser.fromSchema(schema).parseSlice(sanitized, { preserveWhitespace: true })
    if (parsed.size === 0 && content.trim() !== '') {
      return null
    }
    return parsed
  }

  static buildRichSlice(
    schema: Editor['schema'],
    content: string,
    allowedImageOrigins: readonly string[] = [],
  ): { slice: Slice | null; text: string } {
    const sanitized = sanitizeHtmlFragment(content, { allowedImageOrigins: [...allowedImageOrigins] })
    const text = sanitized.textContent ?? ''
    const parsed = PMDOMParser.fromSchema(schema).parseSlice(sanitized, { preserveWhitespace: true })
    return {
      slice: parsed.size === 0 && content.trim() !== '' ? null : parsed,
      text,
    }
  }

  private applyContent(content: string): boolean {
    const slice = this.buildSlice(content)
    if (!slice) {
      return false
    }

    const { from, to } = this.getMappedRange()
    const tr = this.editor.state.tr
    tr.setMeta(STREAM_CONTENT_META, this.streamId)
    tr.setMeta('addToHistory', this.addToHistory)
    for (const [key, val] of Object.entries(this.extraMeta)) {
      tr.setMeta(key, val)
    }

    tr.replace(from, to, slice)
    this.editor.view.dispatch(tr)

    this.anchorFrom = tr.mapping.map(from, -1)
    this.anchorTo = Math.max(this.anchorFrom, tr.mapping.map(to, 1))
    this.pendingMapping = new Mapping()
    this.lastRendered = content
    this.hasWritten = true
    return true
  }
}

function isReadableStream(value: unknown): value is ReadableStream<Uint8Array | string> {
  return typeof value === 'object' && value !== null && typeof (value as ReadableStream).getReader === 'function'
}

function isAsyncIterable(value: unknown): value is AsyncIterable<string | Uint8Array> {
  return typeof value === 'object' && value !== null && Symbol.asyncIterator in value
}

export async function consumeTextOrSseStream(
  source: VaulterAiStreamResult,
  options: {
    signal?: AbortSignal
    isSse?: boolean
    onChunk: (chunk: string) => void
  },
): Promise<void> {
  if (typeof source === 'string') {
    if (!options.signal?.aborted && source !== '') {
      options.onChunk(source)
    }
    return
  }

  const decoder = new TextDecoder('utf-8', { fatal: false })
  let sseBuffer = ''

  const processSse = (flush: boolean): void => {
    let normalized = sseBuffer.replace(/\r\n/g, '\n')
    while (true) {
      const boundary = normalized.indexOf('\n\n')
      if (boundary === -1) {
        break
      }
      const block = normalized.slice(0, boundary)
      normalized = normalized.slice(boundary + 2)
      emitSseBlock(block)
    }
    if (flush && normalized.trim() !== '') {
      emitSseBlock(normalized)
      normalized = ''
    }
    sseBuffer = normalized
  }

  const emitSseBlock = (block: string): void => {
    let eventName = 'message'
    const dataLines: string[] = []
    for (const rawLine of block.split('\n')) {
      const line = rawLine.endsWith('\r') ? rawLine.slice(0, -1) : rawLine
      if (line === '' || line.startsWith(':')) continue
      const colon = line.indexOf(':')
      const field = colon === -1 ? line : line.slice(0, colon)
      let val = colon === -1 ? '' : line.slice(colon + 1)
      if (val.startsWith(' ')) val = val.slice(1)
      if (field === 'event') eventName = val || 'message'
      else if (field === 'data') dataLines.push(val)
    }
    if (dataLines.length === 0) return
    const rawData = dataLines.join('\n')
    if (rawData === '[DONE]') return
    try {
      const parsed = JSON.parse(rawData) as Record<string, unknown>
      if (eventName === 'error') {
        const msg = typeof parsed.message === 'string' ? parsed.message : 'AI stream error.'
        throw new Error(msg)
      }
      const delta = parsed.text ?? parsed.html ?? parsed.delta ?? parsed.chunk ?? parsed.response
      if (typeof delta === 'string' && delta !== '') {
        options.onChunk(delta)
      }
    } catch (err) {
      if (err instanceof Error && eventName === 'error') {
        throw err
      }
      options.onChunk(rawData)
    }
  }

  const pushDecoded = (rawChunk: string | Uint8Array): void => {
    const text = typeof rawChunk === 'string'
      ? rawChunk
      : decoder.decode(rawChunk, { stream: true })
    if (text === '') return
    if (options.isSse) {
      sseBuffer += text
      processSse(false)
    } else {
      options.onChunk(text)
    }
  }

  if (isReadableStream(source)) {
    const reader = source.getReader()
    try {
      while (!options.signal?.aborted) {
        const { done, value } = await reader.read()
        if (done) {
          const tail = decoder.decode()
          if (options.isSse) {
            sseBuffer += tail
            processSse(true)
          } else if (tail !== '') {
            options.onChunk(tail)
          }
          break
        }
        if (value !== undefined) {
          pushDecoded(value)
        }
      }
    } finally {
      if (options.signal?.aborted) {
        await reader.cancel().catch(() => undefined)
      }
    }
    return
  }

  if (isAsyncIterable(source)) {
    for await (const chunk of source) {
      if (options.signal?.aborted) break
      pushDecoded(chunk)
    }
    if (!options.signal?.aborted) {
      const tail = decoder.decode()
      if (options.isSse) {
        sseBuffer += tail
        processSse(true)
      } else if (tail !== '') {
        options.onChunk(tail)
      }
    }
  }
}
