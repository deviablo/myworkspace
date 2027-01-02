<!-- Saved while typing; whoever starts writing has the note to themselves until they leave it -->
<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import AppDialog from '../components/AppDialog.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PageHead from '../components/PageHead.vue'
import PersonFace from '../components/PersonFace.vue'
import { api, ApiError, avStyle, state, toast } from '../api'
import { copy } from '../settings/ui'
import { onChange } from '../changes'
import { t } from '../i18n'
import { inlineDate, shortDate } from '../i18n/format'
import { loadPeople, team } from '../people'
import { phoneScreen } from '../screen'
import { keep as unhidden, settle } from '../undo'
import { goTask } from '../tasks/go'
import TaskDialog from '../tasks/TaskDialog.vue'
import NoteEditor from './NoteEditor.vue'
import NoteFiles from './NoteFiles.vue'
import type { NoteItem, NoteTask } from './types'

const router = useRouter(), route = useRoute()
const list = ref<NoteItem[]>([]), trash = ref<NoteItem[]>([])
const bin = ref(false)
const mq = phoneScreen, phone = ref(mq.matches)
const onMq = () => { phone.value = mq.matches }
const person = (id: number | null) => team.find((p) => p.id === id)
const first = (id: number | null) => person(id)?.name.split(' ')[0] ?? ''

let version = 0
async function load() {
  const v = ++version
  const [l, b] = await Promise.all([api<NoteItem[]>('GET', '/api/notes'), api<NoteItem[]>('GET', '/api/notes/trash')])
  if (v !== version) return
  list.value = l
  trash.value = b
  if (bin.value && !b.length) bin.value = false
  const n = cur.value, x = n && l.find((y) => y.id === n.id)
  if (n && x) Object.assign(n, { all: x.all, with: x.with, shared: x.shared, pinned: x.pinned })
}
const ready = ref(false)
const offs = [onChange('notes', () => { load().catch(() => {}) }, () => !state.single), onChange('tasks', () => { loadTasks() })]
onMounted(async () => {
  mq.addEventListener('change', onMq)
  loadPeople()
  try { await load(); await show(wanted()) } catch (e) { toast((e as Error).message) } finally { ready.value = true }
})
onUnmounted(() => { mq.removeEventListener('change', onMq); offs.forEach((f) => f()) })
const wanted = () => Number(route.params.id) || 0
/** On the way to another area: the target, until the navigation is finished or aborted */
let off: object | null = null
const offRouter = router.afterEach((to) => { if (off === to) { off = null; sync() } })
onUnmounted(offRouter)
/** Acts like the back button, so the history does not pile up */
function toList() { if (!gone.value && String(history.state?.back ?? '').startsWith('/notes')) router.back(); else leave() }
async function show(id: number) {
  if (!id || id === cur.value?.id) return
  opening.value++
  try {
    if (!list.value.some((x) => x.id === id)) await load()
    const n = list.value.find((x) => x.id === id)
    if (!n) toast(t('notes.gone'))
    else if (await leave()) { bin.value = false; await open(n) }
  } catch (e) { toast((e as Error).message) } finally { opening.value-- }
}
const go = (id: number) => router.push('/notes/' + id)
async function copyLink() { await copy(location.origin + '/notes/' + cur.value!.id, 'calendar.linkCopied') }
function sync() {
  if (off || opening.value || !ready.value || route.query.new || !route.path.startsWith('/notes')) return
  const n = cur.value, to = n && n.id > 0 && !gone.value ? '/notes/' + n.id : '/notes'
  if (route.path !== to) router[phone.value && n && route.path === '/notes' ? 'push' : 'replace'](to)
}

const groups = computed(() => {
  if (bin.value) return [{ key: 'bin', name: '', items: trash.value }]
  const l = [...list.value].sort((a, b) => b.updatedAt.localeCompare(a.updatedAt) || b.id - a.id), part = (n: NoteItem) => (n.pinned ? 'pinned' : state.single || (n.mine && !n.shared) ? 'mine' : 'shared')
  return ([['pinned', t('notes.pinned')], ['mine', t(state.single ? 'notes.all' : 'notes.mine')], ['shared', t('notes.shared')]] as const).map(([key, name]) => ({ key, name, items: l.filter((n) => part(n) === key) })).filter((g) => g.items.length)
})
const shown = computed(() => groups.value.flatMap((g) => g.items))
function faces(n: NoteItem) {
  const l = [n.owner, ...(n.all ? team.map((p) => p.id) : n.with).filter((id) => id !== n.owner)].map(person).filter((p) => !!p)
  const max = phone.value ? 3 : 4
  return { list: l.slice(0, l.length > max ? max - 1 : max), more: l.length > max ? l.length - max + 1 : 0 }
}
function shareText(n: NoteItem): string {
  if (!n.mine) return t('notes.by', { name: first(n.owner) })
  if (n.all) return t('notes.forAll')
  return !n.with.length ? t('notes.private') : n.with.length > 3 ? t('notes.withN', { n: n.with.length }) : t('notes.withWhom', { names: n.with.map(first).filter(Boolean).join(', ') })
}
function rowKey(e: KeyboardEvent, n: NoteItem) {
  if (e.key === 'Enter' || e.key === ' ') open(n)
  else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { const l = [...document.querySelectorAll<HTMLElement>('.nrow')]; l[l.indexOf(e.currentTarget as HTMLElement) + (e.key === 'ArrowDown' ? 1 : -1)]?.focus() }
  else return
  e.preventDefault()
}

const cur = ref<NoteItem | null>(null)
const title = ref(''), body = ref('')
const dirty = ref(false)
interface Text { title: string; body: string }
/** State on the server; lost: what last failed in transit but may have arrived after all */
let base: Text = { title: '', body: '' }, lost: Text | null = null
const failed = ref('')
const titleEl = ref<HTMLInputElement>()
const editor = ref<InstanceType<typeof NoteEditor>>()
const plain = (html: string) => { const d = new DOMParser().parseFromString(html.replace(/<\/(p|h2|h3|li|td|th)>/g, ' $&'), 'text/html'); return (d.body.textContent ?? '').replace(/\s+/g, ' ').trim() }
const locked = computed(() => !!cur.value?.editing)
/** Decided by the note, not the view: only what is really in the bin can be deleted for good */
const gone = computed(() => cur.value?.left !== undefined)
const fixed = computed(() => gone.value || locked.value || (cur.value?.id ?? 0) < 0)
let timer = 0, since = 0, applying = false
const mine = (): Text => ({ title: title.value, body: body.value })
const same = (a: Text, b: Text) => a.title === b.title && a.body === b.body

function fill(n: NoteItem | null) { window.clearTimeout(timer); applying = true; if (n?.files) n.files = unhidden('file', n.files); cur.value = n; title.value = n?.title ?? ''; body.value = n?.body ?? ''; dirty.value = false; failed.value = ''; base = mine(); lost = null; since = 0; nextTick(() => { applying = false }) }
const opening = ref(0)
/** The latest open or switch wins; an older response no longer counts */
let turn = 0
async function open(n: NoteItem) {
  if (cur.value?.id === n.id) return
  const my = ++turn, at = bin.value ? 'trash/' : ''
  opening.value++
  try {
    if (!(await leave()) || my !== turn) return
    if (n.id < 0) { fill({ ...n, body: `<p>${n.preview ?? ''}</p>` }); return }
    const x = await api<NoteItem>('GET', `/api/notes/${at}${n.id}`)
    if (my === turn) fill(x)
  } catch (e) { if (my === turn) toast((e as Error).message); load().catch(() => {}) } finally { opening.value-- }
}
let picking = false
async function pickFirst() {
  if (!ready.value || picking || opening.value || phone.value || cur.value || !shown.value.length) return
  picking = true
  try { await open(shown.value[0]) } finally { picking = false }
}
watch(() => [ready.value, phone.value, cur.value?.id ?? 0, shown.value.map((n) => n.id).join()], () => { pickFirst() }, { flush: 'post' })

const ask = ref<null | ((go: boolean) => void)>(null)
const mayLose = () => new Promise<boolean>((go) => { ask.value = go }).finally(() => { ask.value = null })
/** Releases the lock. Files just removed are really deleted first, otherwise the next person's lock could get in the way */
async function release(n: NoteItem) { if (n.shared) await settle('/api/notes-files/'); api('POST', `/api/notes/${n.id}/release`, undefined, 1).catch(() => {}) }
/** Window closed: release it for the others at once, otherwise it would stay locked for another five minutes */
function closing() {
  const n = cur.value
  if (n && n.id > 0 && !gone.value && !n.editing) fetch(`/api/notes/${n.id}/release`, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'X-Workspace': '1' } }).catch(() => {})
}
async function leave(): Promise<boolean> {
  const n = cur.value
  if (!n || n.id < 0 || gone.value) { fill(null); return true }
  if (!(await save())) {
    if (!(await mayLose())) return false
    release(n)
  } else if (cur.value !== n) return true
  else if (n.mine && !n.shared && !title.value.trim() && !plain(body.value) && !body.value.includes('<img') && !n.files?.length && !filesEl.value?.busy()) {
    await settle('/api/notes-files/')
    list.value = list.value.filter((x) => x.id !== n.id)
    api('DELETE', `/api/notes/${n.id}`).catch(() => {})
  } else release(n)
  fill(null)
  return true
}
onBeforeRouteLeave((to) => { off = to; return leave() })
watch(() => [cur.value?.id, opening.value, ready.value, gone.value], sync, { flush: 'post' })
watch(() => route.params.id, async () => {
  if (off || !ready.value) return
  const id = wanted()
  if (id) await show(id)
  else if (phone.value && cur.value && !gone.value && !opening.value) await leave()
  sync()
})

watch([title, body], () => {
  if (applying || !cur.value || fixed.value) return
  dirty.value = true
  // Shortly after typing, every three seconds while writing continuously: the others see early that someone is writing
  since ||= Date.now()
  window.clearTimeout(timer)
  timer = window.setTimeout(save, Math.max(0, Math.min(700, since + 3000 - Date.now())))
})
let running: Promise<void> | null = null
async function save(): Promise<boolean> {
  window.clearTimeout(timer)
  const n = cur.value
  while (running) await running
  if (!n || cur.value !== n || !dirty.value) return true
  running = put(n).finally(() => { running = null })
  await running
  return cur.value !== n || !dirty.value
}
async function put(n: NoteItem) {
  const sent = mine()
  since = 0
  try {
    const r = await api<{ version: number; updatedAt: string }>('PATCH', `/api/notes/${n.id}`, { ...sent, version: n.version, ...(bye ? { done: true } : {}) }, 1)
    if (cur.value === n) done(n, sent, r)
  } catch (e) {
    if (cur.value !== n) return
    const status = e instanceof ApiError ? e.status : 0, now = e instanceof ApiError ? e.data?.note as NoteItem | undefined : undefined
    if (status === 404) {
      const kept = failed.value || much() ? await keep(null) : ''
      if (cur.value === n) fill(null)
      toast(kept ? t('notes.copyGone', { title: kept }) : t('notes.gone')); load().catch(() => {})
      return
    }
    if (now) {
      // The response got lost, but the text had arrived: continue from there
      if (lost && now.updatedBy === state.me.id && now.title === lost.title.trim() && plain(now.body ?? '') === plain(lost.body)) { n.version = now.version; lost = null; await put(n); return }
      const kept = failed.value || much() ? await keep(n.id) : ''
      if (cur.value !== n) return
      fill(now); toast(kept ? t('notes.copyKept', { title: kept }) : (e as Error).message)
      return
    }
    if (!status) lost = sent
    failed.value = status === 422 ? (e as Error).message : t('notes.retry')
    timer = window.setTimeout(save, 5000)
  }
}
function done(n: NoteItem, sent: Text, r: { version: number; updatedAt: string }) {
  failed.value = ''; lost = null; base = sent
  dirty.value = !same(mine(), sent)
  const now = { version: r.version, updatedAt: r.updatedAt, updatedBy: state.me.id, updatedByName: first(state.me.id), title: sent.title.trim() }
  Object.assign(n, now)
  const item = list.value.find((x) => x.id === n.id)
  if (item) Object.assign(item, now, { preview: plain(sent.body).slice(0, 140) })
}
/** More than a few characters or an image not on the server yet */
function much(): boolean {
  const a = plain(base.body), b = plain(body.value), pics = (h: string) => h.split('<img').length
  let i = 0, k = 0
  while (i < a.length && i < b.length && a[i] === b[i]) i++
  while (k < a.length - i && k < b.length - i && a[a.length - 1 - k] === b[b.length - 1 - k]) k++
  return b.length - i - k >= 40 || pics(body.value) > pics(base.body)
}
/** Keeps the own text as a new note; from: note whose images are copied along. Returns "" on failure. */
async function keep(from: number | null): Promise<string> {
  const x = mine(), name = t('notes.copyOf', { title: x.title.trim().slice(0, 170) || t('general.untitled') })
  try {
    if (from) await api('POST', `/api/notes/${from}/copy`, { title: name, body: x.body })
    else { const c = await api<NoteItem>('POST', '/api/notes', { title: name }); await api('PATCH', `/api/notes/${c.id}`, { body: x.body, version: c.version }); await api('POST', `/api/notes/${c.id}/release`) }
    load().catch(() => {})
    return name
  } catch { return '' }
}
async function refresh() {
  const n = cur.value
  if (!n || n.id < 0 || gone.value || dirty.value || running || document.visibilityState !== 'visible') return
  try {
    const fresh = await api<NoteItem>('GET', `/api/notes/${n.id}?poll=1`, undefined, 1)
    fresh.links = n.links
    if (cur.value?.id !== n.id || dirty.value || running) return
    if (fresh.version !== n.version || !!fresh.editing !== !!n.editing) fill(fresh)
    else n.files = unhidden('file', fresh.files ?? [])
  } catch (e) { if (e instanceof ApiError && e.status === 404 && cur.value?.id === n.id) { fill(null); load().catch(() => {}) } }
}
let poll = 0
let bye = false
const unload = (e: BeforeUnloadEvent) => { if (dirty.value) { bye = true; save().finally(() => { bye = false }) } if (dirty.value || filesEl.value?.busy()) e.preventDefault() }
onMounted(() => { poll = window.setInterval(refresh, 4000); window.addEventListener('beforeunload', unload); window.addEventListener('pagehide', closing) })
onUnmounted(() => { window.clearInterval(poll); window.clearTimeout(timer); window.removeEventListener('beforeunload', unload); window.removeEventListener('pagehide', closing) })

async function create() {
  opening.value++; turn++
  try {
    if (!(await leave())) return
    bin.value = false
    const n = await api<NoteItem>('POST', '/api/notes', { title: '' })
    list.value = [{ ...n, preview: '' }, ...list.value]
    fill(n)
  } catch (e) { toast((e as Error).message); return } finally { opening.value-- }
  nextTick(() => titleEl.value?.focus())
}
const meta = computed(() => {
  const n = cur.value
  if (!n) return ''
  const when = inlineDate(n.updatedAt)
  return n.updatedBy !== state.me.id && n.updatedByName ? t('notes.changedBy', { when, name: n.updatedByName }) : t('notes.changed', { when })
})
function toText(e: KeyboardEvent) { if (!fixed.value && !cur.value?.tasks?.length) { e.preventDefault(); editor.value?.focus() } }
const typing = ref(false)
watch(typing, (on) => document.body.classList.toggle('ntyping', on))
onUnmounted(() => document.body.classList.remove('ntyping'))

async function pin() {
  const n = cur.value!, on = !n.pinned
  try {
    await api('PUT', `/api/notes/${n.id}/pin`, { on })
    n.pinned = on
    const item = list.value.find((x) => x.id === n.id); if (item) item.pinned = on
  } catch (e) { toast((e as Error).message) }
}

const filesEl = ref<InstanceType<typeof NoteFiles>>()
const over = ref(false)
const canDrop = (e: DragEvent) => !fixed.value && !!e.dataTransfer?.types.includes('Files')
function dragOver(e: DragEvent) { if (canDrop(e)) { e.preventDefault(); over.value = true } }
function dragLeave(e: DragEvent) { if (!(e.currentTarget as HTMLElement).contains(e.relatedTarget as Node | null)) over.value = false }
function dropped(e: DragEvent) {
  over.value = false
  // Dropped in the text, the editor has already taken them
  if (e.defaultPrevented || !canDrop(e)) return
  e.preventDefault()
  filesEl.value?.add([...(e.dataTransfer?.files ?? [])])
}

async function toggleBin() { opening.value++; turn++; try { if (await leave()) bin.value = !bin.value } finally { opening.value-- } }
async function remove() {
  const n = cur.value!
  if ((!(await save()) && !(await mayLose())) || cur.value !== n) return
  try {
    await settle('/api/notes-files/')
    const r = await api<{ trash: boolean }>('DELETE', `/api/notes/${n.id}`)
    list.value = list.value.filter((x) => x.id !== n.id)
    fill(null); load().catch(() => {})
    if (r.trash) toast(t('notes.toTrash'), () => { back(n.id) })
  } catch (e) { toast((e as Error).message) }
}
async function back(id: number) {
  opening.value++; turn++
  try {
    await api('POST', `/api/notes/trash/${id}/restore`)
    if (!(await leave())) return
    bin.value = false
    await load()
    const n = list.value.find((x) => x.id === id); if (n) await open(n)
    toast(t('notes.restored'))
  } catch (e) { toast((e as Error).message) } finally { opening.value-- }
}
const kill = ref(false), busy = ref(false)
async function killNow() {
  busy.value = true
  try { await api('DELETE', `/api/notes/trash/${cur.value!.id}`); trash.value = trash.value.filter((x) => x.id !== cur.value!.id); fill(null); toast(t('notes.killed')); await load() } catch (e) { toast((e as Error).message) } finally { busy.value = false; kill.value = false }
}

const sh = ref<null | { mode: 'private' | 'some' | 'all'; ids: number[]; busy: boolean }>(null)
function openShare() { const n = cur.value!; sh.value = { mode: n.all ? 'all' : n.with.length ? 'some' : 'private', ids: [...n.with], busy: false } }
function togglePerson(id: number) { const s = sh.value!, i = s.ids.indexOf(id); if (i >= 0) s.ids.splice(i, 1); else s.ids.push(id) }
const others = computed(() => team.filter((p) => p.id !== state.me.id))
async function saveShare() {
  const s = sh.value!, n = cur.value!; s.busy = true
  try {
    const r = await api<NoteItem>('PUT', `/api/notes/${n.id}/share`, { all: s.mode === 'all', members: s.mode === 'some' ? s.ids : [] })
    const now = { all: r.all, with: r.with, shared: r.shared }
    Object.assign(n, now)
    const item = list.value.find((x) => x.id === n.id); if (item) Object.assign(item, now)
    toast(t(r.shared ? 'notes.isShared' : 'notes.isPrivate')); sh.value = null
  } catch (e) { toast((e as Error).message) } finally { if (sh.value) sh.value.busy = false }
}

const making = ref<null | { title: string; note: string; origin: { fromNote: number } }>(null)
function asTask() {
  const [a = '', ...rest] = (editor.value?.selection() || title.value).split('\n').map((x) => x.trim()).filter(Boolean)
  // A very long first line does not fit into the title, so the description holds it in full
  making.value = { title: a.slice(0, 200), note: (a.length > 200 ? [a, ...rest] : rest).join('\n').slice(0, 5000), origin: { fromNote: cur.value!.id } }
}
async function loadTasks() {
  const n = cur.value
  if (!n || n.id < 0 || gone.value) return
  const l = await api<NoteTask[]>('GET', `/api/notes/${n.id}/tasks`, undefined, 1).catch(() => null)
  if (l && cur.value === n) n.tasks = l
}
</script>

<template>
  <PageHead v-if="!(phone && cur)" :title="t('general.notes')" :action="t('notes.new')" :loading="!ready" @act="create" />
  <div class="content notes" :class="{ reading: !!cur }">
    <div class="clist">
      <div v-if="bin" class="nbinh"><IconButton icon="back" :title="t('notes.back')" @click="toggleBin" /><b>{{ t('notes.trash') }}</b><HintDot :text="t('notes.trashHint')" /></div>
      <div class="nscroll">
        <template v-for="g in groups" :key="g.key">
          <div v-if="g.name" class="msec">{{ g.name }}</div>
          <div v-for="n in g.items" :key="n.id" class="nrow" :class="{ on: n.id === cur?.id }" role="button" tabindex="0" :aria-current="n.id === cur?.id || undefined" @click="open(n)" @keydown.self="rowKey($event, n)">
            <b>{{ (n.id === cur?.id ? title.trim() : n.title) || t('general.untitled') }}</b>
            <div v-if="n.preview" class="np">{{ n.preview }}</div>
            <div class="nt"><small>{{ bin ? t('notes.left', { n: n.left ?? 0 }) : shortDate(n.updatedAt) }}</small>
              <span v-if="!bin && !state.single && (n.shared || !n.mine)" class="nfaces" :title="shareText(n)"><i v-for="p in faces(n).list" :key="p.id" :style="avStyle(p)">{{ p.name[0] }}</i><i v-if="faces(n).more" class="more">+{{ faces(n).more }}</i></span></div>
          </div>
        </template>
        <div v-if="ready && !shown.length && (phone || bin)" class="empty" style="height:200px"><Icon :name="bin ? 'trash' : 'note'" /><b>{{ t(bin ? 'notes.trashEmpty' : 'notes.none') }}</b></div>
      </div>
      <button v-if="!bin && trash.length" type="button" class="nbin" @click="toggleBin"><Icon name="trash" /><span>{{ t('notes.trash') }}</span><b class="badge">{{ trash.length }}</b></button>
    </div>

    <div v-if="cur" class="cdetail" :class="{ over }" @dragover="dragOver" @dragleave="dragLeave" @drop="dropped">
      <div v-if="!gone || phone" class="nbar">
        <IconButton v-if="phone" icon="back" :title="t('notes.back')" @click="toList" />
        <template v-if="!gone && cur.id > 0">
          <IconButton icon="tack" :class="{ on: cur.pinned }" :title="t(cur.pinned ? 'notes.unpin' : 'notes.pin')" :aria-pressed="cur.pinned" @click="pin" />
          <IconButton v-if="!phone" icon="link" :title="t('notes.copyLink')" @click="copyLink" />
          <IconButton v-if="cur.mine && !locked" icon="trash" :title="t('general.delete')" @click="remove" />
        </template>
        <span class="nfill"></span>
        <component :is="cur.mine ? 'button' : 'span'" v-if="!gone && cur.id > 0 && !state.single" :type="cur.mine ? 'button' : undefined" class="nshare" :title="shareText(cur)" :aria-label="cur.mine ? `${t('notes.share')}: ${shareText(cur)}` : shareText(cur)" @click="cur.mine && openShare()">
          <Icon v-if="cur.mine" name="people" />
          <span class="nfaces"><i v-for="p in faces(cur).list" :key="p.id" :style="avStyle(p)">{{ p.name[0] }}</i><i v-if="faces(cur).more" class="more">+{{ faces(cur).more }}</i></span>
        </component>
        <button v-if="!fixed" type="button" class="btn" @mousedown.prevent @click="asTask"><Icon name="tasks" /> {{ t('mail.asTask') }}</button>
      </div>
      <div v-if="gone" class="tbar" role="status"><span class="tic gray"><Icon name="trash" /></span><div class="w"><b>{{ t('notes.inTrash') }}</b><small>{{ t('notes.left', { n: cur.left ?? 0 }) }}</small></div><div class="tbtns"><button type="button" class="btn" @click="kill = true">{{ t('notes.kill') }}</button><button type="button" class="btn sug" @click="back(cur.id)">{{ t('notes.restore') }}</button></div></div>
      <div v-else-if="failed" class="tbar bad" role="alert"><span class="tic"><Icon name="x" /></span><div class="w"><b>{{ t('notes.notSaved') }}</b><small>{{ failed }}</small></div></div>
      <div v-else-if="cur.editing" class="tbar warn" role="status"><PersonFace v-if="person(cur.editing.id)" :person="person(cur.editing.id)!" /><div class="w"><b>{{ t('notes.writing', { name: cur.editing.name }) }}</b><small>{{ t('notes.writingHint', { name: cur.editing.name }) }}</small></div><span class="pulse"></span></div>
      <div class="nbody">
        <input ref="titleEl" v-model="title" class="ntitle" :placeholder="t('notes.title')" maxlength="200" :readonly="fixed" :aria-label="t('notes.title')" @keydown.enter.prevent="editor?.focus()" @keydown.tab.exact="toText">
        <p class="nmeta">{{ meta }}</p>
        <div v-if="cur.tasks?.length" class="mlinks"><button v-for="x in cur.tasks" :key="x.id" type="button" class="lnk" :class="{ done: x.done }" :title="t('mail.showTask')" @click="goTask(router, x)"><Icon :name="x.done ? 'check' : 'tasks'" />{{ x.title }}</button></div>
        <NoteEditor :key="cur.id" ref="editor" v-model="body" :readonly="fixed" :note-id="cur.id" :notes="list" @open="go" @typing="typing = $event" @files="filesEl?.add($event)" />
        <NoteFiles v-if="cur.id > 0" ref="filesEl" :key="'f' + cur.id" :note="cur" :readonly="fixed" />
        <div v-if="cur.links?.length" class="nlinks"><span>{{ t('notes.linkedIn') }}</span><button v-for="x in cur.links" :key="x.id" type="button" class="lnk" @click="go(x.id)"><Icon name="note" />{{ x.title || t('general.untitled') }}</button></div>
      </div>
    </div>
    <div v-else class="cdetail cidle"><div class="empty"><Icon name="note" /><b>{{ t(ready && !bin && !shown.length ? 'notes.none' : 'notes.noneOpen') }}</b></div></div>
  </div>

  <TaskDialog v-if="making" :task="null" :own="false" :from="making" @close="making = null; loadTasks()" />
  <AppDialog v-if="sh" :title="t('notes.share')" :hint="t('notes.shareHint')" :action="t('general.save')" :busy="sh.busy" :disabled="sh.mode === 'some' && !sh.ids.length" @close="sh = null" @act="saveShare">
    <div class="kinds three">
      <button v-for="[m, icon, name] in ([['private', 'lock', 'notes.private'], ['some', 'user', 'notes.some'], ['all', 'people', 'notes.everyone']] as const)" :key="m" type="button" :class="{ on: sh.mode === m }" :aria-pressed="sh.mode === m" @click="sh.mode = m"><Icon :name="icon" /><span>{{ t(name) }}</span></button>
    </div>
    <p v-if="sh.mode === 'some' && !others.length" class="small muted" style="margin:14px 0 0">{{ t('notes.alone') }}</p>
    <div v-else-if="sh.mode === 'some'" class="field" style="margin:14px 0 0"><span>{{ t('notes.who') }}</span><div class="wsel wselp" :class="{ many: others.length > 3 }" :style="{ '--n': others.length <= 5 ? Math.max(others.length, 1) : Math.min(4, Math.ceil(others.length / 2)) }">
      <button v-for="p in others" :key="p.id" type="button" :class="{ on: sh.ids.includes(p.id) }" :aria-pressed="sh.ids.includes(p.id)" @click="togglePerson(p.id)"><i class="av" :style="avStyle(p)">{{ p.name[0] }}</i>{{ p.name.split(' ')[0] }}<Icon v-if="sh.ids.includes(p.id)" name="check" /></button>
    </div></div>
  </AppDialog>
  <AppDialog v-if="kill && cur" :title="t('notes.killAsk', { title: cur.title || t('general.untitled') })" confirm danger :action="t('notes.kill')" :busy="busy" @close="kill = false" @act="killNow"><p style="margin:0">{{ t('notes.killText') }}</p></AppDialog>
  <AppDialog v-if="ask" :title="t('notes.leaveAsk')" confirm danger :action="t('notes.leave')" :cancel="t('notes.stay')" @close="ask(false)" @act="ask(true)"><p style="margin:0">{{ t('notes.leaveText') }}</p></AppDialog>
</template>
