import { reactive, shallowRef } from 'vue'
import { toast } from '../api'
import { type Key, t } from '../i18n'
import { phoneScreen } from '../screen'
import { type Addr, curRole, loadFolders, loadList, mail, type Msg, onDraft, openThread, type Open } from './store'

export type Mode = 'new' | 'reply' | 'replyall' | 'forward'
export interface File { id: string; name: string; size: number; up?: boolean }
/** What a reply refers to; uids: the conversation's mails in the inbox, for "Send and mark as done" */
export interface Rel { mode: Mode; thread: string; uids: number[]; inReplyTo: string; references: string[] }
export interface Content { to: string; cc: string; bcc: string; subject: string; html: string; files: File[]; rel: Rel }
export interface Start { mode?: Mode; src?: Open; draft?: { folder: string; uid: number }; acct?: number; to?: string; subject?: string; html?: string; content?: Content }
export interface Win extends Start { id: number; mode: Mode; acct: number; min: boolean; max: boolean; dirty: boolean; /** wants to sit below the email it answers */ below?: boolean }

export const TITLE: Record<Mode, Key> = { new: 'mail.new', reply: 'mail.reply', replyall: 'mail.replyAll', forward: 'mail.forward' }
const MOST = 3, WIDTH = 554
export const windows = reactive<Win[]>([])
let next = 1
/** Place below the open email where its answer is written */
export const slot = shallowRef<HTMLElement | null>(null)
export const inline = (w: Win) => !!w.below && !!slot.value && !w.max && mail.open?.thread === w.src?.thread && mail.open?.acct === w.acct

export function fit(keep?: Win) {
  let room = Math.max(1, Math.floor((innerWidth - 120) / WIDTH)) - (keep && !keep.min ? 1 : 0)
  for (const w of windows) if (w !== keep && !inline(w) && !w.min && --room < 0) w.min = true
}
export function raise(w: Win) { w.min = false; fit(w) }

export function compose(s: Start) {
  const acct = s.acct ?? s.src?.acct ?? mail.acct, mode = s.mode ?? s.content?.rel.mode ?? 'new'
  const same = windows.find((w) => w.acct === acct && (s.draft ? w.draft?.uid === s.draft.uid && w.draft.folder === s.draft.folder : !!s.src && w.src?.thread === s.src.thread && w.mode === mode))
  if (same) { raise(same); return }
  if (windows.length >= MOST) { toast(t('mail.threeWindows')); return }
  windows.forEach((w) => { w.max = false })
  windows.unshift({ ...s, id: next++, mode, acct, min: false, max: false, dirty: false, below: !!s.src && mode !== 'forward' && !phoneScreen.matches })
  fit(windows[0])
}
onDraft((x) => compose({ acct: x.acct, draft: { folder: x.folder, uid: x.uid } }))
export function drop(w: Win) { const i = windows.findIndex((x) => x.id === w.id); if (i >= 0) windows.splice(i, 1) }

export async function refreshMail(w: Win, sent?: string) {
  if (w.acct !== mail.acct || !mail.folders.length) return
  await Promise.all([loadList(true), loadFolders()])
  const x = sent && mail.open?.thread === sent ? mail.threads.find((y) => y.thread === sent) ?? mail.pinned : null
  if (x) await openThread(x, mail.images)
}
export const refreshDrafts = (w: Win) => { if (w.acct === mail.acct && curRole() === 'dr') loadList(true).catch(() => {}) }

/** others: for "Reply all" */
export function answerTo(m: Msg): { to: Addr[]; others: Addr[] } {
  // Own mail also turns up in the archive or as a blind copy in the inbox. Replies then go to its recipients, never to oneself.
  const mine = mail.accounts.map((a) => a.address), sent = m.own || (mine.includes(m.fromAddr) && m.to.some((x) => !mine.includes(x.addr)))
  const to = sent ? m.to : m.replyTo.length ? m.replyTo : [{ name: m.from === m.fromAddr ? '' : m.from, addr: m.fromAddr }]
  return { to, others: [...(sent ? [] : m.to), ...m.cc].filter((x, i, l) => x.addr && !mine.includes(x.addr) && !to.some((y) => y.addr === x.addr) && l.findIndex((y) => y.addr === x.addr) === i) }
}

const esc = (s: string) => s.replace(/[&<>"]/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[x]!)
export const escapeHtml = esc
/** Splits addresses; a comma in quotation marks belongs to the name */
export const addresses = (s: string) => s.split(/[,;](?=(?:[^"]*"[^"]*")*[^"]*$)/).map((x) => x.trim()).filter(Boolean)
