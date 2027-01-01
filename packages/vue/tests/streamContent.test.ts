import { describe, expect, it } from 'vitest'
import { Editor } from '@tiptap/core'
import StarterKit from '@tiptap/starter-kit'
import * as Y from 'yjs'
import { prosemirrorToYXmlFragment, ySyncPlugin } from '@tiptap/y-tiptap'
import { HtmlStreamBuffer, sanitizeHtmlFragment, StreamContent } from '../src'

describe('StreamContent & HtmlStreamBuffer', () => {
  it('buffers incomplete <span and < tags across chunks without corrupting output', () => {
    const editor = new Editor({
      extensions: [StarterKit],
      content: '<p>Payment in 15 days.</p>',
    })

    const stream = new StreamContent(editor, {
      from: 12,
      to: 14,
      format: 'rich-text',
    })

    // Chunk 1 ends with incomplete "<span"
    const wrote1 = stream.push('30 <sp')
    expect(wrote1).toBe(true)
    expect(editor.getText()).toContain('Payment in 30  days.')
    expect(editor.getText()).not.toContain('<sp')

    // Chunk 2 completes the tag and adds bold
    stream.push('an class="note"><strong>net</strong></span>')
    stream.finish()

    expect(editor.getText()).toContain('Payment in 30 net days.')
    const json = JSON.stringify(editor.getJSON())
    expect(json).toContain('"type":"bold"')

    stream.destroy()
    editor.destroy()
  })

  it('flushes trailing literal < on finish() and decodes multibyte UTF-8 split across chunks', () => {
    const buffer = new HtmlStreamBuffer()
    const bytes = new TextEncoder().encode('30 ✅')
    for (let i = 0; i < bytes.length; i += 2) {
      buffer.push(bytes.slice(i, i + 2))
    }
    expect(buffer.finish()).toBe('30 ✅')

    const literalBuf = new HtmlStreamBuffer()
    expect(literalBuf.push('value <')).toBe('value ')
    expect(literalBuf.getPending()).toBe('<')
    expect(literalBuf.finish()).toBe('value &lt;')
  })

  it('replaces images with literal alt text by default, including same-origin images', () => {
    const sanitized = sanitizeHtmlFragment(
      '<img src="https://evil.test/p?q=SECRET" alt="Diagram">'
      + '<img src="/api/search?q=SECRET" alt="&lt;b&gt;caption&lt;/b&gt;">',
    )
    expect(sanitized.querySelector('img')).toBeNull()
    expect(sanitized.children.length).toBe(0)
    expect(sanitized.textContent).toBe('Diagram<b>caption</b>')
  })

  it('keeps only images from explicitly listed origins and strips alternate sources', () => {
    const sanitized = sanitizeHtmlFragment(
      '<p><img src="https://cdn.example.com/a.png" srcset="https://evil.test/b.png">'
      + '<img src="https://evil.test/p?q=SECRET">'
      + '<img src="https://cdn.example.com.evil.test/a.png" alt=""></p>',
      { allowedImageOrigins: ['https://cdn.example.com'] },
    )
    expect(sanitized.innerHTML).toBe('<p><img src="https://cdn.example.com/a.png"></p>')
  })

  it('rejects non-HTTP image schemes even with an allowed origin', () => {
    const sanitized = sanitizeHtmlFragment(
      '<img src="javascript:alert(1)"><img src="data:image/svg+xml,%3Csvg%3E">'
      + '<img src="blob:https://cdn.example.com/id">',
      { allowedImageOrigins: ['https://cdn.example.com', 'null'] },
    )
    expect(sanitized.querySelector('img')).toBeNull()
  })

  it('strips XSS tags, event handlers, javascript: URLs, and dangerous styles', () => {
    const sanitized = sanitizeHtmlFragment(
      '<p onclick="alert(1)">Safe</p>'
      + '<script>alert("xss")</script>'
      + '<iframe src="javascript:alert(1)"></iframe>'
      + '<svg onload="alert(1)"></svg>'
      + '<img src="x" onerror="alert(1)" />'
      + '<a href="  JaVaScRiPt:alert(1)">badlink</a>'
      + '<span style="background:expression(alert(1))">styled</span>',
    )

    const html = sanitized.innerHTML.toLowerCase()
    expect(html).not.toContain('<script')
    expect(html).not.toContain('alert(')
    expect(html).not.toContain('<iframe')
    expect(html).not.toContain('<svg')
    expect(html).not.toContain('onerror')
    expect(html).not.toContain('onclick')
    expect(html).not.toContain('javascript:')
    expect(html).not.toContain('expression(')
    expect(sanitized.textContent).toContain('Safe')
    expect(sanitized.textContent).toContain('badlink')
    expect(sanitized.textContent).toContain('styled')
  })

  it('blocks CSS escape tricks, data/vbscript URLs, unlisted tags, and enforces rel on target=_blank', () => {
    const sanitized = sanitizeHtmlFragment(
      '<details open ontoggle="alert(1)"><summary>Summary</summary><p>Visible</p></details>'
      + '<math><mtext><img src="data:image/svg+xml,<svg onload=alert(1)>"></mtext></math>'
      + '<a href="data:text/html,<script>alert(1)</script>">data-html</a>'
      + '<a href="vbscript:msgbox(1)">vbs</a>'
      + '<a href="https://example.com" target="_blank">safe-link</a>'
      + '<span style="color: red; background-image: u\\72 l(https://evil.test/x); width: expr\\65 ssion(alert(1))">escaped</span>'
      + '<span style="color: #123456; font-weight: 700">clean-style</span>',
    )

    const html = sanitized.innerHTML.toLowerCase()
    expect(html).not.toContain('<details')
    expect(html).not.toContain('ontoggle')
    expect(html).not.toContain('<math')
    expect(html).not.toContain('data:text/html')
    expect(html).not.toContain('data:image/svg+xml')
    expect(html).not.toContain('vbscript:')
    expect(html).not.toContain('evil.test')
    expect(html).not.toContain('expression')
    expect(sanitized.textContent).toContain('Visible')
    expect(sanitized.textContent).toContain('clean-style')

    const safeLink = sanitized.querySelector('a[href="https://example.com"]')
    expect(safeLink?.getAttribute('rel')).toBe('noopener noreferrer')

    const cleanStyle = Array.from(sanitized.querySelectorAll('span')).find((el) => el.textContent === 'clean-style')
    expect(cleanStyle?.getAttribute('style')).toBe('color: #123456; font-weight: 700')
  })

  it('maps insertion range through concurrent local edits and remote Yjs edits', () => {
    const ydoc = new Y.Doc()
    const fragment = ydoc.getXmlFragment('default')

    const seed = new Editor({
      extensions: [StarterKit],
      content: '<p>Payment in 15 days.</p><p>Independent clause.</p>',
    })
    prosemirrorToYXmlFragment(seed.state.doc, fragment)
    seed.destroy()

    const editor = new Editor({ extensions: [StarterKit] })
    editor.registerPlugin(ySyncPlugin(fragment))

    const stream = new StreamContent(editor, {
      from: 12,
      to: 14,
      format: 'rich-text',
    })

    stream.push('3')
    expect(editor.getText()).toContain('Payment in 3 days.')

    // Concurrent local edit BEFORE the streaming range
    editor.commands.insertContentAt(1, 'PRE ')
    // Concurrent remote Yjs edit in second paragraph
    const remoteDoc = new Y.Doc()
    Y.applyUpdate(remoteDoc, Y.encodeStateAsUpdate(ydoc))
    const remoteFrag = remoteDoc.getXmlFragment('default')
    const secondP = remoteFrag.get(1) as Y.XmlElement
    const secondText = secondP.get(0) as Y.XmlText
    secondText.insert(secondText.length, ' REMOTE')
    Y.applyUpdate(ydoc, Y.encodeStateAsUpdate(remoteDoc))

    // Finish stream
    stream.push('0')
    const finalRange = stream.finish()

    expect(editor.getText()).toContain('PRE Payment in 30 days.')
    expect(editor.getText()).toContain('Independent clause. REMOTE')
    expect(finalRange.to).toBeGreaterThan(finalRange.from)

    stream.destroy()
    editor.destroy()
  })
})
