<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, type ApiError, state, toast } from '../api'
import { locale, t } from '../i18n'
import { clock, fileSize } from '../i18n/format'
import { addresses, answerTo, compose, type Content, drop, escapeHtml as esc, raise, refreshDrafts, refreshMail, TITLE, type Win } from './compose'
import { accColor, addrLine, colorFor, mail, plain } from './store'
import { suggest, type Suggestion } from './suggest'
import { faceFor, loadPeople } from '../people'

const props = defineProps<{ win: Win; phone: boolean; below?: boolean }>()
const w = props.win
const acc = computed(() => mail.accounts.find((a) => a.id === w.acct))
const box = `/api/mail/${w.acct}`
const c = reactive<Content>({ to: '', cc: '', bcc: '', subject: w.subject ?? '', html: '', files: [], rel: { mode: w.mode, thread: '', uids: [], inReplyTo: '', references: [] } })
const more = ref(false), quoted = ref(false)
const title = computed(() => t(TITLE[c.rel.mode]))
const loading = ref(true), busy = ref(false), err = ref(''), saved = ref('')
const editor = ref<HTMLDivElement>()
const root = ref<HTMLElement>()
const inp = (k: string) => root.value?.querySelector<HTMLInputElement>(`[data-c=${k}]`)

interface Source { html: string; files: Content['files']; subject: string; draft?: { to: string[]; cc: string[]; bcc: string[] } & Content['rel'] }
const source = (folder: string, uid: number, files: boolean) => api<Source>('POST', `${box}/source`, { folder, uid, files })
let signature = ''
const sig = () => signature
const pictures = (h: string) => h.split('<img').length
/** Spacing and line are inline styles so that they reach the recipient too */
const quote = (html: string) => `<blockquote class="quote" style="margin:8px 0 0;padding:0 0 0 12px;border-left:3px solid #d6d4cf;color:#76746e">${html}</blockquote>`
async function prepare() {
  // Writing still works if the signature cannot be loaded
  signature = await api<{ mail: string }>('GET', `${box}/signature?for=mail`).then((r) => r.mail, (e: Error) => { toast(e.message); return '' })
  if (w.content) { Object.assign(c, w.content); return }
  if (w.draft) {
    const s = await source(w.draft.folder, w.draft.uid, true), d = s.draft
    Object.assign(c, { subject: s.subject, html: s.html, files: s.files })
    if (d) Object.assign(c, { to: d.to.join(', '), cc: d.cc.join(', '), bcc: d.bcc.join(', '), rel: { mode: d.mode, thread: d.thread, uids: d.uids, inReplyTo: d.inReplyTo, references: d.references } })
    return
  }
  const m = w.src?.messages[w.src.messages.length - 1]
  if (!m || !w.src) { c.to = w.to ? w.to + ', ' : ''; c.html = (w.html ?? '') + (sig() ? `<br><br>${sig()}` : ''); return }
  const forward = w.mode === 'forward', base = m.subject.replace(/^((re|aw|wg|fw|fwd)\s*:\s*)+/i, '')
  c.subject = (forward ? t('mail.fwd') : 'Re:') + ' ' + base
  if (!forward) {
    const { to, others } = answerTo(m)
    c.to = to.map(addrLine).join(', ')
    if (w.mode === 'replyall') c.cc = others.map(addrLine).join(', ')
    c.rel = { mode: w.mode, thread: w.src.thread, uids: w.src.messages.filter((x) => x.folder === 'INBOX').map((x) => x.uid), inReplyTo: m.messageId, references: [...m.references, m.messageId] }
  }
  const s = await source(m.folder, m.uid, forward), d = new Date(m.date)
  c.files = s.files
  const day = d.toLocaleDateString(locale(), { day: '2-digit', month: '2-digit', year: 'numeric' })
  const head = forward ? `<div>———— ${esc(t('mail.fwdHead'))} ————<br>${esc(t('mail.from'))}: ${esc(m.from)} &lt;${esc(m.fromAddr)}&gt;<br>${esc(t('mail.subject'))}: ${esc(m.subject)}</div>` : `<div>${esc(t('mail.quoteHead', { date: day, time: clock(d), name: m.from }))}</div>`
  c.html = `<br><br>${sig() ? sig() + '<br><br>' : ''}${head}${quote(s.html)}`
}
onMounted(async () => {
  try { await prepare() } catch (e) { toast((e as Error).message); drop(w); return }
  more.value = !!(c.cc || c.bcc)
  loading.value = false
  await nextTick()
  if (!editor.value) return
  editor.value!.innerHTML = c.html
  start = snapshot()
  if (w.content) touch()
  if (c.rel.thread && acc.value?.shared) { locking = lock(true); if (!(await locking)) { drop(w); return } }
  if (w.min) return
  if (!c.to) inp('to')?.focus(); else if (!c.subject) inp('subject')?.focus(); else toStart()
})
function toStart() { const el = editor.value!; el.focus(); const r = document.createRange(); r.setStart(el, 0); r.collapse(true); const s = getSelection(); s?.removeAllRanges(); s?.addRange(r); el.scrollTop = 0 }

let locking: Promise<boolean> | null = null
let took = false, beat = 0, active = Date.now()
/** Who else is replying; sending waits until they are done */
const other = ref('')
async function lock(first = false): Promise<boolean> {
  try {
    const r = await api<{ took: boolean; by: number | null }>('POST', `${box}/lock`, { thread: c.rel.thread, mode: first ? 'lock' : 'beat' })
    took ||= r.took; by.value = r.by; other.value = ''
    if (first && r.took) refreshMail(w).catch(() => {})
    // A forgotten window must not hold up the others
    if (first) beat = window.setInterval(() => { if (Date.now() - active < 600_000) lock() }, 30_000)
    return true
  } catch (e) {
    if (first) toast((e as Error).message); else if ((e as ApiError).status === 409) other.value = (e as Error).message
    return !first
  }
}
async function unlock(free: boolean) { window.clearInterval(beat); beat = 0; if (c.rel.thread && acc.value?.shared) await api('POST', `${box}/lock`, { thread: c.rel.thread, mode: 'unlock', free }).catch(() => {}) }
/** Page closed: the others should not have to wait for the lock to expire */
function gone() {
  if (beat) fetch(`${box}/lock`, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'X-Workspace': '1', 'Content-Type': 'application/json' }, body: JSON.stringify({ thread: c.rel.thread, mode: 'unlock', free: took && !w.draft && !w.dirty }) }).catch(() => {})
}
addEventListener('pagehide', gone)
const by = ref<number | null>(null)
const responsible = computed(() => (by.value && by.value !== state.me.id ? acc.value?.team.find((m) => m.id === by.value)?.name.split(' ')[0] : undefined))

let start = '', timer = 0, saving: Promise<void> | null = null
const snapshot = () => [c.to, c.cc, c.bcc, c.subject, editor.value?.innerHTML, ...c.files.map((f) => f.name)].join('\n')
const empty = () => c.rel.mode === 'new' && !c.to.trim() && !c.cc.trim() && !c.bcc.trim() && !c.subject.trim() && !c.files.length && pictures(editor.value?.innerHTML ?? '') <= pictures(sig()) && plain(editor.value?.innerHTML ?? '').replace(plain(sig()), '').trim() === ''
const size = computed(() => c.files.reduce((n, f) => n + f.size, 0))
/** typed: the person did something; otherwise it is a retry */
function touch(typed = true) {
  w.dirty = true; if (typed) active = Date.now()
  // Large attachments are sent along with every save, so save less often
  timer ||= window.setTimeout(() => { timer = 0; save() }, size.value > 2e6 || !typed ? 60_000 : 8_000)
}
const payload = () => ({ to: addresses(c.to), cc: addresses(c.cc), bcc: addresses(c.bcc), subject: c.subject, html: editor.value?.innerHTML ?? '', attachments: c.files.filter((f) => !f.up).map((f) => f.id), ...c.rel })
async function save(): Promise<boolean> {
  window.clearTimeout(timer); timer = 0
  await saving
  if (!w.dirty) return true
  w.dirty = false
  saving = api<{ uid: number | null; folder: string }>('POST', `${box}/draft`, { ...payload(), uid: w.draft?.uid }, 1).then((r) => {
    w.draft = r.uid ? { uid: r.uid, folder: r.folder } : undefined
    saved.value = clock(new Date()); err.value = ''
    refreshDrafts(w)
  }).catch((e: Error) => { err.value = e.message; touch(false) })
  await saving
  saving = null
  return !w.dirty
}
const forget = () => (w.draft ? api('DELETE', `${box}/draft?uid=${w.draft.uid}`).catch(() => {}) : Promise.resolve())
/** The server keeps the uploads for a while in case of "Undo" */
const release = (ids: string[]) => { if (ids.length) api('DELETE', '/api/mail/upload', { ids }).catch(() => {}) }
const letGo = () => release(c.files.map((f) => f.id).filter(Boolean))
function removeFile(i: number) { const [f] = c.files.splice(i, 1); if (f.id) release([f.id]); touch() }
onUnmounted(() => { removeEventListener('pagehide', gone); window.clearTimeout(timer); window.clearInterval(beat) })

async function close() {
  if (busy.value) return
  if (loading.value) { drop(w); return }
  if (c.files.some((f) => f.up)) { err.value = t('mail.waitFiles'); return }
  busy.value = true
  await locking
  const same = snapshot() === start, nothing = empty()
  if (nothing) { window.clearTimeout(timer); await saving; await forget() }
  else if (!same || w.dirty) { if (!(await save())) { busy.value = false; return } }
  await unlock(took && !w.draft)
  if (!nothing && w.draft && !same) toast(t('mail.draftKept'))
  letGo()
  drop(w); refreshMail(w).catch(() => {})
}
async function discard() {
  busy.value = true
  await locking
  window.clearTimeout(timer); await saving; await forget()
  letGo()
  await unlock(took)
  const content: Content = { ...c, html: editor.value?.innerHTML ?? '', files: [...c.files], rel: { ...c.rel } }
  drop(w); refreshMail(w).catch(() => {})
  toast(t('mail.discarded'), () => compose({ mode: c.rel.mode, acct: w.acct, src: w.src, content }))
}
const ask = ref<'' | 'subject' | 'link'>('')
let done = false
async function send(finish = done, anyway = false) {
  if (busy.value || loading.value || other.value) return
  err.value = ''; done = finish; ask.value = ''
  if (!addresses(c.to).length) { err.value = t('mail.needTo'); inp('to')?.focus(); return }
  if (c.files.some((f) => f.up)) { err.value = t('mail.waitFiles'); return }
  if (!c.subject.trim() && !anyway) { ask.value = 'subject'; return }
  busy.value = true
  window.clearTimeout(timer); timer = 0
  await saving
  try {
    // One attempt only: if the connection drops after sending, a retry would send the mail twice
    const r = await api<{ sent: boolean; error?: string }>('POST', `${box}/send`, { ...payload(), done: finish }, 1)
    w.dirty = false
    window.clearInterval(beat); beat = 0
    await forget()
    toast(r.error ?? t(finish ? 'mail.sentDone' : 'mail.isSent'))
    drop(w); refreshMail(w, c.rel.thread).catch(() => {})
  } catch (e) { err.value = (e as Error).message; busy.value = false; if (w.dirty) touch() }
}

const fileInp = ref<HTMLInputElement>()
const MAX = 25 * 1024 * 1024
async function addFiles(list: FileList | File[] | null | undefined) {
  const fresh: [Content['files'][number], globalThis.File][] = []
  for (const f of Array.from((list ?? []) as globalThis.File[])) {
    if (f.size > MAX) { toast(t('mail.fileTooBig', { name: f.name })); continue }
    c.files.push({ id: '', name: f.name, size: f.size, up: true })
    fresh.push([c.files[c.files.length - 1], f])
  }
  for (const [x, f] of fresh) {
    if (!c.files.includes(x)) continue
    const fd = new FormData(); fd.append('file', f)
    const res = await fetch('/api/mail/upload', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Workspace': '1' } }).catch(() => null)
    const j = await res?.json().catch(() => null)
    const at = c.files.indexOf(x)
    // Removed while it was uploading
    if (at < 0) { if (j?.id) release([j.id]); continue }
    if (!res?.ok || !j?.id) { c.files.splice(at, 1); toast(j?.error || t('mail.uploadFailed')); continue }
    x.id = j.id; x.up = false; touch()
  }
}

const url = ref('')
let range: Range | null = null
function fmt(cmd: string) {
  editor.value?.focus()
  if (cmd === 'link') { const s = getSelection(); range = s?.rangeCount ? s.getRangeAt(0).cloneRange() : null; url.value = ''; ask.value = 'link'; return }
  document.execCommand(cmd); touch()
}
function link() {
  let u = url.value.trim(); ask.value = ''
  if (!u) return
  if (/^[^\s@/]+@[^\s@/]+$/.test(u)) u = 'mailto:' + u; else if (!/^(https?:|mailto:)/i.test(u)) u = 'https://' + u
  editor.value?.focus()
  if (range) { const s = getSelection(); s?.removeAllRanges(); s?.addRange(range) }
  if (range?.collapsed) document.execCommand('insertHTML', false, `<a href="${esc(u)}">${esc(url.value.trim())}</a>`); else document.execCommand('createLink', false, u)
  touch()
}
function onPaste(e: ClipboardEvent) {
  const files = e.clipboardData?.files
  if (files?.length) { e.preventDefault(); addFiles(files); return }
  const html = e.clipboardData?.getData('text/html')
  if (!html) return
  e.preventDefault()
  const doc = new DOMParser().parseFromString(html, 'text/html')
  doc.querySelectorAll('script,style,meta,link,iframe,object,embed,form,input,button,svg,img,video,audio').forEach((x) => x.remove())
  doc.querySelectorAll('*').forEach((x) => [...x.attributes].forEach((a) => { if (a.name !== 'href' || !/^(https?:|mailto:)/i.test(a.value.trim())) x.removeAttribute(a.name) }))
  document.execCommand('insertHTML', false, doc.body.innerHTML)
}

type Line = 'to' | 'cc' | 'bcc'
const LABEL = { to: 'mail.to', cc: 'mail.cc', bcc: 'mail.bcc' } as const
loadPeople()
const sug = ref<{ k: Line; items: Suggestion[]; i: number } | null>(null)
async function onAddr(k: Line) {
  touch()
  const part = c[k].split(/[,;]/).pop()!.trim()
  if (!part) { sug.value = null; return }
  const items = await suggest(part, w.acct)
  if (c[k].split(/[,;]/).pop()!.trim() === part) sug.value = items.length ? { k, items, i: 0 } : null
}
function pick(k: Line, s: Suggestion) {
  c[k] = [...addresses(c[k].replace(/[^,;]*$/, '')), addrLine({ name: s.name, addr: s.addr })].join(', ') + ', '
  sug.value = null; touch()
  inp(k)?.focus()
}
function addrKey(e: KeyboardEvent, k: Line) {
  const s = sug.value; if (s?.k !== k) return
  if (e.key === 'ArrowDown') { e.preventDefault(); s.i = (s.i + 1) % s.items.length }
  else if (e.key === 'ArrowUp') { e.preventDefault(); s.i = (s.i - 1 + s.items.length) % s.items.length }
  else if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) { e.preventDefault(); pick(k, s.items[s.i]) }
  else if (e.key === 'Escape') { e.stopPropagation(); sug.value = null }
}
async function showMore() { more.value = true; await nextTick(); inp('cc')?.focus() }
function toggle() { if (props.phone) return; if (w.max) w.max = false; else if (w.min) raise(w); else w.min = true }
</script>

<template>
  <section ref="root" class="cw" :class="{ min: w.min && !phone && !below, max: w.max && !phone, inl: below, quoted }" role="dialog" :aria-label="title" @keydown.esc="close" @keydown.ctrl.enter.prevent="send(false)" @keydown.meta.enter.prevent="send(false)" @click="sug = null">
    <header @click="toggle">
      <b>{{ (w.min && !phone && c.subject) || title }}</b><small v-if="saved && !(w.min && !phone)">{{ t('mail.savedAt', { time: saved }) }}</small>
      <template v-if="!phone"><IconButton :icon="w.min ? 'up' : 'minus'" :title="t(w.min ? 'general.open' : 'mail.minimize')" @click.stop="toggle" /><IconButton v-if="!w.min" :icon="w.max ? 'small' : 'big'" :title="t(w.max ? 'mail.shrink' : 'mail.enlarge')" @click.stop="w.max = !w.max" /></template>
      <IconButton icon="x" :title="t('general.close')" @click.stop="close" />
    </header>
    <div v-show="!w.min || phone || below" class="cwb">
      <div v-if="loading" class="cload"><span class="spin"></span></div>
      <template v-else>
        <div v-if="other" class="cinf warn" role="status">{{ other }}</div>
        <div v-else-if="responsible" class="cinf">{{ t('mail.hasIt', { name: responsible }) }}</div>
        <div v-if="acc && w.acct !== mail.acct" class="cl"><span>{{ t('mail.from') }}</span><span class="mbox"><i :style="{ background: accColor(acc) }"></i>{{ acc.name }} · {{ acc.address }}</span></div>
        <template v-for="k in (['to', 'cc', 'bcc'] as const)" :key="k">
          <div v-if="k === 'to' || more" class="cl">
            <span>{{ t(LABEL[k]) }}</span>
            <input v-model="c[k]" :data-c="k" :aria-label="t(LABEL[k])" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" autocomplete="off" autocapitalize="off" spellcheck="false" @input="onAddr(k)" @keydown="addrKey($event, k)">
            <button v-if="k === 'to' && !more" type="button" class="lk" @click="showMore">{{ t('mail.addCc') }}</button>
            <div v-if="sug?.k === k" class="sugbox"><button v-for="(s, i) in sug.items" :key="s.addr" type="button" tabindex="-1" :class="{ on: i === sug.i }" @mousedown.prevent @click.stop="pick(k, s)"><span class="avatar sm" :style="faceFor(s.addr, colorFor(s.name || s.addr))">{{ (s.name || s.addr)[0].toUpperCase() }}</span><span class="w"><b>{{ s.name || s.addr }}</b><small>{{ s.addr }}</small></span></button></div>
          </div>
        </template>
        <div class="cl su"><input v-model="c.subject" data-c="subject" :placeholder="t('mail.subject')" :aria-label="t('mail.subject')" autocomplete="off" data-bwignore data-1p-ignore data-lpignore="true" @input="touch()"></div>
        <div ref="editor" class="ed" contenteditable="true" role="textbox" aria-multiline="true" :aria-label="t('mail.text')" spellcheck="true" @input="touch()" @paste="onPaste" @dragover.prevent @drop.prevent="addFiles($event.dataTransfer?.files)"></div>
        <p v-if="c.files.length > 1" class="cattn">{{ t('mail.filesN', { n: c.files.length }) }} · {{ fileSize(size) }}</p>
        <div v-if="c.files.length" class="catts"><span v-for="(f, i) in c.files" :key="i" class="catt" :title="f.name"><Icon :name="/\.(png|jpe?g|gif|webp)$/i.test(f.name) ? 'image' : 'doc'" /><b>{{ f.name }}</b><span v-if="f.up && phone" class="spin"></span><small v-else-if="!phone || c.files.length === 1">{{ f.up ? t('mail.uploading') : fileSize(f.size) }}</small><IconButton icon="x" :title="t('mail.removeFile')" class="sm" @click="removeFile(i)" /></span></div>
        <p v-if="err" class="err" role="alert">{{ err }}</p><p v-else-if="size > 20e6" class="small muted">{{ t('mail.filesTotal', { size: fileSize(size) }) }}</p>
        <footer>
          <button type="button" class="btn sug" :disabled="busy || !!other" @click="send(false)">{{ t('mail.send') }}</button><button v-if="acc?.shared && c.rel.thread" type="button" class="btn" :disabled="busy || !!other" @click="send(true)">{{ t('mail.sendDone') }}</button>
          <IconButton icon="clip" :title="t('mail.attach')" @click="fileInp?.click()" /><template v-if="!phone"><button type="button" class="ib" :title="t('mail.bold')" :aria-label="t('mail.bold')" @mousedown.prevent @click="fmt('bold')"><b>B</b></button><button type="button" class="ib" :title="t('mail.italic')" :aria-label="t('mail.italic')" @mousedown.prevent @click="fmt('italic')"><i>I</i></button><IconButton icon="list" :title="t('mail.list')" @mousedown.prevent @click="fmt('insertUnorderedList')" /><IconButton icon="link" :title="t('mail.link')" @mousedown.prevent @click="fmt('link')" /></template>
          <span class="spacer"></span><template v-if="below"><button type="button" class="lk" @click="quoted = !quoted">{{ t(quoted ? 'mail.hideQuote' : 'mail.showQuote') }}</button><IconButton icon="big" :title="t('mail.enlarge')" @click.stop="w.max = true" /></template><IconButton icon="trash" :title="t('mail.discard')" :disabled="busy" @click="discard" />
        </footer>
        <input ref="fileInp" type="file" multiple hidden @change="addFiles(($event.target as HTMLInputElement).files); ($event.target as HTMLInputElement).value = ''">
      </template>
    </div>
    <AppDialog v-if="ask === 'subject'" :title="t('mail.noSubjectAsk')" confirm :action="t('mail.send')" @close="ask = ''; inp('subject')?.focus()" @act="send(done, true)"><p style="margin:0">{{ t('mail.noSubjectText') }}</p></AppDialog>
    <AppDialog v-if="ask === 'link'" :title="t('mail.link')" confirm :action="t('mail.insert')" :disabled="!url.trim()" @close="ask = ''" @act="link"><form @submit.prevent="link"><label class="field" style="margin:0"><span>{{ t('mail.linkTo') }}</span><input v-model="url" class="inp" autocomplete="off" inputmode="url"></label></form></AppDialog>
  </section>
</template>
