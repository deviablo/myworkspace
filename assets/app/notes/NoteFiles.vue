<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { fileSize } from '../i18n/format'
import { keep, remove } from '../undo'
import type { NoteFile, NoteItem } from './types'

const props = defineProps<{ note: NoteItem; readonly?: boolean }>()
const MAX = 25 * 1024 * 1024
const up = ref<{ key: number; name: string }[]>([])
const files = computed(() => props.note.files ?? [])
const url = (f: NoteFile) => '/api/notes/files/' + f.id
const viewable = (f: NoteFile) => ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'text/plain'].includes(f.mime)

let key = 0
async function add(list: File[]) {
  const id = props.note.id
  for (const f of list) {
    if (f.size > MAX) { toast(t('mail.fileTooBig', { name: f.name })); continue }
    const x = { key: ++key, name: f.name }
    up.value.push(x)
    const fd = new FormData(); fd.append('file', f)
    try {
      const r = await api<NoteFile>('POST', `/api/notes/${id}/files`, fd, 1)
      if (props.note.id === id && !files.value.some((y) => y.id === r.id)) props.note.files = [...files.value, r]
    } catch (e) { toast((e as Error).message) } finally { up.value = up.value.filter((y) => y.key !== x.key) }
  }
}
async function load(id: number) {
  const l = await api<NoteFile[]>('GET', `/api/notes/${id}/files`, undefined, 1).catch(() => null)
  if (l && props.note?.id === id) props.note.files = keep('file', l)
}
function drop(f: NoteFile) {
  const id = props.note.id
  // A URL of its own, so that further typing does not make the removal final right away
  remove({ url: '/api/notes-files/' + f.id, text: t('notes.fileRemoved'), hides: { file: (x) => x.id === f.id }, reload: () => load(id) })
  props.note.files = keep('file', files.value)
}
function look(f: NoteFile) { window.open(url(f) + '?view=1', '_blank', 'noopener') }
function download(f: NoteFile) { const l = document.createElement('a'); l.href = url(f); l.download = f.name; l.click() }
defineExpose({ add, busy: () => up.value.length > 0 })
</script>

<template>
  <div v-if="files.length || up.length" class="atts nfiles" role="group" :aria-label="t('notes.files')">
    <div v-for="f in files" :key="f.id" class="att"><Icon :name="f.mime.startsWith('image/') ? 'image' : 'doc'" /><div class="w" :title="f.name"><b>{{ f.name }}</b><small>{{ fileSize(f.size) }}</small></div><IconButton v-if="viewable(f)" icon="eye" :title="t('mail.look')" @click="look(f)" /><IconButton icon="download" :title="t('mail.download')" @click="download(f)" /><IconButton v-if="!readonly" icon="x" :title="t('mail.removeFile')" @click="drop(f)" /></div>
    <div v-for="x in up" :key="'u' + x.key" class="att"><span class="spin"></span><div class="w" :title="x.name"><b>{{ x.name }}</b><small>{{ t('mail.uploading') }}</small></div></div>
  </div>
</template>
