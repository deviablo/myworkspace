// Text colour and size in notes and signatures. Only the name is stored; the stylesheet picks the shade for light and dark.
import { Mark, type Editor } from '@tiptap/core'
import type { Key } from '../i18n'

export const COLORS: [string, Key][] = [['', 'notes.colorNone'], ['gray', 'notes.colorGray'], ['red', 'notes.colorRed'], ['orange', 'notes.colorOrange'], ['green', 'notes.colorGreen'], ['blue', 'notes.colorBlue'], ['purple', 'notes.colorPurple']]
export const SIZES: [string, Key][] = [['small', 'notes.sizeSmall'], ['', 'notes.normal'], ['large', 'notes.sizeLarge']]

const mark = (name: string, attr: string) => Mark.create({
  name,
  addAttributes: () => ({ v: { default: '', parseHTML: (el: HTMLElement) => el.getAttribute(attr) ?? '', renderHTML: (a: { v?: string }) => (a.v ? { [attr]: a.v, ...(a.v[0] === '#' ? { style: `color:${a.v}` } : {}) } : {}) } }),
  parseHTML: () => [{ tag: `span[${attr}]` }],
  renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, 0],
})
export const TextColor = mark('tone', 'data-color')
export const TextSize = mark('scale', 'data-size')

export const lookOf = (ed: Editor, name: 'tone' | 'scale'): string => (ed.isActive(name) ? ed.getAttributes(name).v ?? '' : '')
export function setLook(ed: Editor, name: 'tone' | 'scale', v: string) {
  const c = ed.chain().focus()
  if (v) c.setMark(name, { v }).run(); else c.unsetMark(name, { extendEmptyMarkRange: true }).run()
}
