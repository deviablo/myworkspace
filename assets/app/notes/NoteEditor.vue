<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import { TableKit } from '@tiptap/extension-table'
import { Placeholder } from '@tiptap/extensions'
import Icon from '../components/Icon.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { TextColor } from '../editor/look'
import { CodeArea, toggleCode } from './code'
import LookMenu from '../editor/LookMenu.vue'
import type { NoteRef } from './types'

const props = defineProps<{ modelValue: string; readonly?: boolean; noteId: number; notes: NoteRef[] }>()
const emit = defineEmits<{ 'update:modelValue': [string]; typing: [boolean]; files: [File[]]; open: [number] }>()

const focused = ref(false)
let blurTimer = 0
function setFocus(on: boolean) {
  window.clearTimeout(blurTimer)
  if (on) { focused.value = true; emit('typing', true); return }
  blurTimer = window.setTimeout(() => { focused.value = false; blocks.value = false; look.value = false; emit('typing', false) }, 120)
}

const editor = useEditor({
  content: props.modelValue,
  editable: !props.readonly,
  extensions: [
    StarterKit.configure({ heading: { levels: [2, 3] }, code: false, codeBlock: false, horizontalRule: false, blockquote: false,
      link: { openOnClick: false, autolink: true, defaultProtocol: 'https', protocols: ['mailto'], HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' } } }),
    Image.configure({ inline: false }),
    TextColor, CodeArea,
    TableKit.configure({ table: { resizable: false } }),
    Placeholder.configure({ placeholder: t('notes.write') }),
  ],
  editorProps: {
    attributes: { class: 'ntext', 'aria-label': t('notes.note') },
    handlePaste: (_v, e) => take(e.clipboardData?.files) || pasteNote(e.clipboardData?.getData('text/plain') ?? ''),
    handleKeyDown: (_v, e) => sugKey(e),
    handleDOMEvents: { mousedown: (_v, e) => { if (!linkedNote(e)) return false; e.preventDefault(); return true }, click: (_v, e) => follow(e) },
    handleDrop: (_v, e) => { if (!take((e as DragEvent).dataTransfer?.files)) return false; e.preventDefault(); return true },
  },
  onUpdate: ({ editor: ed }) => {
    const html = ed.isEmpty ? '' : ed.getHTML()
    // The editor adds an empty line after a table on the first click, that is not an edit
    if (html !== props.modelValue + '<p></p>') emit('update:modelValue', html)
    suggest()
  },
  onSelectionUpdate: () => suggest(),
  onFocus: () => setFocus(true),
  onBlur: () => { setFocus(false); sug.value = null },
})
const vv = window.visualViewport
onBeforeUnmount(() => { window.clearTimeout(blurTimer); if (focused.value) emit('typing', false); editor.value?.destroy() })

// Takes over outside content without counting it as an edit
watch(() => props.modelValue, (v) => { const ed = editor.value; if (ed && v !== (ed.isEmpty ? '' : ed.getHTML())) ed.commands.setContent(v || '', { emitUpdate: false }) })
watch(() => props.readonly, (r) => editor.value?.setEditable(!r))
function selection(): string {
  const ed = editor.value, s = getSelection()
  if (!ed || !s || s.isCollapsed || !ed.view.dom.contains(s.anchorNode)) return ''
  const { from, to } = ed.state.selection
  return ed.state.doc.textBetween(from, to, '\n', '\n').trim()
}
defineExpose({ selection, focus: () => { const ed = editor.value; if (!ed) return; ed.view.focus(); ed.commands.setTextSelection(1) } })

const block = () => { const ed = editor.value; return !ed ? 'p' : ed.isActive('heading', { level: 2 }) ? 'h2' : ed.isActive('heading', { level: 3 }) ? 'h3' : 'p' }
function setBlock(v: string) {
  const c = editor.value?.chain().focus(); if (!c) return
  if (v === 'p') c.setParagraph().run(); else c.setHeading({ level: v === 'h2' ? 2 : 3 }).run()
}

/** 0 if the address is not a note in this workspace */
function noteOf(url: string): number {
  const u = url.trim(), m = /^\/notes\/(\d{1,18})$/.exec(u.startsWith(location.origin + '/') ? u.slice(location.origin.length) : u)
  return m ? Number(m[1]) : 0
}
const nameOf = (n: NoteRef) => n.title.trim() || t('general.untitled')
function match(q: string, max = 6): NoteRef[] {
  const s = q.trim().toLowerCase(), at = (n: NoteRef) => nameOf(n).toLowerCase().indexOf(s)
  return props.notes.filter((n) => n.id !== props.noteId && n.id > 0 && at(n) >= 0).sort((a, b) => (s ? Number(at(a) > 0) - Number(at(b) > 0) : 0)).slice(0, max)
}
function linkedNote(e: Event): number {
  const m = e as MouseEvent, a = (e.target as HTMLElement).closest?.('a')
  return a && m.button === 0 ? noteOf(a.getAttribute('href') ?? '') : 0
}
function follow(e: MouseEvent): boolean {
  const id = linkedNote(e)
  if (!id) return false
  e.preventDefault()
  if (e.ctrlKey || e.metaKey) window.open('/notes/' + id, '_blank', 'noopener'); else emit('open', id)
  return true
}
const textWith = (text: string, href: string) => [{ type: 'text', text, marks: [{ type: 'link', attrs: { href } }] }, { type: 'text', text: ' ' }]
function linkTo(n: NoteRef) {
  const ed = editor.value!, href = '/notes/' + n.id
  if (ed.state.selection.empty && !ed.isActive('link')) ed.chain().focus().insertContent(textWith(nameOf(n), href)).run()
  else ed.chain().focus().extendMarkRange('link').setLink({ href }).run()
}
function pasteNote(text: string): boolean {
  if (editor.value?.isActive('codeBlock')) return false
  const id = noteOf(text), n = id && props.notes.find((x) => x.id === id)
  if (!n) return false
  linkTo(n)
  return true
}
const sug = ref<null | { from: number; to: number; items: NoteRef[]; i: number; at: Record<string, string> }>(null)
let shut = -1
function suggest() {
  const ed = editor.value, s = ed?.state.selection
  // In code "[[" occurs naturally, e.g. in shell scripts
  const m = ed?.isEditable && s?.empty && !s.$from.parent.type.spec.code && s.$from.parent.isTextblock ? /\[\[([^[\]]{0,60})$/.exec(s.$from.parent.textBetween(0, s.$from.parentOffset, undefined, '\ufffc')) : null
  if (!ed || !m) { sug.value = null; shut = -1; return }
  const from = s!.from - m[0].length
  if (from === shut) return
  const c = ed.view.coordsAtPos(from), top = vv?.offsetTop ?? 0, bottom = top + (vv?.height ?? innerHeight), w = Math.min(320, innerWidth - 24)
  const at: Record<string, string> = { left: Math.max(12, Math.min(c.left, innerWidth - w - 12)) + 'px', width: w + 'px' }
  if (bottom - c.bottom < 300 && c.top - top > bottom - c.bottom) at.bottom = innerHeight - c.top + 4 + 'px'; else at.top = c.bottom + 4 + 'px'
  sug.value = { from, to: s!.from, items: match(m[1]), i: 0, at }
}
function pick(n: NoteRef) {
  const x = sug.value!
  sug.value = null
  editor.value!.chain().focus().insertContentAt({ from: x.from, to: x.to }, textWith(nameOf(n), '/notes/' + n.id)).run()
}
function sugKey(e: KeyboardEvent): boolean {
  const x = sug.value
  if (!x) return false
  if (e.key === 'Escape') { shut = x.from; sug.value = null; e.stopPropagation(); return true }
  if (!x.items.length) return false
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { x.i = (x.i + (e.key === 'ArrowDown' ? 1 : -1) + x.items.length) % x.items.length; return true }
  if (e.key === 'Enter' || e.key === 'Tab') { pick(x.items[x.i]); return true }
  return false
}
const away = () => { if (sug.value) suggest() }
onMounted(() => window.addEventListener('scroll', away, true))
onBeforeUnmount(() => window.removeEventListener('scroll', away, true))

const ln = ref<null | { url: string }>(null)
const isUrl = (s: string) => /^(https?:\/\/|mailto:|\/)/i.test(s) || (!/\s/.test(s) && /[.@:]/.test(s))
const hits = computed(() => (ln.value ? match(ln.value.url, 5) : []))
function choose(n: NoteRef) { ln.value = null; linkTo(n) }
function openLink() { const ed = editor.value; if (!ed) return; const h: string = ed.getAttributes('link').href ?? ''; ln.value = { url: noteOf(h) ? location.origin + '/notes/' + noteOf(h) : h } }
function saveLink() {
  const ed = editor.value!, raw = ln.value!.url.trim()
  if (raw && !isUrl(raw)) {
    if (hits.value.length) { choose(hits.value[0]); return }
    if (/\s/.test(raw)) { toast(t('notes.noMatch')); return }
  }
  ln.value = null
  if (!raw) { ed.chain().focus().extendMarkRange('link').unsetLink().run(); return }
  const id = noteOf(raw)
  if (id) { linkTo(props.notes.find((n) => n.id === id) ?? { id, title: raw }); return }
  const url = /^(https?:\/\/|mailto:)/i.test(raw) ? raw : raw.includes('@') && !raw.includes('/') ? 'mailto:' + raw : 'https://' + raw
  if (ed.state.selection.empty && !ed.isActive('link')) ed.chain().focus().insertContent({ type: 'text', text: raw, marks: [{ type: 'link', attrs: { href: url } }] }).run()
  else ed.chain().focus().extendMarkRange('link').setLink({ href: url }).run()
}

const picker = ref<HTMLInputElement>()
const uploading = ref(false)
const imageFile = (files?: FileList | null) => [...(files ?? [])].find((f) => /^image\/(jpeg|png|gif|webp)$/.test(f.type)) ?? null
async function shrink(f: File): Promise<string> {
  const read = () => new Promise<string>((res, rej) => { const r = new FileReader(); r.onload = () => res(String(r.result)); r.onerror = rej; r.readAsDataURL(f) })
  if (f.type === 'image/gif' || f.size < 600 * 1024) return read()
  const bmp = await createImageBitmap(f)
  const k = Math.min(1, 2000 / Math.max(bmp.width, bmp.height))
  const c = document.createElement('canvas'); c.width = Math.round(bmp.width * k); c.height = Math.round(bmp.height * k)
  c.getContext('2d')!.drawImage(bmp, 0, 0, c.width, c.height); bmp.close()
  return c.toDataURL(f.type === 'image/png' && k === 1 ? 'image/png' : 'image/jpeg', 0.86)
}
async function upload(f: File) {
  if (uploading.value) return
  uploading.value = true
  try {
    const r = await api<{ src: string }>('POST', `/api/notes/${props.noteId}/images`, { image: await shrink(f) })
    editor.value?.chain().focus().setImage({ src: r.src, alt: f.name.replace(/\.[^.]+$/, '') }).run()
  } catch (e: any) { toast(e.message || t('notes.badImage')) } finally { uploading.value = false }
}
function take(list?: FileList | null): boolean {
  if (!list?.length) return false
  const img = imageFile(list), rest = [...list].filter((f) => f !== img)
  if (img) upload(img)
  if (rest.length) emit('files', rest)
  return true
}
const clip = ref<HTMLInputElement>()
function attach(e: Event) { const i = e.target as HTMLInputElement, l = [...(i.files ?? [])]; i.value = ''; if (l.length) emit('files', l) }
function picked(e: Event) { const i = e.target as HTMLInputElement; const f = imageFile(i.files); i.value = ''; if (f) upload(f) }

const tb = (cmd: (c: any) => any) => cmd(editor.value!.chain().focus()).run()
// Toolbar buttons must not take the focus from the text (it would close the keyboard on phones)
const keep = (e: MouseEvent) => { if (!(e.target as HTMLElement).closest('select')) e.preventDefault() }
const blocks = ref(false)
const look = ref(false)
const BLOCKS = [['p', 'notes.normal'], ['h2', 'notes.heading'], ['h3', 'notes.subheading']] as const
function done() { editor.value?.commands.blur(); (document.activeElement as HTMLElement | null)?.blur() }
</script>

<template>
  <div class="ned" :class="{ ro: readonly, typing: focused }">
    <div v-if="editor && !readonly" class="ntools" role="toolbar" :aria-label="t('notes.format')" @mousedown="keep">
      <button type="button" class="ntb naa" :class="{ on: blocks }" :title="t('notes.block')" @click="blocks = !blocks; look = false">Aa</button>
      <span class="nsep"></span>
      <button type="button" class="ntb nb" :class="{ on: editor.isActive('bold') }" :title="t('notes.bold')" :aria-label="t('notes.bold')" :aria-pressed="editor.isActive('bold')" @click="tb((c) => c.toggleBold())">{{ t('notes.boldLetter') }}</button>
      <button type="button" class="ntb ni" :class="{ on: editor.isActive('italic') }" :title="t('notes.italic')" :aria-label="t('notes.italic')" :aria-pressed="editor.isActive('italic')" @click="tb((c) => c.toggleItalic())">{{ t('notes.italicLetter') }}</button>
      <button type="button" class="ntb nu" :class="{ on: editor.isActive('underline') }" :title="t('notes.underline')" :aria-label="t('notes.underline')" :aria-pressed="editor.isActive('underline')" @click="tb((c) => c.toggleUnderline())">U</button>
      <button type="button" class="ntb ns" :class="{ on: editor.isActive('strike') }" :title="t('notes.strike')" :aria-label="t('notes.strike')" :aria-pressed="editor.isActive('strike')" @click="tb((c) => c.toggleStrike())">S</button>
      <button type="button" class="ntb nc" :class="{ on: look || editor.isActive('tone') }" :title="t('notes.color')" :aria-label="t('notes.color')" :aria-expanded="look" @click="look = !look; blocks = false">A</button>
      <span class="nsep"></span>
      <button type="button" class="ntb" :class="{ on: editor.isActive('bulletList') }" :title="t('notes.bullets')" :aria-label="t('notes.bullets')" @click="tb((c) => c.toggleBulletList())"><Icon name="list" /></button>
      <button type="button" class="ntb" :class="{ on: editor.isActive('orderedList') }" :title="t('notes.numbers')" :aria-label="t('notes.numbers')" @click="tb((c) => c.toggleOrderedList())"><Icon name="olist" /></button>
      <span class="nsep"></span>
      <button type="button" class="ntb" :class="{ on: editor.isActive('link') }" :title="t('notes.link')" :aria-label="t('notes.link')" @click="openLink"><Icon name="link" /></button>
      <button type="button" class="ntb" :title="t('notes.image')" :aria-label="t('notes.image')" :disabled="uploading" @click="picker?.click()"><span v-if="uploading" class="spin"></span><Icon v-else name="image" /></button>
      <button type="button" class="ntb" :class="{ on: editor.isActive('codeBlock') }" :title="t('notes.code')" :aria-label="t('notes.code')" :aria-pressed="editor.isActive('codeBlock')" @click="toggleCode(editor)"><Icon name="code" /></button>
      <button type="button" class="ntb" :title="t('mail.attach')" :aria-label="t('mail.attach')" @click="clip?.click()"><Icon name="clip" /></button>
      <button type="button" class="ntb" :class="{ on: editor.isActive('table') }" :title="t('notes.table')" :aria-label="t('notes.table')" @click="tb((c) => c.insertTable({ rows: 3, cols: 3, withHeaderRow: true }))"><Icon name="table" /></button>
      <span class="nfill"></span>
      <button type="button" class="ndone" @click="done">{{ t('notes.ready') }}</button>
      <div v-if="blocks" class="nbks" role="menu" :aria-label="t('notes.block')">
        <button v-for="[v, l] in BLOCKS" :key="v" type="button" class="nbk" :class="['nbk-' + v, { on: block() === v }]" role="menuitemradio" :aria-checked="block() === v" @click="setBlock(v); blocks = false">{{ t(l) }}</button>
      </div>
      <div v-if="look" class="nbks nlook"><LookMenu :editor="editor" /></div>
      <input ref="picker" type="file" accept="image/jpeg,image/png,image/gif,image/webp" hidden @change="picked">
      <input ref="clip" type="file" multiple hidden @change="attach">
    </div>
    <div v-if="editor && !readonly && focused && editor.isActive('table')" class="nttable" role="toolbar" :aria-label="t('notes.table')">
      <button type="button" class="btn sm" @click="tb((c) => c.addRowAfter())">{{ t('notes.addRow') }}</button>
      <button type="button" class="btn sm" @click="tb((c) => c.addColumnAfter())">{{ t('notes.addColumn') }}</button>
      <button type="button" class="btn sm" @click="tb((c) => c.deleteRow())">{{ t('notes.delRow') }}</button>
      <button type="button" class="btn sm" @click="tb((c) => c.deleteColumn())">{{ t('notes.delColumn') }}</button>
      <button type="button" class="btn sm dest" @click="tb((c) => c.deleteTable())">{{ t('notes.delTable') }}</button>
    </div>
    <EditorContent :editor="editor" class="nedc" />
  </div>

  <p class="vh" role="status">{{ sug ? (sug.items.length ? nameOf(sug.items[sug.i]) : t('notes.noMatch')) : '' }}</p>
  <Teleport to="body">
    <div v-if="sug" class="sugbox nsug" role="listbox" :aria-label="t('general.notes')" :style="sug.at" @mousedown.prevent>
      <button v-for="(n, i) in sug.items" :key="n.id" type="button" role="option" tabindex="-1" :aria-selected="i === sug.i" :class="{ on: i === sug.i }" @click="pick(n)"><Icon name="note" /><span class="w"><b>{{ nameOf(n) }}</b></span></button>
      <p v-if="!sug.items.length">{{ t('notes.noMatch') }}</p>
    </div>
  </Teleport>
  <AppDialog v-if="ln" :title="t('notes.link')" :action="t('notes.apply')" @close="ln = null" @act="saveLink">
    <label class="field" style="margin-bottom:0"><span>{{ t('notes.address') }}</span><input v-model="ln.url" class="inp" :placeholder="t('notes.addressHint')" @keydown.enter.prevent="saveLink"><small class="help">{{ t('notes.unlink') }}</small></label>
    <div v-if="hits.length" class="nhits sugbox" role="group" :aria-label="t('general.notes')"><button v-for="n in hits" :key="n.id" type="button" @click="choose(n)"><Icon name="note" /><span class="w"><b>{{ nameOf(n) }}</b></span></button></div>
  </AppDialog>
</template>
