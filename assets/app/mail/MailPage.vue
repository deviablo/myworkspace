<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch, watchEffect } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import PageHead from '../components/PageHead.vue'
import IconButton from '../components/IconButton.vue'
import AppDialog from '../components/AppDialog.vue'
import { onBack } from '../back'
import { api, avStyle, state, toast } from '../api'
import { onChange } from '../changes'
import { type Key, t } from '../i18n'
import { fileSize, longDate, shortDate, shortDay } from '../i18n/format'
import { faceFor, loadPeople } from '../people'
import { phoneScreen } from '../screen'
import SplitLine from '../components/SplitLine.vue'
import ContactCard from '../contacts/ContactCard.vue'
import ContactForm from '../contacts/ContactForm.vue'
import { book } from '../contacts/store'
import MailSide from './MailSide.vue'
import PersonFace from '../components/PersonFace.vue'
import { answerTo, compose, inline, type Mode, slot, windows } from './compose'
import EventForm from '../cal/EventForm.vue'
import { cal, newEventElsewhere, showEvent, tm } from '../cal/store'
import { goTask } from '../tasks/go'
import TaskDialog from '../tasks/TaskDialog.vue'
import MessageFrame from './MessageFrame.vue'
import RecipientList from './RecipientList.vue'
import { useSwipe } from './swipe'
import TeamBar from './TeamBar.vue'
import { account, act, type Act, colorFor, curRole, EMPTY, endSearch, FILTERS, folderName, folderOf, inTeam, loadAccounts, loadFolders, loadLinks, loadList, mail, openThread, ORDER, SPECIAL, threadsBy, type Thread } from './store'

const narrow = ref(phoneScreen.matches)
const mqCompact = phoneScreen
const mqMedium = window.matchMedia('(max-width: 1180px)')
const medium = ref(mqMedium.matches)
const compact = ref(mqCompact.matches)
const mqNarrow = phoneScreen
const onMq = () => { compact.value = mqCompact.matches; narrow.value = mqNarrow.matches; medium.value = mqMedium.matches }
const drawer = ref(false)
const listW = ref(280)
const lmenu = ref(false)
const rmove = ref(false)
const sheet = ref<'' | 'reply' | 'move' | 'more'>('')
const dlg = ref<null | 'purge' | 'empty'>(null)
const purge = ref<string[]>([])
const ctx = ref<null | { x: number; y: number; ids: string[] }>(null)
const openIdx = ref<number | null>(null)
const busy = ref(false)

const acc = computed(() => account())
const team = (id: number | null | undefined) => acc.value?.team.find((m) => m.id === id)
const memberName = (id: number | null | undefined) => (id === state.me.id ? t('calendar.you') : team(id)?.name.split(' ')[0] ?? '')
const sysFolders = computed(() => ORDER.map((r) => mail.folders.find((f) => f.special === r)).filter(Boolean) as typeof mail.folders)
const ownFolders = computed(() => mail.folders.filter((f) => !f.special).sort((a, b) => a.path.localeCompare(b.path)))
const depth = (p: string) => { let d = 0, x = folderOf(p); while (x?.parent && folderOf(x.parent) && !folderOf(x.parent)!.special) { d++; x = folderOf(x.parent) } return d }
// On a single page count the conversations, across several pages all mails
const shown = computed(() => (mail.total > mail.perPage ? mail.total : mail.threads.length))
const fUnread = computed(() => folderOf(mail.folder)?.unread ?? 0)
const sorted = computed(() => (mail.sort === 'old' ? [...mail.threads].reverse() : mail.threads))
const curThread = computed(() => mail.threads.find((x) => x.thread === mail.cur) ?? (mail.pinned?.thread === mail.cur ? mail.pinned : undefined))
const role = computed(() => curRole())
const empty = computed(() => (mail.filter !== 'all' ? [FILTERS[mail.filter][1], t(FILTERS[mail.filter][2])] : EMPTY[role.value] ? [EMPTY[role.value][0], t(EMPTY[role.value][1])] : ['move', t('mail.folderEmpty', { name: folderName(folderOf(mail.folder)) })]))
/** The list is fresher than the open conversation */
const openAcc = computed(() => mail.accounts.find((a) => a.id === mail.open?.acct))
const st = computed(() => (openAcc.value?.shared ? curThread.value?.state ?? mail.open?.state ?? null : null))
const bar = computed(() => (st.value && mail.open && (mail.open.folder === 'INBOX' || st.value.status === 'done') ? st.value : null))
const lockedByOther = computed(() => !!st.value?.live && st.value.live !== state.me.id)
const sections = computed((): { key: string; name: string; list: Thread[] }[] => {
  if (!inTeam() || mail.done) return [{ key: 'all', name: '', list: sorted.value }]
  const of = (k: Key, f: (x: Thread) => boolean) => ({ key: k, name: t(k), list: sorted.value.filter(f) })
  return [of('mail.secOpen', (x) => stOf(x).status === 'open'), of('mail.secMine', (x) => stOf(x).status === 'work' && stOf(x).by === state.me.id), of('mail.secOthers', (x) => stOf(x).status === 'work' && stOf(x).by !== state.me.id)].filter((g) => g.list.length)
})
function chip(x: Thread) {
  const s = stOf(x), p = s.live ?? (s.status === 'done' ? s.doneBy ?? s.by : s.by), name = memberName(p) || t('mail.someone')
  if (s.live && s.live !== state.me.id) return { look: '', p, text: t('mail.chipReplies', { name }) }
  if (s.status === 'done') return { look: 'done', p, text: t('mail.chipDone', { name }) }
  if (s.status === 'open') return { look: 'open', p: null, text: t('mail.secOpen') }
  if (s.away && p !== state.me.id) return { look: 'work', p, text: t('mail.chipAway', { name }) }
  return { look: '', p, text: s.answered ? t('mail.chipAnswered', { name }) : p === state.me.id ? t('mail.chipYou') : t('mail.chipHas', { name }) }
}
async function showDone(d: boolean) { mail.done = d; mail.cur = null; mail.open = null; mail.sel = []; mail.page = 1; await loadList() }
const canReplyAll = computed(() => { const ms = mail.open?.messages ?? []; return ms.length > 0 && answerTo(ms[ms.length - 1]).others.length > 0 })

watchEffect(() => {
  const n = mail.accounts.reduce((a, x) => a + (x.unread || 0), 0)
  document.title = `${n ? `(${n}) ` : ''}${t('general.mail')}`
})
let poll = 0
// A picture only shows if the sender is verified
function faceStyle(addr: string, sentBy: number | null, name: string, real: boolean) {
  const by = sentBy ? openAcc.value?.team.find((m) => m.id === sentBy) : null
  if (by) return avStyle(by)
  if (!real) return { background: colorFor(name) }
  const a = account()
  if (a && !a.shared && addr && addr.toLowerCase() === a.address.toLowerCase()) return avStyle(state.me)
  return faceFor(addr, colorFor(name))
}
async function refresh() { if (document.visibilityState !== 'visible') return; await loadFolders(); await loadList(true) }
const loaded = ref(false)
let offBack = () => {}
onMounted(async () => {
  document.addEventListener('keydown', onKey)
  document.addEventListener('click', closeCtx)
  mqCompact.addEventListener('change', onMq); mqMedium.addEventListener('change', onMq); mqNarrow.addEventListener('change', onMq)
  poll = window.setInterval(() => { refresh().catch(() => {}) }, 30000)
  offBack = onBack(() => { if (loaded.value) { loadAccounts().catch(() => {}); refresh().catch(() => {}) } })
  loadPeople()
  try {
    await loadAccounts()
    if (mail.acct) { await loadFolders(); if (!mail.q || !mail.threads.length) await loadList() }
  } catch (e) { toast((e as Error).message) } finally { loaded.value = true }
})
onUnmounted(() => { window.clearInterval(poll); offBack(); document.removeEventListener('keydown', onKey); document.removeEventListener('click', closeCtx); mqCompact.removeEventListener('change', onMq); mqMedium.removeEventListener('change', onMq); mqNarrow.removeEventListener('change', onMq) })
watch(() => [loaded.value, narrow.value, mail.loading, mail.cur, mail.sel.length, mail.threads[0]?.thread], () => {
  if (!loaded.value || narrow.value || mail.loading || role.value === 'dr' || mail.cur || mail.sel.length || !mail.threads.length) return
  openThread(mail.threads[0], false, true)
}, { flush: 'post' })

function closeCtx() { ctx.value = null }
// Rule prefilled with the sender: for freemail the address, otherwise the domain
const FREEMAIL = ['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'web.de', 't-online.de', 'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'yahoo.com', 'yahoo.de', 'icloud.com', 'me.com', 'aol.com', 'posteo.de', 'mailbox.org', 'freenet.de', 'arcor.de']
const router = useRouter()
function ruleFor(addr: string) {
  closeMenus()
  const d = addr.split('@')[1] ?? ''
  const cond = !d || FREEMAIL.includes(d) ? { f: 'from', op: 'is', v: addr } : { f: 'from', op: 'ends', v: '@' + d }
  sessionStorage.setItem('ws.mail.rule', JSON.stringify({ acct: mail.acct, cond }))
  router.push(acc.value.shared ? { path: '/settings/mailboxes', query: { open: String(mail.acct) } } : '/settings/mail')
}
const senderOf = (x?: Thread) => {
  const a = (x && mail.open?.thread === x.thread ? mail.open.messages.find((m) => m.fromAddr !== acc.value.address)?.fromAddr : undefined) ?? x?.fromAddr ?? ''
  return a === acc.value?.address ? '' : a
}
function closeMenus() { lmenu.value = false; rmove.value = false; ctx.value = null; sheet.value = '' }
function onKey(e: KeyboardEvent) { if (e.key === 'Escape') closeMenus() }

async function open(x: Thread) {
  if (mail.sel.length) { toggleSel(x.thread); return }
  if ((x.special ?? role.value) === 'dr') { compose({ acct: x.acct, draft: { folder: x.folder ?? mail.folder, uid: x.uid } }); return }
  openIdx.value = null
  try { await openThread(x) } catch (e) { toast((e as Error).message); return }
}
function rowKey(e: KeyboardEvent, x: Thread) {
  if (e.key === 'Enter') open(x)
  else if (e.key === ' ') toggleSel(x.thread)
  else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { const l = [...document.querySelectorAll<HTMLElement>('.mrow')]; l[l.indexOf(e.currentTarget as HTMLElement) + (e.key === 'ArrowDown' ? 1 : -1)]?.focus() }
  else return
  e.preventDefault()
}
function toggleSel(id: string) { const i = mail.sel.indexOf(id); if (i >= 0) mail.sel.splice(i, 1); else mail.sel.push(id); if (mail.sel.length) { mail.cur = null; mail.open = null } }
async function setFilter(f: string) { mail.filter = f; lmenu.value = false; mail.page = 1; await loadList() }
async function page(n: number) { mail.page += n; await loadList(); document.querySelector('.list')?.scrollTo({ top: 0 }) }


const ids = () => (mail.sel.length ? [...mail.sel] : mail.cur ? [mail.cur] : [])
async function doAct(kind: Act, list = ids(), target?: string) {
  closeMenus()
  try { await act(kind === 'move' && folderOf(target ?? '')?.special === 'ar' ? 'archive' : kind, list, target) } catch (e: any) { toast(e.message) }
}
function doDelete(list = ids()) { closeMenus(); if (role.value === 'tr') { purge.value = list; dlg.value = 'purge' } else return doAct('trash', list) }
const { swipe, down: swipeDown, move: swipeMove, up: swipeUp, cancel: swipeCancel, justSwiped } = useSwipe(() => narrow.value && !mail.sel.length, (id, side) => {
  if (side === 'left') return doDelete([id])
  return doAct(threadsBy([id])[0]?.unreadCount ? 'read' : 'unread', [id])
})
async function purgeOk() { busy.value = true; try { await act('delete', purge.value) } finally { busy.value = false; dlg.value = null } }
async function emptyOk() {
  busy.value = true
  try {
    for (let n = 0, list = await allUids(); list.length && n < 50; n++, list = await allUids()) await api('POST', `/api/mail/${mail.acct}/action`, { folder: mail.folder, uids: list, action: 'delete' })
    await Promise.all([loadList(), loadFolders()]); toast(t(role.value === 'tr' ? 'mail.trashEmptied' : 'mail.spamEmptied')) } finally { busy.value = false; dlg.value = null }
}
async function allUids() { const r = await api<{ threads: Thread[] }>('GET', `/api/mail/${mail.acct}/list?folder=${encodeURIComponent(mail.folder)}&page=1`); return r.threads.flatMap((x) => x.uids) }
async function readAll() { lmenu.value = false; const list = mail.threads.filter((x) => x.unreadCount).map((x) => x.thread); if (list.length) await doAct('read', list) }
const moveTargets = computed(() => [...sysFolders.value, ...ownFolders.value].filter((f) => !['dr', 'se'].includes(f.special) && f.path !== mail.folder))
const ctxW = ref(innerWidth), ctxH = ref(innerHeight)
function onCtx(e: MouseEvent, x: Thread) {
  e.preventDefault()
  const list = mail.sel.includes(x.thread) ? [...mail.sel] : [x.thread]
  const h = list.length > 1 ? 300 : 420
  ctxW.value = innerWidth; ctxH.value = innerHeight
  ctx.value = { x: Math.max(8, Math.min(e.clientX, innerWidth - 256)), y: Math.max(8, Math.min(e.clientY, innerHeight - h)), ids: list }
}
async function ctxCompose(mode: 'reply' | 'replyall' | 'forward') {
  const x = mail.threads.find((y) => y.thread === ctx.value?.ids[0]); closeMenus()
  if (!x) return
  await openThread(x)
  if (mode !== 'forward' && lockedByOther.value) { toast(t('mail.isReplying', { name: memberName(st.value?.live) })); return }
  write(mode)
}
const selUnread = computed(() => threadsBy(mail.sel).some((x) => x.unreadCount))
const ctxUnread = computed(() => (ctx.value ? threadsBy(ctx.value.ids).some((x) => x.unreadCount) : false))

function dragStart(e: DragEvent, x: Thread) { mail.drag = mail.sel.includes(x.thread) ? [...mail.sel] : [x.thread]; e.dataTransfer?.setData('text/plain', 'mail') }

const isMine = (addr: string) => mail.accounts.some((a) => a.address === addr)
const card = ref<null | { address: string; name: string }>(null)
watch(() => mail.cur, () => { card.value = null })
function showCard(m: { from: string; fromAddr: string }) { card.value = card.value?.address === m.fromAddr ? null : { address: m.fromAddr, name: m.from === m.fromAddr ? '' : m.from } }
function msgOpen(i: number) { const n = mail.open?.messages.length ?? 0; return openIdx.value == null ? i === n - 1 : i === openIdx.value }
async function loadImages() { if (curThread.value) { mail.images = true; await openThread(curThread.value, true) } }
async function trust() { const m = mail.open?.messages[0]; if (!m) return; await api('POST', '/api/mail/trust', { address: m.fromAddr }); toast(t('mail.imagesTrusted', { name: m.from })); await loadImages() }
const answering = computed(() => windows.some((w) => inline(w)))
const answerName = computed(() => { const ms = mail.open?.messages ?? []; const to = ms.length ? answerTo(ms[ms.length - 1]).to[0] : undefined; return to?.name || to?.addr || '' })
function setSlot(el: unknown) { slot.value = el as HTMLElement | null }
function write(mode: Mode) { closeMenus(); drawer.value = false; compose(mode === 'new' ? {} : { mode, src: mail.open! }) }
const stOf = (x: Thread) => x.state ?? { status: 'open', by: null, since: '', doneBy: null, live: null, away: false, answered: false, from: null, news: false }
function back() { mail.reading = false; mail.cur = null; mail.open = null }
function download(a: { index: number }, m: { folder: string; uid: number }, view = false) {
  const url = `/api/mail/${mail.open!.acct}/attachment?folder=${encodeURIComponent(m.folder)}&uid=${m.uid}&index=${a.index}${view ? '&view=1' : ''}`
  if (view) window.open(url, '_blank', 'noopener'); else { const l = document.createElement('a'); l.href = url; l.download = ''; l.click() }
}
function downloadAll() { (mail.open?.messages ?? []).forEach((m) => m.attachments.filter((a) => !a.inline).forEach((a, i) => setTimeout(() => download(a, m), i * 300))) }

// Links to the newest message; its text is never copied
const making = ref<null | { title: string; origin: { fromMail: { account: number; message: string } } | null }>(null)
const source = () => { const o = mail.open!, m = o.messages[o.messages.length - 1]; return { title: m.subject.replace(/^((re|aw|wg|fw|fwd)\s*:\s*)+/i, '').slice(0, 200), mail: m.messageId ? { account: o.acct, message: m.messageId } : null } }
function asTask() { closeMenus(); const s = source(); making.value = { title: s.title, origin: s.mail && { fromMail: s.mail } } }
async function asEvent() {
  closeMenus()
  const s = source(), m = [...mail.open!.messages].reverse().find((x) => !x.own && !isMine(x.fromAddr))
  try { await newEventElsewhere({ title: s.title, origin: s.mail, guest: m && { email: m.fromAddr, name: m.from === m.fromAddr ? '' : m.from } }) } catch (e) { toast((e as Error).message) }
}
watch(() => cal.form, (f, was) => { if (was && !f) loadLinks() })
const offLinks = [onChange('tasks', () => { loadLinks() }), onChange('calendar', () => { loadLinks() })]
onUnmounted(() => { offLinks.forEach((f) => f()); cal.form = null })
const files = computed(() => (mail.open?.messages ?? []).flatMap((m) => m.attachments.filter((a) => !a.inline).map((a) => ({ a, m }))))
function print() { closeMenus(); (document.querySelector('.reader iframe') as HTMLIFrameElement | null)?.contentWindow?.print() }
</script>

<template>
  <PageHead v-if="!(narrow && mail.reading && mail.open)" :loading="!loaded" :title="acc ? folderName(folderOf(mail.folder)) : t('general.mail')" :action="mail.accounts.length ? t('mail.new') : undefined" :no-fab="!!(mail.reading && (mail.open || mail.cur))" @act="write('new')">
    <template #start><IconButton v-if="medium" icon="burger" :title="t('mail.foldersAndBoxes')" @click="drawer = true" /></template>
  </PageHead>

  <div v-if="!mail.accounts.length" class="content mail">
    <div class="reader" style="grid-column:1 / -1">
      <div class="empty"><Icon name="mail" /><b>{{ t('mail.noBox') }}</b><RouterLink v-if="state.me.role === 'admin'" :to="state.single ? '/settings/mail' : `/settings/team?open=m${state.me.id}`" class="btn sug" style="margin-top:6px"><Icon name="plus" /> {{ t('mail.setupBox') }}</RouterLink><span v-else>{{ t('mail.adminSetsUp') }}</span><RouterLink to="/mail/contacts" class="btn" style="margin-top:6px"><Icon name="people" /> {{ t('general.contacts') }}</RouterLink></div>
    </div>
  </div>

  <div v-else class="content mail" :style="{ '--list': listW + 'px' }" :class="{ reading: mail.reading && (mail.open || mail.cur), withcard: card }" @click="closeMenus">
    <MailSide :open="drawer" @close="drawer = false" />

    <div class="list">
      <div v-if="mail.error" class="errbar"><Icon name="warn" /><div class="w"><b>{{ t('mail.loginFailedAt', { host: acc.address.split('@')[1] }) }}</b><small>{{ t(state.me.role === 'admin' ? 'mail.checkPassword' : 'mail.tellAdmin') }}</small></div><RouterLink v-if="state.me.role === 'admin'" to="/settings/mailboxes" class="btn">{{ t('mail.fix') }}</RouterLink></div>
      <template v-else>
        <div v-if="compact && mail.sel.length" class="lhead selbar" @click.stop>
          <IconButton icon="x" :title="t('mail.unpick')" @click="mail.sel = []" />
          <span>{{ t('mail.picked', { n: mail.sel.length }) }}</span>
          <IconButton :icon="selUnread ? 'mailopen' : 'mail'" :title="t(selUnread ? 'mail.markRead' : 'mail.markUnread')" @click="doAct(selUnread ? 'read' : 'unread')" />
          <span class="tbwrap"><IconButton icon="move" :title="t('mail.moveTo')" @click="rmove = !rmove" /><div v-if="rmove" class="menu sub" style="right:0;left:auto"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', mail.sel, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button></div></span>
          <IconButton :icon="inTeam() ? 'check' : 'archive'" :title="t(inTeam() ? 'mail.done' : 'mail.toArchive')" @click="doAct('archive')" />
          <IconButton v-if="role === 'sp' || role === 'tr'" icon="inbox" :title="t(role === 'tr' ? 'notes.restore' : 'mail.notSpam')" @click="doAct('inbox')" /><IconButton v-else icon="spam" :title="t('mail.markSpam')" @click="doAct('spam')" />
          <IconButton icon="trash" :title="role === 'tr' ? t('mail.deleteForever') : t('general.delete')" @click="doDelete()" />
        </div>
        <div v-else class="lhead">
          <span v-if="inTeam()" class="vseg two"><button v-for="d in [false, true]" :key="String(d)" type="button" :class="{ on: mail.done === d }" :aria-pressed="mail.done === d" @click.stop="showDone(d)">{{ t(d ? 'mail.done' : 'mail.current') }}</button></span>
          <span v-else>{{ mail.q ? `${t('mail.resultsFor', { q: mail.q })} · ${t('mail.hits', { n: shown })}` : mail.filter === 'all' ? t('mail.threads', { n: shown }) + (fUnread ? ' · ' + t('mail.unreadN', { n: fUnread }) : '') : `${t(FILTERS[mail.filter][0])} · ${mail.threads.length}` }}</span>
          <IconButton v-if="mail.q" icon="x" :title="t('mail.endSearch')" @click.stop="endSearch" />
          <IconButton v-else-if="mail.filter !== 'all'" icon="x" :title="t('mail.clearFilter')" @click.stop="setFilter('all')" />
          <span v-if="!mail.q" style="position:relative"><IconButton icon="dots" :title="t('mail.viewSort')" @click.stop="lmenu = !lmenu" />
            <div v-if="lmenu" class="menu" style="right:0;top:38px;min-width:240px" @click.stop>
              <div class="msh">{{ t('mail.view') }}</div>
              <button v-for="(v, k) in FILTERS" :key="k" type="button" @click="setFilter(k as string)"><span class="mchk"><Icon v-if="mail.filter === k" name="check" /></span>{{ t(v[0]) }}</button>
              <hr><div class="msh">{{ t('mail.sort') }}</div>
              <button type="button" @click="mail.sort = 'new'; lmenu = false"><span class="mchk"><Icon v-if="mail.sort === 'new'" name="check" /></span>{{ t('mail.newest') }}</button>
              <button type="button" @click="mail.sort = 'old'; lmenu = false"><span class="mchk"><Icon v-if="mail.sort === 'old'" name="check" /></span>{{ t('mail.oldest') }}</button>
              <hr><button type="button" :disabled="!mail.threads.some((x) => x.unreadCount)" @click="readAll"><span class="mchk act"><Icon name="mailopen" /></span>{{ t('mail.readAll') }}</button>
              <button v-if="role === 'tr' || role === 'sp'" type="button" class="danger" :disabled="!mail.total" @click="lmenu = false; dlg = 'empty'"><span class="mchk act"><Icon name="trash" /></span>{{ t(role === 'tr' ? 'mail.emptyTrash' : 'mail.emptySpam') }}</button>
            </div>
          </span>
        </div>
        <div v-if="!mail.threads.length && !mail.loading" class="empty"><Icon :name="mail.q ? 'search' : empty[0]" /><b>{{ mail.q ? t('general.noHits') : inTeam() ? t(mail.done ? 'mail.noneDone' : 'mail.allDone') : empty[1] }}</b></div>
        <template v-for="g in sections" :key="g.key">
        <div v-if="g.name" class="msec">{{ g.name }}<span>{{ g.list.length }}</span></div>
        <div v-for="x in g.list" :key="x.thread" class="mrow" :class="{ unread: x.unreadCount, sel: mail.sel.includes(x.thread), on: !mail.sel.length && (x.thread === mail.cur || ctx?.ids.includes(x.thread)), dragging: mail.drag?.includes(x.thread), held: swipe.held && swipe.id === x.thread }" :style="swipe.x && swipe.id === x.thread ? { transform: `translateX(${swipe.x}px)` } : undefined"
          @pointerdown="swipeDown($event, x.thread)" @pointermove="swipeMove" @pointerup="swipeUp" @pointercancel="swipeCancel" @click.capture="justSwiped() && $event.stopPropagation()"
          :draggable="!narrow" role="button" tabindex="0" :aria-current="x.thread === mail.cur || undefined" aria-keyshortcuts="ArrowUp ArrowDown Space" @keydown.self="rowKey($event, x)" @click="open(x)" @contextmenu="onCtx($event, x)" @dragstart="dragStart($event, x)" @dragend="mail.drag = null">
          <span class="avatar sm" :class="{ picked: mail.sel.includes(x.thread) }" :style="mail.sel.includes(x.thread) ? {} : (role === 'se' || role === 'dr' ? faceFor(x.to[0]?.addr, colorFor(x.to[0]?.name || x.to[0]?.addr || '?')) : faceStyle(x.fromAddr, null, x.from, x.real))" :title="t('mail.pick')" @click.stop="toggleSel(x.thread)"><Icon v-if="mail.sel.includes(x.thread)" name="check" /><template v-else>{{ (role === 'se' || role === 'dr' ? (x.to[0]?.name || x.to[0]?.addr || '?') : x.from)[0]?.toUpperCase() }}</template></span>
          <div class="mc">
            <div class="l1"><span class="from">{{ role === 'se' || role === 'dr' ? t('mail.toWhom', { names: x.to.map((y) => y.name || y.addr).join(', ') || '—' }) : x.from }} <span v-if="x.count > 1" class="badge">{{ x.count }}</span></span><Icon v-if="x.att" name="clip" /><time>{{ shortDate(x.date) }}</time><span v-if="x.unreadCount" class="ud"></span></div>
            <div class="subj">{{ x.subject || t('general.noSubject') }}</div>
            <div v-if="x.preview" class="prev">{{ x.preview }}</div>
            <div v-if="mail.q" class="mbox">{{ x.special ? t(SPECIAL[x.special][0]) : x.folderName }}</div>
            <div v-if="acc.shared && x.state" class="mstl"><span class="mst" :class="chip(x).look"><i v-if="team(chip(x).p)" :style="avStyle(team(chip(x).p))">{{ team(chip(x).p)!.name[0] }}</i><i v-else class="none"><Icon name="inbox" /></i>{{ chip(x).text }}</span><span v-if="x.state.news" class="ud" :title="t('mail.tookOver', { name: memberName(x.state.by) })"></span></div>
          </div>
          <template v-if="swipe.x && swipe.id === x.thread">
            <span class="swb right" :class="{ far: swipe.far }" aria-hidden="true"><Icon :name="x.unreadCount ? 'mailopen' : 'mail'" />{{ t(x.unreadCount ? 'mail.read' : 'mail.unread') }}</span>
            <span class="swb left" :class="{ far: swipe.far }" aria-hidden="true"><Icon name="trash" />{{ t('general.delete') }}</span>
          </template>
        </div>
        </template>
        <div v-if="mail.total > mail.perPage" class="pager">
          <IconButton icon="prev" :title="t('mail.newer')" :disabled="mail.page <= 1" @click.stop="page(-1)" />
          <span class="small muted">{{ t('mail.range', { from: (mail.page - 1) * mail.perPage + 1, to: Math.min(mail.total, mail.page * mail.perPage), all: mail.total }) }}</span>
          <IconButton icon="next" :title="t('mail.older')" :disabled="mail.page * mail.perPage >= mail.total" @click.stop="page(1)" />
        </div>
      </template>
    </div>

    <SplitLine v-if="!compact" v-model="listW" name="mail" :initial="280" :min="260" :rest="420 + (medium ? 0 : 280)" />

    <div v-if="mail.sel.length > 1 && !compact" class="reader"><div class="multi">
      <div class="stack"><span></span><span></span><span><Icon name="mail" /></span></div>
      <b>{{ t('mail.pickedThreads', { n: mail.sel.length }) }}</b>
      <div class="mgrid">
        <button type="button" class="btn" @click="doAct(selUnread ? 'read' : 'unread')"><Icon :name="selUnread ? 'mailopen' : 'mail'" /> {{ t(selUnread ? 'mail.markRead' : 'mail.markUnread') }}</button>
        <span class="hassub up"><button type="button" class="btn"><Icon name="move" /> {{ t('mail.moveTo') }}</button><div class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', mail.sel, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button></div></span>
        <button type="button" class="btn" @click="doAct('archive')"><Icon :name="inTeam() ? 'check' : 'archive'" /> {{ t(inTeam() ? 'mail.done' : 'mail.toArchive') }}</button>
        <button v-if="role === 'sp' || role === 'tr'" type="button" class="btn" @click="doAct('inbox')"><Icon name="inbox" /> {{ t(role === 'tr' ? 'notes.restore' : 'mail.notSpam') }}</button><button v-else type="button" class="btn" @click="doAct('spam')"><Icon name="spam" /> {{ t('mail.markSpam') }}</button>
        <button type="button" class="btn dest" @click="doDelete()"><Icon name="trash" /> {{ role === 'tr' ? t('mail.deleteForever') : t('general.delete') }}</button>
      </div>
      <button type="button" class="btn flat" @click="mail.sel = []">{{ t('mail.unpick') }}</button>
    </div></div>

    <div v-else-if="mail.open && curThread" :key="mail.open.thread" class="reader">
      <div v-if="narrow" class="rtool" @click.stop>
        <IconButton icon="back" :title="t('calendar.back')" @click="back" />
        <span style="flex:1"></span>
        <IconButton icon="trash" :title="role === 'tr' ? t('mail.deleteForever') : t('general.delete')" @click="doDelete()" />
        <IconButton icon="move" :title="t('mail.moveTo')" @click="sheet = 'move'" />
        <IconButton icon="dots" :title="t('calendar.moreFields')" @click="sheet = 'more'" />
      </div>
      <div v-else class="rtool" @click.stop>
        <IconButton v-if="compact" icon="back" :title="t('calendar.back')" @click="back" />
        <IconButton icon="reply" :title="t('mail.reply')" :disabled="lockedByOther" @click="write('reply')" />
        <IconButton v-if="canReplyAll" icon="replyall" :title="t('mail.replyAll')" :disabled="lockedByOther" @click="write('replyall')" />
        <IconButton icon="forward" :title="t('mail.forward')" @click="write('forward')" />
        <IconButton v-if="!bar" icon="archive" :title="t('mail.toArchive')" @click="doAct('archive')" />
        <span class="tbwrap"><IconButton icon="move" :title="t('mail.moveTo')" @click="rmove = !rmove" /><div v-if="rmove" class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', ids(), f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button><template v-if="acc.manage && senderOf(curThread)"><hr><button type="button" @click="ruleFor(senderOf(curThread))"><Icon name="repeat" />{{ t('mail.alwaysSort') }}</button></template></div></span>
        <IconButton v-if="role === 'sp' || role === 'tr'" icon="inbox" :title="t(role === 'tr' ? 'notes.restore' : 'mail.notSpam')" @click="doAct('inbox')" /><IconButton v-else icon="spam" :title="t('mail.markSpam')" @click="doAct('spam')" />
        <IconButton icon="trash" :title="role === 'tr' ? t('mail.deleteForever') : t('general.delete')" @click="doDelete()" />
        <span style="flex:1"></span>
        <IconButton icon="print" :title="t('mail.print')" @click="print" />
        <span v-if="!narrow" class="mmake"><button type="button" class="btn" :title="t('mail.asTask')" @click="asTask"><Icon name="tasks" /> {{ t('mail.asTask') }}</button><button type="button" class="btn" :title="t('mail.asEvent')" @click="asEvent"><Icon name="cal" /> {{ t('mail.asEvent') }}</button></span>
      </div>
      <TeamBar v-if="bar" :thread="{ ...curThread, acct: mail.open.acct, folder: mail.open.folder }" :st="bar" :news="!!mail.open.state?.news" :team="openAcc?.team ?? []" />
      <div class="rhead"><h2>{{ curThread.subject || t('general.noSubject') }}</h2><span v-if="mail.open.messages.length > 1" class="small muted">{{ t('mail.messages', { n: mail.open.messages.length }) }}</span></div>
      <div v-if="mail.open.links.tasks.length || mail.open.links.events.length" class="mlinks">
        <button v-for="x in mail.open.links.tasks" :key="'t' + x.id" type="button" class="lnk" :class="{ done: x.done }" :title="t('mail.showTask')" @click="goTask(router, x)"><Icon :name="x.done ? 'check' : 'tasks'" />{{ x.title }}</button>
        <button v-for="x in mail.open.links.events" :key="'e' + x.id" type="button" class="lnk" :title="t('mail.showEvent')" @click="showEvent(x.id, x.day); router.push('/calendar')"><Icon name="cal" />{{ shortDay(x.day) }}, {{ tm(x.start) }}</button>
      </div>
      <div v-if="mail.open.blocked && !mail.images && !mail.open.trusted" class="imgblock"><Icon name="image" /> <span style="flex:1">{{ t(mail.open.unsure ? 'mail.imagesUnsure' : 'mail.imagesBlocked') }}</span><button type="button" class="btn" @click="loadImages">{{ t('mail.loadImages') }}</button><button v-if="mail.open.messages[0]?.real" type="button" class="btn" @click="trust">{{ t('mail.alwaysImages') }}</button></div>
      <div v-for="(m, i) in mail.open.messages" :key="m.folder + m.uid" class="msg" :class="{ closed: !msgOpen(i) }">
        <div class="mh" :role="msgOpen(i) ? undefined : 'button'" :tabindex="msgOpen(i) ? undefined : 0" @click="openIdx = i" @keydown.enter.self="openIdx = i">
          <span class="avatar" :style="faceStyle(m.fromAddr, m.sentBy, m.from, m.real || m.own)">{{ m.from[0]?.toUpperCase() }}</span>
          <div class="w"><div class="mhl"><b><button v-if="msgOpen(i) && !m.own" type="button" class="mfrom" :title="t('contacts.show')" @click.stop="showCard(m)">{{ m.from }}</button><template v-else>{{ m.from }}</template></b><span v-if="m.sentBy" class="sentby"><Icon name="people" /> {{ t('mail.via', { box: openAcc?.name ?? '' }) }}</span><span class="small muted">{{ longDate(m.date) }}</span></div>
            <template v-if="narrow && msgOpen(i)"><small>{{ m.fromAddr }}</small><RecipientList :to="m.to.length ? m.to : [{ name: '', addr: acc.address }]" :cc="m.cc" /></template>
            <small v-else>{{ msgOpen(i) ? t('mail.fromTo', { from: m.fromAddr, to: m.to.map((x) => x.addr).join(', ') || acc.address }) : '' }}</small></div>
        </div>
        <div v-if="msgOpen(i)" class="mb"><MessageFrame :acct="mail.open.acct" :folder="m.folder" :uid="m.uid" :images="mail.images" /></div>
      </div>
      <div v-if="files.length" class="atts">
        <div v-for="x in files" :key="x.m.uid + '-' + x.a.index" class="att"><Icon :name="x.a.mime.startsWith('image/') ? 'image' : 'doc'" /><div class="w" :title="x.a.name || t('mail.attachment')"><b>{{ x.a.name || t('mail.attachment') }}</b><small>{{ fileSize(x.a.size) }}</small></div><IconButton icon="eye" :title="t('mail.look')" @click="download(x.a, x.m, true)" /><IconButton icon="download" :title="t('mail.download')" @click="download(x.a, x.m)" /></div>
        <button v-if="files.length > 1" type="button" class="btn flat attall" @click="downloadAll"><Icon name="download" /> {{ t('mail.downloadAll') }}</button>
      </div>
      <div v-if="!narrow" :ref="setSlot" class="rslot"></div>
      <button v-if="!narrow && !answering && !lockedByOther && role !== 'dr' && role !== 'sp'" type="button" class="reply" @click="write('reply')"><PersonFace :person="state.me" />{{ t('mail.answerTo', { name: answerName }) }}</button>
      <div v-if="narrow" class="mact" @click.stop><button type="button" class="btn sug" @click="sheet = 'reply'"><Icon name="reply" /> {{ t('mail.reply') }}</button><button type="button" class="btn" :title="t('mail.asTask')" @click="asTask"><Icon name="tasks" /> {{ t('tasks.task') }}</button><button type="button" class="btn" :title="t('mail.asEvent')" @click="asEvent"><Icon name="cal" /> {{ t('calendar.event') }}</button></div>
    </div>
    <div v-else class="reader"><div class="empty"><Icon name="mail" /><b>{{ t('mail.nonePicked') }}</b></div></div>
    <AppDialog v-if="narrow && sheet && mail.open && curThread" :title="t(sheet === 'reply' ? 'mail.reply' : sheet === 'move' ? 'mail.moveTo' : 'calendar.moreFields')" @close="sheet = ''"><div class="msheet">
      <template v-if="sheet === 'reply'">
        <button type="button" :disabled="lockedByOther" @click="write('reply')"><Icon name="reply" />{{ t('mail.reply') }}</button>
        <button v-if="canReplyAll" type="button" :disabled="lockedByOther" @click="write('replyall')"><Icon name="replyall" />{{ t('mail.replyAll') }}</button>
        <button type="button" @click="write('forward')"><Icon name="forward" />{{ t('mail.forward') }}</button>
      </template>
      <button v-for="f in moveTargets" v-else-if="sheet === 'move'" :key="f.path" type="button" @click="doAct('move', ids(), f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button>
      <template v-else>
        <button v-if="!bar" type="button" @click="doAct('archive')"><Icon name="archive" />{{ t('mail.toArchive') }}</button>
        <button v-if="role === 'sp' || role === 'tr'" type="button" @click="doAct('inbox')"><Icon name="inbox" />{{ t(role === 'tr' ? 'notes.restore' : 'mail.notSpam') }}</button><button v-else type="button" @click="doAct('spam')"><Icon name="spam" />{{ t('mail.markSpam') }}</button>
        <button v-if="acc.manage && senderOf(curThread)" type="button" @click="ruleFor(senderOf(curThread))"><Icon name="repeat" />{{ t('mail.alwaysSort') }}</button>
        <button type="button" @click="print"><Icon name="print" />{{ t('mail.print') }}</button>
      </template>
    </div></AppDialog>
    <ContactCard v-if="card && mail.open" :address="card.address" :name="card.name" :account="mail.open.acct" @close="card = null" />

  </div>

  <Teleport to="body"><div v-if="ctx" class="menu ctx" :class="{ flip: ctx.x > ctxW - 480, low: ctx.y > ctxH / 2 }" :style="{ left: ctx.x + 'px', top: ctx.y + 'px' }" @click.stop>
    <div v-if="ctx.ids.length > 1" class="msh">{{ t('mail.threads', { n: ctx.ids.length }) }}</div>
    <template v-else>
      <button type="button" @click="ctxCompose('reply')"><Icon name="reply" /><span>{{ t('mail.reply') }}</span></button>
      <button type="button" @click="ctxCompose('replyall')"><Icon name="replyall" /><span>{{ t('mail.replyAll') }}</span></button>
      <button type="button" @click="ctxCompose('forward')"><Icon name="forward" /><span>{{ t('mail.forward') }}</span></button>
      <hr>
    </template>
    <button type="button" @click="doAct(ctxUnread ? 'read' : 'unread', ctx.ids)"><Icon :name="ctxUnread ? 'mailopen' : 'mail'" /><span>{{ t(ctxUnread ? 'mail.markRead' : 'mail.markUnread') }}</span></button>
    <hr>
    <div class="hassub"><button type="button"><Icon name="move" /><span>{{ t('mail.moveTo') }}</span><Icon name="next" /></button><div class="menu sub"><button v-for="f in moveTargets" :key="f.path" type="button" @click="doAct('move', ctx.ids, f.path)"><Icon :name="f.special ? SPECIAL[f.special][1] : 'move'" :style="{ marginLeft: depth(f.path) * 16 + 'px' }" />{{ folderName(f) }}</button><template v-if="acc.manage && ctx.ids.length === 1 && senderOf(threadsBy(ctx.ids)[0])"><hr><button type="button" @click="ruleFor(senderOf(threadsBy(ctx.ids)[0]))"><Icon name="repeat" />{{ t('mail.alwaysSort') }}</button></template></div></div>
    <button type="button" @click="doAct('archive', ctx.ids)"><Icon :name="inTeam() ? 'check' : 'archive'" /><span>{{ t(inTeam() ? 'mail.done' : 'mail.toArchive') }}</span></button>
    <button v-if="role === 'sp' || role === 'tr'" type="button" @click="doAct('inbox', ctx.ids)"><Icon name="inbox" /><span>{{ t(role === 'tr' ? 'notes.restore' : 'mail.notSpam') }}</span></button><button v-else type="button" @click="doAct('spam', ctx.ids)"><Icon name="spam" /><span>{{ t('mail.markSpam') }}</span></button>
    <hr><button type="button" class="danger" @click="doDelete(ctx.ids)"><Icon name="trash" /><span>{{ role === 'tr' ? t('mail.deleteForever') : t('general.delete') }}</span></button>
  </div></Teleport>

  <ContactForm v-if="book.form" />
  <EventForm v-if="cal.form" />
  <TaskDialog v-if="making" :task="null" :own="false" :from="making" @close="making = null; loadLinks()" />

  <AppDialog v-if="dlg === 'purge'" :title="t('mail.deleteForever') + '?'" confirm danger :action="t('mail.deleteForever')" :busy="busy" @close="dlg = null" @act="purgeOk"><p style="margin:0">{{ t('mail.forever', { n: purge.length }) }}</p></AppDialog>
  <AppDialog v-if="dlg === 'empty'" :title="t(role === 'tr' ? 'mail.emptyTrash' : 'mail.emptySpam') + '?'" confirm danger :action="t(role === 'tr' ? 'mail.emptyTrash' : 'mail.emptySpam')" :busy="busy" @close="dlg = null" @act="emptyOk"><p style="margin:0">{{ t('mail.forever', { n: mail.total }) }}</p></AppDialog>
</template>
