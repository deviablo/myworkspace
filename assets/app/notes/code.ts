import type { Editor } from '@tiptap/core'
import CodeBlock from '@tiptap/extension-code-block'
import { t } from '../i18n'
import { ICONS } from '../icons'
import { copy } from '../settings/ui'

export const CodeArea = CodeBlock.extend({
  addNodeView() {
    return ({ node }) => {
      let text = node.textContent
      const dom = document.createElement('div'), pre = document.createElement('pre'), contentDOM = document.createElement('code'), button = document.createElement('button')
      dom.className = 'ncode'
      // Otherwise phones turn -- into a dash and capitalise the first letter
      for (const [k, v] of [['spellcheck', 'false'], ['autocorrect', 'off'], ['autocapitalize', 'off'], ['translate', 'no']]) pre.setAttribute(k, v)
      button.type = 'button'; button.className = 'ib'; button.contentEditable = 'false'; button.title = t('notes.codeCopy')
      button.setAttribute('aria-label', button.title)
      button.innerHTML = `<span class="ic"><svg viewBox="0 0 24 24" aria-hidden="true">${ICONS.copy}</svg></span>`
      button.addEventListener('mousedown', (e) => e.preventDefault())
      button.addEventListener('click', () => copy(text, 'settings.copied'))
      pre.append(contentDOM); dom.append(pre, button)
      return {
        dom, contentDOM,
        update: (n) => { if (n.type.name !== 'codeBlock') return false; text = n.textContent; return true },
        stopEvent: (e) => button.contains(e.target as Node),
        ignoreMutation: (m) => !contentDOM.contains(m.target),
      }
    }
  },
}).configure({ enableTabIndentation: true, tabSize: 4 })

/** Selected paragraphs become one block together, not one each */
export function toggleCode(ed: Editor) {
  const { $from, $to, from, to } = ed.state.selection
  if ($from.sameParent($to) && $from.parent.type.name === 'codeBlock') {
    // One paragraph per line, indentation kept as non-breaking spaces
    const lines = $from.parent.textContent.split('\n').map((l) => l.replace(/^[ \t]+/, (x) => x.replace(/\t/g, '    ').replace(/ /g, '\u00a0')))
    ed.chain().focus().insertContentAt({ from: $from.before(), to: $from.after() }, lines.map((l) => ({ type: 'paragraph', content: l ? [{ type: 'text', text: l }] : [] }))).run()
    return
  }
  if (ed.isActive('codeBlock') || $from.sameParent($to) || $from.depth !== 1 || $to.depth !== 1) { ed.chain().focus().toggleCodeBlock().run(); return }
  const text = ed.state.doc.textBetween($from.start(), $to.end(), '\n', '\n'), at = { from: $from.before(), to: $to.after() }
  if (from === to) return
  ed.chain().focus().insertContentAt(at, { type: 'codeBlock', content: text ? [{ type: 'text', text }] : [] }).run()
}
