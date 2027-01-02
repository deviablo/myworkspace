<!-- The background stays light because that is how almost every recipient sees it -->
<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import Icon from '../components/Icon.vue'
import { drawing, toast } from '../api'
import { TextColor, TextSize } from '../editor/look'
import LookMenu from '../editor/LookMenu.vue'
import { t } from '../i18n'

const html = defineModel<string>({ required: true })
const props = defineProps<{ readonly?: boolean }>()
const emit = defineEmits<{ blur: [] }>()

const editor = useEditor({
  content: html.value,
  editable: !props.readonly,
  extensions: [
    StarterKit.configure({ heading: false, code: false, codeBlock: false, horizontalRule: false, blockquote: false, bulletList: false, orderedList: false, listItem: false, listKeymap: false,
      link: { openOnClick: false, autolink: true, defaultProtocol: 'https', protocols: ['mailto', 'tel'] } }),
    Image.configure({ inline: false, allowBase64: true }), TextColor, TextSize,
  ],
  editorProps: {
    attributes: { class: 'sigtext', 'aria-label': t('settings.signature'), ...(props.readonly ? {} : { role: 'textbox', 'aria-multiline': 'true' }) },
    handlePaste: (_v, e) => take(e.clipboardData?.files), handleDrop: (_v, e) => take((e as DragEvent).dataTransfer?.files),
  },
  onUpdate: ({ editor: ed }) => { html.value = ed.isEmpty ? '' : ed.getHTML() },
  onBlur: () => emit('blur'),
})
watch(html, (v) => { const ed = editor.value; if (ed && v !== (ed.isEmpty ? '' : ed.getHTML())) ed.commands.setContent(v || '', { emitUpdate: false }) })
onBeforeUnmount(() => editor.value?.destroy())

const look = ref(false)
const tb = (cmd: (c: any) => any) => cmd(editor.value!.chain().focus()).run()
/** Buttons must not take the selection away from the text */
const keep = (e: MouseEvent) => { if (!(e.target as HTMLElement).closest('input, label')) e.preventDefault() }

const link = ref<string | null>(null)
function openLink() { look.value = false; link.value = link.value === null ? editor.value!.getAttributes('link').href ?? '' : null }
function saveLink() {
  const ed = editor.value!, raw = link.value!.trim(); link.value = null
  if (!raw) { ed.chain().focus().extendMarkRange('link').unsetLink().run(); return }
  const url = /^(https?:\/\/|mailto:|tel:)/i.test(raw) ? raw : /^[^\s@/]+@[^\s@/]+$/.test(raw) ? 'mailto:' + raw : /^\+?[\d\s()/-]{5,}$/.test(raw) ? 'tel:' + raw.replace(/[^\d+]/g, '') : 'https://' + raw
  if (ed.state.selection.empty && !ed.isActive('link')) ed.chain().focus().insertContent({ type: 'text', text: raw, marks: [{ type: 'link', attrs: { href: url } }] }).run()
  else ed.chain().focus().extendMarkRange('link').setLink({ href: url }).run()
}

// Stored at twice the resolution shown
const WIDTHS = [['notes.sizeSmall', 110], ['notes.normal', 170], ['notes.sizeLarge', 250]] as const
const picker = ref<HTMLInputElement>()
const logo = computed(() => { let r: null | { pos: number; w: number; h: number } = null; editor.value?.state.doc.descendants((n, pos) => { if (n.type.name === 'image') r = { pos, w: Number(n.attrs.width) || 170, h: Number(n.attrs.height) || 60 } }); return r as null | { pos: number; w: number; h: number } })
function take(list?: FileList | null): boolean { const f = [...(list ?? [])].find((x) => x.type.startsWith('image/')); if (!f) return false; insert(f); return true }
function picked(e: Event) { const i = e.target as HTMLInputElement, f = i.files?.[0]; i.value = ''; if (f) insert(f) }
async function insert(f: File) {
  try {
    const img = await createImageBitmap(f).catch(() => drawing(f)), iw = img.width || 500, ih = img.height || 200
    let src = '', w = 0, h = 0
    for (const wide of [500, 340, 220]) {
      const k = Math.min(1, wide / iw, 300 / ih)
      w = Math.max(1, Math.round(iw * (/svg/.test(f.type) ? Math.min(wide / iw, 300 / ih) : k))); h = Math.max(1, Math.round(w * ih / iw))
      const c = document.createElement('canvas'); c.width = w; c.height = h
      const g = c.getContext('2d')!; g.imageSmoothingQuality = 'high'; g.drawImage(img, 0, 0, w, h)
      src = c.toDataURL(f.type === 'image/jpeg' ? 'image/jpeg' : 'image/png', 0.9)
      if (src.length < 200_000) break
    }
    if (src.length > 260_000) throw new Error()
    const ed = editor.value!, at = logo.value, width = Math.min(170, w)
    if (at) ed.chain().deleteRange({ from: at.pos, to: at.pos + 1 }).run()
    ed.chain().insertContentAt(at ? Math.min(at.pos, ed.state.doc.content.size) : ed.state.doc.content.size, { type: 'image', attrs: { src, alt: f.name.replace(/\.[^.]+$/, ''), width, height: Math.max(1, Math.round(width * h / w)) } }).run()
  } catch { toast(t('settings.badImage')) }
}
function resize(w: number) { const at = logo.value!; editor.value!.chain().setNodeSelection(at.pos).updateAttributes('image', { width: w, height: Math.max(1, Math.round(w * at.h / at.w)) }).run() }
const top = computed(() => logo.value?.pos === 0)
function place(up: boolean) {
  const ed = editor.value!, at = logo.value!, node = ed.state.doc.nodeAt(at.pos)
  if (!node || up === top.value) return
  // Empty lines at the end are not part of the text, otherwise there would be a gap above the logo
  const tr = ed.state.tr.delete(at.pos, at.pos + node.nodeSize)
  while (!up && tr.doc.childCount > 1 && tr.doc.lastChild!.isTextblock && !tr.doc.lastChild!.content.size) tr.delete(tr.doc.content.size - tr.doc.lastChild!.nodeSize, tr.doc.content.size)
  ed.view.dispatch(tr.insert(up ? 0 : tr.doc.content.size, node))
}
function dropLogo() { const at = logo.value!; editor.value!.chain().focus().deleteRange({ from: at.pos, to: at.pos + 1 }).run() }
</script>

<template>
  <div class="sigbox" :class="{ ro: readonly }">
    <div v-if="editor && !readonly" class="sigbar" role="toolbar" :aria-label="t('notes.format')" @mousedown="keep">
      <button type="button" class="ntb nb" :class="{ on: editor.isActive('bold') }" :title="t('notes.bold')" :aria-label="t('notes.bold')" :aria-pressed="editor.isActive('bold')" @click="tb((c) => c.toggleBold())">{{ t('notes.boldLetter') }}</button>
      <button type="button" class="ntb ni" :class="{ on: editor.isActive('italic') }" :title="t('notes.italic')" :aria-label="t('notes.italic')" :aria-pressed="editor.isActive('italic')" @click="tb((c) => c.toggleItalic())">{{ t('notes.italicLetter') }}</button>
      <button type="button" class="ntb nc" :class="{ on: look }" :title="t('notes.look')" :aria-label="t('notes.look')" :aria-expanded="look" @click="look = !look; link = null">A</button>
      <button type="button" class="ntb" :class="{ on: link !== null || editor.isActive('link') }" :title="t('notes.link')" :aria-label="t('notes.link')" @click="openLink"><Icon name="link" /></button>
      <button type="button" class="ntb siglogo" :title="t('settings.logo')" @click="picker?.click()"><Icon name="image" />{{ t('settings.logo') }}</button>
      <input ref="picker" type="file" accept="image/*" hidden @change="picked">
      <div v-if="look" class="sigrow"><LookMenu :editor="editor" sizes own /></div>
      <div v-if="link !== null" class="sigrow"><input v-model="link" class="inp" :placeholder="t('settings.linkTo')" :aria-label="t('settings.linkTo')" @keydown.enter.prevent="saveLink" @keydown.esc.stop="link = null"><button type="button" class="btn" @click="saveLink">{{ t('notes.apply') }}</button></div>
      <div v-if="logo" class="sigrow"><div class="lks" role="group" :aria-label="t('settings.logoPlace')"><button type="button" :class="{ on: top }" :aria-pressed="top" @click="place(true)">{{ t('settings.logoTop') }}</button><button type="button" :class="{ on: !top }" :aria-pressed="!top" @click="place(false)">{{ t('settings.logoBottom') }}</button></div><i class="sigsep"></i><div class="lks" role="group" :aria-label="t('settings.logoSize')"><button v-for="[name, w] in WIDTHS" :key="w" type="button" :class="{ on: logo.w === w }" @click="resize(w)">{{ t(name) }}</button></div><button type="button" class="ntb" :title="t('settings.logoRemove')" :aria-label="t('settings.logoRemove')" @click="dropLogo"><Icon name="x" /></button></div>
    </div>
    <EditorContent :editor="editor" />
  </div>
</template>
