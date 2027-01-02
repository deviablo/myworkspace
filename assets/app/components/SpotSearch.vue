<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import { api } from '../api'
import { goTask } from '../tasks/go'
import { colorFor, loadAccounts, mail, newestFirst, openHit, searchAll, showHits, type Thread } from '../mail/store'
import { duration, longDay, shortDate, shortDay } from '../i18n/format'
import { cal, load, showEvent, tm } from '../cal/store'
import { t } from '../i18n'
import { spot } from '../search'
import { openSlot, plan } from '../cal/tasks'
import { faceFor, loadPeople, team } from '../people'
import { tk } from '../tasks/store'

interface Ev { id: number; day: string; start: number; title: string; location: string }
interface Nt { id: number; title: string; preview: string; updatedAt: string; shared: boolean }
interface Ct { id: number; box: number | null; name: string; position: string; company: string; address: string; phone: string; street: string; zip: string; city: string }
interface Item { kind: 'mail' | 'ev' | 'note' | 'task' | 'contact'; key: string; title: string; sub: string; meta: string; color: string; letter?: string; face?: Record<string, string>; icon?: string; go: () => void }
const route = useRoute(), router = useRouter()
const q = ref('')
const inp = ref<HTMLInputElement>()
const mails = ref<Thread[]>([]), more = ref(false)
const evs = ref<Ev[]>([])
const notes = ref<Nt[]>([])
const contacts = ref<Ct[]>([])
const picked = ref('')
const busy = ref(false)

function onKey(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); spot.open = !spot.open }
}
onMounted(() => document.addEventListener('keydown', onKey))
onUnmounted(() => document.removeEventListener('keydown', onKey))
watch(() => spot.open, async (o) => { if (o) { loadPeople(); q.value = ''; mails.value = []; evs.value = []; notes.value = []; picked.value = ''; await nextTick(); inp.value?.focus(); if (!mail.accounts.length) await loadAccounts().catch(() => {}); api<Ct[]>('GET', '/api/contacts/all').then((c) => { contacts.value = c }).catch(() => {}) } })

let timer = 0, n = 0
watch(q, (v) => {
  window.clearTimeout(timer)
  timer = window.setTimeout(async () => {
    const s = v.trim(), my = ++n
    if (s.length < 2) { mails.value = []; evs.value = []; notes.value = []; return }
    busy.value = true; mails.value = []; more.value = false; picked.value = ''
    // Each mailbox answers on its own, so a slow mail server does not hold up the others
    const now = <T,>(p: Promise<T>, f: (x: T) => void) => p.then((x) => { if (my === n) f(x) }).catch(() => {})
    await Promise.all([
      now(api<Ev[]>('GET', `/api/search/events?q=${encodeURIComponent(s)}`), (x) => { evs.value = x }),
      now(api<Nt[]>('GET', `/api/notes/search?q=${encodeURIComponent(s)}`), (x) => { notes.value = x }),
      searchAll(s, (l, m) => { if (my === n) { mails.value = [...mails.value, ...l].sort(newestFirst); more.value = more.value || m } }),
    ])
    if (my === n) busy.value = false
  }, 250)
})

const MAX = 5
const term = computed(() => q.value.trim().toLowerCase())
const hasAll = (hay: string) => term.value.split(/\s+/).every((w) => hay.toLowerCase().includes(w))
const groups = computed(() => {
  const s = term.value.length >= 2
  const ta: Item[] = (s ? [...tk.team, ...tk.own].filter((x) => hasAll(x.title + ' ' + x.note)) : []).slice(0, MAX).map((x) => ({ kind: 'task', key: 't' + x.id, title: x.title, sub: x.done ? t('general.done') : !x.team ? t('general.extraTask') : x.who === null ? t('general.backlog') : team.find((p) => p.id === x.who)?.name ?? duration(x.minutes), meta: '', color: '#2f8a5f', icon: 'tasks',
    go: () => { close(); goTask(router, x) } }))
  for (const x of s ? tk.next.filter((y) => !y.team && !y.done && ta.length < MAX && !ta.some((z) => z.key === 't' + y.task) && hasAll(y.title + ' ' + y.note)) : []) {
    ta.push({ kind: 'task', key: 't' + x.task, title: x.title, sub: t('general.extraTask'), meta: shortDay(x.day), color: '#2f8a5f', icon: 'tasks',
      go: () => { close(); goTask(router, { id: x.task, team: false }) } })
  }
  const ct: Item[] = (s ? contacts.value.filter((x) => hasAll([x.name, x.position, x.company, x.address, x.phone, x.street, x.zip, x.city].join(' '))) : []).slice(0, MAX).map((x) => ({ kind: 'contact', key: 'c' + x.id, title: x.name, sub: [x.position, x.company].filter(Boolean).join(' · ') || x.address, meta: '', color: '', letter: x.name[0]?.toUpperCase(), face: faceFor(x.address, colorFor(x.name)),
    go: () => { close(); spot.contact = { id: x.id, box: x.box }; router.push('/mail/contacts') } }))
  const m: Item[] = mails.value.slice(0, MAX).map((x) => ({ kind: 'mail', key: 'm' + x.acct + x.thread, title: x.subject || t('general.noSubject'), sub: x.from, meta: shortDate(x.date), color: '', letter: x.from[0]?.toUpperCase(), face: faceFor(x.real ? x.fromAddr : null, colorFor(x.from)),
    go: () => { close(); router.push('/mail').then(() => openHit({ ...x, acct: x.acct!, folder: x.folder! })) } }))
  if (mails.value.length > MAX) m.push({ kind: 'mail', key: 'mall', title: more.value ? t('mail.manyHits') : t('mail.allHits', { n: mails.value.length }), sub: '', meta: '', color: '#77736c', icon: 'mail', go: () => { const text = q.value.trim(); close(); router.push('/mail').then(() => showHits(text)) } })
  const e: Item[] = evs.value.slice(0, MAX).map((x) => ({ kind: 'ev', key: 'e' + x.id, title: x.title, sub: x.location, meta: `${longDay(x.day)}, ${tm(x.start)}`, color: '#3a7fc4', icon: 'cal',
    go: () => { close(); showEvent(x.id, x.day); router.push('/calendar') } }))
  const nt: Item[] = notes.value.slice(0, MAX).map((x) => ({ kind: 'note', key: 'n' + x.id, title: x.title || t('general.untitled'), sub: x.preview || (x.shared ? t('general.shared') : t('general.private')), meta: shortDate(x.updatedAt), color: '#8a6a4f', icon: 'note',
    go: () => { close(); router.push('/notes/' + x.id) } }))
  const g = [{ name: t('general.calendar'), items: e, at: '/calendar' }, { name: t('general.tasks'), items: ta, at: '/tasks' }, { name: t('general.notes'), items: nt, at: '/notes' }, { name: t('general.mail'), items: m, at: '/mail' }, { name: t('general.contacts'), items: ct, at: '/mail/contacts' }]
  const here = g.map((x) => route.path.startsWith(x.at)).lastIndexOf(true)
  if (here > 0) g.unshift(g.splice(here, 1)[0])
  return g.filter((x) => x.items.length)
})
const flat = computed(() => groups.value.flatMap((g) => g.items))
const sel = computed(() => Math.max(0, flat.value.findIndex((x) => x.key === picked.value)))
const go = (n: number) => { picked.value = flat.value[Math.max(0, Math.min(flat.value.length - 1, sel.value + n))]?.key ?? '' }
function close() { spot.open = false }
function key(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.preventDefault(); close() }
  else if (e.key === 'ArrowDown') { e.preventDefault(); go(1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); go(-1) }
  else if (e.key === 'Enter') { e.preventDefault(); flat.value[sel.value]?.go() }
}
const idx = (it: Item) => flat.value.indexOf(it)
</script>

<template>
  <Teleport to="body">
    <template v-if="spot.open">
      <div class="spscrim fixed" @click="close"></div>
      <div class="spot fixed" role="dialog" :aria-label="t('general.search')">
        <div class="spinp"><Icon name="search" /><input ref="inp" v-model="q" name="ws-suche" role="searchbox" :aria-label="t('general.search')" type="search" data-bwignore data-1p-ignore data-lpignore="true" data-form-type="other" :placeholder="t('general.search')" autocomplete="off" spellcheck="false" @keydown="key" /><kbd>esc</kbd></div>
        <template v-if="q.trim().length >= 2">
          <div v-if="!flat.length && !busy" class="spres"><div class="empty"><Icon name="search" /><b>{{ t('general.noHits') }}</b></div></div>
          <div v-else-if="flat.length" class="spres" :aria-busy="busy">
            <template v-for="g in groups" :key="g.name">
              <div class="spg">{{ g.name }}</div>
              <button v-for="it in g.items" :key="it.key" type="button" class="spi" :class="{ on: idx(it) === sel }" @mouseenter="picked = it.key" @click="it.go()">
                <span v-if="it.letter" class="avatar sm" :style="it.face">{{ it.letter }}</span>
                <span v-else class="spic" :style="{ background: `color-mix(in srgb, ${it.color} 16%, var(--paper))`, color: it.color }"><Icon :name="it.icon!" /></span>
                <span class="spt"><b>{{ it.title }}</b><small>{{ it.sub }}<span v-if="it.meta" class="spm2">{{ it.sub ? ' · ' : '' }}{{ it.meta }}</span></small></span><span class="spm">{{ it.meta }}</span><kbd v-if="idx(it) === sel" class="spk">↵</kbd>
              </button>
            </template>
          </div>
          <div v-if="flat.length" class="spf"><span v-if="busy" class="spin"></span><span><kbd>↑</kbd><kbd>↓</kbd> {{ t('general.choose') }}</span><span><kbd>↵</kbd> {{ t('general.opens') }}</span><span><kbd>esc</kbd> {{ t('general.closes') }}</span></div>
        </template>
      </div>
    </template>
  </Teleport>
</template>
