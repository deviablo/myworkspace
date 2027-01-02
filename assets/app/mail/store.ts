import { reactive } from 'vue'
import { api, avStyle, BOX_COLOR, boxStyle, pref, state, toast } from '../api'
import { onChange } from '../changes'
import { type Key, t } from '../i18n'

export interface TeamMember { id: number; name: string; color: string; avatar?: string | null }
export interface Account { id: number; name: string; address: string; displayName: string; shared: boolean; avatar: string | null; unread: number; error: string | null; main: boolean; team: TeamMember[]; manage: boolean }
export interface Folder { path: string; name: string; parent: string; special: string; unread: number; total: number }
export interface Addr { name: string; addr: string }
/** Shared mailbox. by: responsible (was, if done); live: replying now; from: previously responsible; news: it was taken over from me */
export interface ThreadState { status: 'open' | 'work' | 'done'; by: number | null; since: string; doneBy: number | null; live: number | null; away: boolean; answered: boolean; from: number | null; news: boolean }
export interface Thread { thread: string; uid: number; uids: number[]; from: string; fromAddr: string; to: Addr[]; subject: string; date: string; seen: boolean; att: boolean; count: number; unreadCount: number; preview: string; messageId: string; references: string[]; /** own provider confirms the sender */ real: boolean; state?: ThreadState; acct?: number; folder?: string; special?: string; folderName?: string }
export interface Att { index: number; name: string; size: number; mime: string; inline: boolean; cid: string }
export interface Msg { uid: number; folder: string; from: string; fromAddr: string; to: Addr[]; cc: Addr[]; replyTo: Addr[]; subject: string; date: string; messageId: string; references: string[]; attachments: Att[]; sentBy: number | null; real: boolean; /** is in the sent folder */ own: boolean }
export interface Links { tasks: { id: number; title: string; team: boolean; done: boolean }[]; events: { id: number; title: string; day: string; start: number }[] }
/** A search hit may be from another mailbox */
export interface Open { acct: number; folder: string; thread: string; messages: Msg[]; blocked: number; trusted: boolean; /** images allowed, but the sender is not verified this time */ unsure: boolean; state: ThreadState | null; links: Links }

export const SPECIAL: Record<string, [Key, string]> = { in: ['mail.inbox', 'inbox'], dr: ['mail.drafts', 'draft'], se: ['mail.sent', 'send'], ar: ['mail.archive', 'archive'], sp: ['mail.spam', 'spam'], tr: ['mail.trash', 'trash'] }
export const ORDER = ['in', 'dr', 'se', 'ar', 'sp', 'tr']
export const EMPTY: Record<string, [string, Key]> = { in: ['inbox', 'mail.noMail'], dr: ['draft', 'mail.noDrafts'], se: ['send', 'mail.noSent'], ar: ['archive', 'mail.noArchive'], sp: ['spam', 'mail.noSpam'], tr: ['trash', 'mail.noTrash'] }
export const FILTERS: Record<string, [Key, string, Key]> = { all: ['mail.all', '', 'mail.noMail'], unread: ['mail.onlyUnread', 'inbox', 'mail.noUnread'], att: ['mail.onlyAtt', 'clip', 'mail.noAtt'] }
const ACC_COLORS = ['#3b82c4', '#7a6ff0', '#2e9d76', '#e8a33d', '#c2457a']
const PAL = ['#3b82c4', '#2e9d76', '#7a6ff0', '#e8a33d', '#2a9db0', '#c2457a', '#8a6a4f', '#5f8f3a']
export const colorFor = (s: string) => PAL[[...(s || '?')].reduce((a, c) => a + c.charCodeAt(0), 0) % PAL.length]
export const accFace = (a: Account) => (a.shared ? boxStyle(a) : state.me.avatar ? avStyle(state.me) : { background: accColor(a) })
export const accColor = (a: Account) => (a.shared ? BOX_COLOR : ACC_COLORS[mail.accounts.filter((x) => !x.shared).indexOf(a) % ACC_COLORS.length])

export const mail = reactive({
  accounts: [] as Account[],
  acct: Number(pref.get('ws.mail.acct')) || 0,
  folders: [] as Folder[],
  folder: 'INBOX',
  threads: [] as Thread[],
  total: 0,
  page: 1,
  perPage: 50,
  filter: 'all',
  done: false,
  sort: 'new' as 'new' | 'old',
  /** If set, the list shows the hits from all mailboxes */
  q: '',
  drag: null as string[] | null,
  sel: [] as string[],
  cur: null as string | null,
  open: null as Open | null,
  /** Opened from elsewhere; stays open even if it is not on this page of the list */
  pinned: null as Thread | null,
  images: false,
  loading: false,
  reading: false,
  error: '' as string,
})

export const account = () => mail.accounts.find((a) => a.id === mail.acct) ?? mail.accounts[0]
export const folderOf = (path: string) => mail.folders.find((f) => f.path === path)
export const special = (role: string) => mail.folders.find((f) => f.special === role)?.path
export const folderName = (f?: Folder) => (f ? (f.special ? t(SPECIAL[f.special][0]) : f.name) : '')
export const curRole = () => (mail.q ? '' : folderOf(mail.folder)?.special ?? '')

export const mailNews = () => mail.accounts.some((a) => a.unread > 0)
export function startMail() {
  loadAccounts().catch(() => {})
  for (const a of ['mail', 'people'] as const) onChange(a, () => { loadAccounts().catch(() => {}) })
}
export async function loadAccounts() {
  if (mail.acct < 0) return
  mail.accounts = await api<Account[]>('GET', '/api/mail/accounts')
  if (!mail.accounts.some((a) => a.id === mail.acct)) mail.acct = mail.accounts[0]?.id ?? 0
}

/** On switching folder or mailbox: the old rows disappear at once, and a response still under way no longer counts */
export function leave() {
  seq++
  Object.assign(mail, { threads: [], total: 0, cur: null, open: null, sel: [], page: 1, reading: false, pinned: null, loading: true })
}
export async function selectAccount(id: number) {
  mail.acct = id
  pref.set('ws.mail.acct', String(id))
  leave()
  Object.assign(mail, { folder: 'INBOX', folders: [], filter: 'all', done: false, q: '' })
  await loadFolders()
  await loadList()
}

export async function loadFolders() {
  if (mail.acct <= 0) return
  const acct = mail.acct
  mail.error = ''
  try {
    const l = await api<Folder[]>('GET', `/api/mail/${acct}/folders`)
    if (acct !== mail.acct) return
    mail.folders = l
    const a = account(); const inb = mail.folders.find((f) => f.special === 'in')
    if (a && inb) { a.unread = inb.unread; a.error = null }
  } catch (e: any) {
    if (acct !== mail.acct) return
    mail.error = e.message; mail.loading = false
    const a = account(); if (a) a.error = e.message
    mail.folders = []
  }
}

export const inTeam = () => !!account()?.shared && curRole() === 'in' && !mail.q
let seq = 0
export async function loadList(quiet = false) {
  if (mail.q) { if (!quiet) await searchMail(); return }
  if (mail.acct <= 0 || mail.error) return
  const n = ++seq, acct = mail.acct, folder = mail.folder
  if (!quiet) mail.loading = true
  try {
    const p = new URLSearchParams({ folder, filter: mail.filter, page: String(mail.page), ...(inTeam() && mail.done ? { done: '1' } : {}) })
    const r = await api<{ threads: Thread[]; total: number; perPage: number; open?: number }>('GET', `/api/mail/${acct}/list?${p}`)
    if (n !== seq) return
    // Every row knows where it comes from; done conversations are in the archive on the mail server
    const at = inTeam() && mail.done ? special('ar') ?? folder : folder
    r.threads.forEach((x) => { x.acct = acct; x.folder = at })
    if (r.open !== undefined) { const a = account(), f = folderOf(mail.folder); if (a) a.unread = r.open; if (f) f.unread = r.open }
    mail.threads = r.threads; mail.total = r.total; mail.perPage = r.perPage
    if (mail.cur && mail.cur !== mail.pinned?.thread && !r.threads.some((x) => x.thread === mail.cur)) { mail.cur = null; mail.open = null }
    mail.sel = mail.sel.filter((s) => r.threads.some((x) => x.thread === s))
  } finally { if (n === seq) mail.loading = false }
}

async function reload(ids: string[] = []) {
  await Promise.all([loadList(true), loadFolders()])
  if (!mail.q) return
  for (const x of threadsBy(ids)) {
    const y = await api<Thread & { folder: string }>('GET', `/api/mail/${x.acct}/find?message=${encodeURIComponent(x.messageId)}`).catch(() => null)
    if (y) Object.assign(x, { folder: y.folder, uid: y.uid, uids: y.uids, special: y.folder === 'INBOX' ? 'in' : '', folderName: mail.folders.find((f) => f.path === y.folder)?.name ?? x.folderName })
    else mail.threads = mail.threads.filter((z) => z !== x)
  }
  const cur = mail.threads.find((x) => x.thread === mail.cur)
  if (cur && ids.includes(cur.thread)) await openThread(cur, mail.images)
}

export async function searchAll(q: string, found: (l: Thread[], more: boolean) => void) {
  await Promise.all(mail.accounts.map((a) => api<{ threads: Thread[]; more: boolean }>('GET', `/api/mail/${a.id}/search?q=${encodeURIComponent(q)}`).then((r) => found(r.threads, r.more)).catch(() => {})))
}
export const newestFirst = (a: Thread, b: Thread) => +new Date(b.date) - +new Date(a.date)
async function searchMail() {
  const n = ++seq
  mail.loading = true; mail.threads = []; mail.total = 0; mail.perPage = Infinity
  await searchAll(mail.q, (l) => { if (n === seq) mail.threads = [...mail.threads, ...l].sort(newestFirst) })
  if (n === seq) mail.loading = false
}
export async function showHits(q: string) {
  mail.q = q; mail.done = false; mail.cur = null; mail.open = null; mail.sel = []; mail.reading = false; mail.pinned = null; mail.page = 1
  await loadList()
}
export async function endSearch() { mail.q = ''; mail.cur = null; mail.open = null; mail.sel = []; mail.reading = false; await loadList() }

/** peek: opened automatically, stays unread until the mail itself is clicked */
export async function openThread(x: Thread, images = false, peek = false) {
  mail.cur = x.thread; mail.reading = true; mail.sel = []
  if (!images) mail.images = false
  const acct = x.acct ?? mail.acct, folder = x.folder ?? mail.folder
  const r = await api<Omit<Open, 'acct' | 'folder'>>('GET', `/api/mail/${acct}/thread?folder=${encodeURIComponent(folder)}&uids=${x.uids.join(',')}&thread=${x.thread}${images ? '&images=1' : ''}${peek ? '&peek=1' : ''}`)
  if (mail.cur !== x.thread) return
  mail.open = { ...r, acct, folder }
  if (x.unreadCount && !peek) {
    x.unreadCount = 0; x.seen = true
    if (acct !== mail.acct) return
    // In a shared mailbox the count is not unread mail but what nobody has taken over yet
    const a = account(), f = folderOf(folder)
    if (f && !(a?.shared && f.special === 'in')) f.unread = Math.max(0, f.unread - 1)
    if (a && !a.shared && f?.special === 'in') a.unread = Math.max(0, a.unread - 1)
  }
}

export async function loadLinks() {
  const o = mail.open
  if (!o) return
  const l = await api<Links>('POST', `/api/mail/${o.acct}/links`, { messages: o.messages.map((m) => m.messageId) }).catch(() => null)
  if (l && mail.open === o) o.links = l
}

export const threadsBy = (ids: string[]) => mail.threads.filter((x) => ids.includes(x.thread))
export type Act = 'read' | 'unread' | 'archive' | 'spam' | 'inbox' | 'trash' | 'delete' | 'move'
const DONE: Record<Act, Key> = { read: 'mail.isRead', unread: 'mail.isUnread', archive: 'mail.isArchived', spam: 'mail.isSpam', inbox: 'mail.toInbox', trash: 'mail.toTrash', move: 'mail.isMoved', delete: 'mail.isDeleted' }

export type Case = 'take' | 'free' | 'done' | 'reopen'
export async function caseOn(what: Case, ts: Thread[]) {
  const by = new Map<number, Thread[]>()
  for (const x of ts) { const a = x.acct ?? mail.acct; by.set(a, [...(by.get(a) ?? []), x]) }
  const undo: (() => Promise<unknown>)[] = []
  for (const [acct, list] of by) {
    const r = await api<{ items: unknown[] }>('POST', `/api/mail/${acct}/case`, { do: what, items: list.map((x) => ({ thread: x.thread, folder: x.folder ?? mail.folder, uids: x.uids })) })
    undo.push(() => api('POST', `/api/mail/${acct}/case`, { do: 'undo', items: r.items }))
  }
  const ids = ts.map((x) => x.thread)
  if ((what === 'done' || what === 'reopen') && !mail.q) { if (ids.includes(mail.cur ?? '')) { mail.cur = null; mail.open = null; mail.reading = false; mail.pinned = null } mail.sel = [] }
  await reload(ids)
  if (what === 'done') toast(t('mail.isDone', { n: ts.length }), async () => { for (const f of undo) await f(); await reload(ids) })
}

export async function act(kind: Act, ids: string[], target?: string) {
  // In a shared inbox, archiving always means done, for everyone
  const all = threadsBy(ids), team = kind === 'archive' ? all.filter((x) => mail.accounts.find((a) => a.id === x.acct)?.shared && x.folder === 'INBOX') : []
  if (team.length) await caseOn('done', team)
  const ts = all.filter((x) => !team.includes(x)), n = ts.length
  if (!n) return
  const from = new Map<string, { acct: number; folder: string; uids: number[] }>()
  for (const x of ts) {
    const acct = x.acct ?? mail.acct, folder = x.folder ?? mail.folder, k = acct + '|' + folder
    if (!from.has(k)) from.set(k, { acct, folder, uids: [] })
    from.get(k)!.uids.push(...x.uids)
  }
  const undo: (() => Promise<unknown>)[] = []
  for (const s of from.values()) {
    const r = await api<{ moved: { folder: string | null; uids: number[] } }>('POST', `/api/mail/${s.acct}/action`, { folder: s.folder, uids: s.uids, action: kind, target })
    if (r.moved.folder && r.moved.uids.length) undo.push(() => api('POST', `/api/mail/${s.acct}/action`, { folder: r.moved.folder, uids: r.moved.uids, action: 'move', target: s.folder }))
  }
  const text = t(DONE[kind], { n, name: folderName(folderOf(target ?? '')) })
  if (kind === 'read' || kind === 'unread') {
    ts.forEach((x) => { x.unreadCount = kind === 'unread' ? 1 : 0; x.seen = kind === 'read' })
    toast(text)
    await loadFolders()
    return
  }
  if (ids.includes(mail.cur ?? '')) { mail.cur = null; mail.open = null; mail.reading = false }
  mail.sel = []
  if (mail.q) mail.threads = mail.threads.filter((x) => !ids.includes(x.thread))
  await Promise.all([loadList(true), loadFolders()])
  toast(text, undo.length ? async () => { for (const f of undo) await f(); await Promise.all([loadList(true), loadFolders()]) } : undefined)
}

/** "Name <address>"; an unquoted comma in the name would separate two recipients */
export const addrLine = (x: Addr) => (x.name ? `${/[,;<>@"]/.test(x.name) ? `"${x.name.replace(/[<>"]/g, '')}"` : x.name} <${x.addr}>` : x.addr)
export const plain = (html: string) => { const el = document.createElement('div'); el.innerHTML = html; return (el.textContent || '').replace(/\s+/g, ' ').trim() }

/** compose.ts registers itself here */
let draftFound: (x: Thread & { acct: number; folder: string }) => void = () => {}
export function onDraft(f: typeof draftFound) { draftFound = f }

export async function openNew(box: number, uid: number) {
  if (!mail.accounts.length) await loadAccounts()
  if (!mail.accounts.some((a) => a.id === box)) return
  if (mail.acct !== box || !mail.folders.length) { mail.acct = box; pref.set('ws.mail.acct', String(box)); await loadFolders() }
  Object.assign(mail, { folder: mail.folders.find((f) => f.special === 'in')?.path ?? 'INBOX', filter: 'all', done: false, q: '', page: 1, sel: [], pinned: null, cur: null, open: null })
  await loadList()
  const x = uid ? mail.threads.find((y) => y.uids.includes(uid)) : undefined
  if (x) await openThread(x)
}
export async function openHit(x: Thread & { acct: number; folder: string }) {
  if (mail.acct !== x.acct || !mail.folders.length) { mail.acct = x.acct; pref.set('ws.mail.acct', String(x.acct)); await loadFolders() }
  mail.folder = x.folder; mail.filter = 'all'; mail.done = false; mail.q = ''; mail.page = 1; mail.sel = []; mail.pinned = { ...x }
  await loadList()
  if (folderOf(x.folder)?.special === 'dr') { mail.pinned = null; draftFound(x); return }
  await openThread(mail.threads.find((y) => y.thread === x.thread) ?? x)
}
