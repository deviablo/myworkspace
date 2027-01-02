// Calendar: events, scheduled tasks, subscriptions, who is where. Times are always day (Y-m-d), start and duration in minutes.
import { phoneScreen } from '../screen'
import { reactive } from 'vue'
import { api, pref, state, toast } from '../api'
import { type Key, t } from '../i18n'
import { shortDay, time } from '../i18n/format'
import type { Origin, Repeat } from '../tasks/store'
import { keep } from '../undo'

export interface Span { day: string; start: number; minutes: number }
export interface CalMember { id: number; name: string; first: string; color: string; avatar?: string | null }
export interface Guest { email: string; name: string; status?: string }
export type News = { kind: 'invited' } | { kind: 'booked' } | { kind: 'changed'; what: ('date' | 'time' | 'title' | 'place')[] } | { kind: 'declined'; who: string; day: string; series: '' | 'one' | 'following' }
/** My own event or one I am invited to (host = false) */
export interface CalEvent extends Span {
  id: number; title: string; location: string; note: string; private: boolean; repeat: string; days?: number[]; until: string | null
  owner: number; host: boolean; cancelled: boolean; with: { id: number; out: boolean }[]; guests: Guest[]
  news: News | null; reminder: number | null; blocker: number; origin?: Origin
}
/** occ: occurrence of a routine */
export interface Slot extends Span { task: number; occ: string | null; title: string; note: string; team: boolean; private: boolean; repeat: Repeat; days: number[]; project: number | null; done: boolean; missed: boolean; origin: Origin }
/** title is null if it is not for others to see */
export interface Other extends Span { who: number; title: string | null; busy: boolean; away?: boolean; location?: string }
export interface Absence extends Span { id: number; kind: Place }
export interface Feed extends Span { id: number; sub: number; title: string; location: string }
export interface Sub { id: number; name: string; color: string; url: string; error: string | null; blocking: boolean; shown: boolean }
export type Place = 'home' | 'away'
export interface Presence { me: Place | null; can: Place[]; people: { id: number; place: Place; /** only during this time */ start?: number; minutes?: number }[] }
/** guest: only suggested, e.g. the sender of a mail; away: not created in the calendar, so the window shows what the day already holds */
/** off: working from home or absence (place) instead of an event; absence: id of an existing one */
export type EventForm = Partial<CalEvent> & Span & { guest?: Guest; away?: boolean; off?: boolean; place?: Place; absence?: number; /** whole days, up to and including to */ whole?: boolean; to?: string; timed?: boolean; marked?: { from: string; to: string; day: string; n: number } }

/** Most colleagues' calendars shown at the same time */
export const SHOWN = 3
/** Own tasks can be scheduled at most this many days ahead */
export const AHEAD = 14

export const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
export const parse = (s: string) => { const [y, m, d] = s.slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d) }
export const add = (s: string, n: number) => { const d = parse(s); d.setDate(d.getDate() + n); return ymd(d) }
export const wd = (s: string) => (parse(s).getDay() + 6) % 7
export const monday = (s: string) => add(s, -wd(s))
/** ISO 8601: a week belongs to the year that holds its Thursday */
export const weekNo = (s: string) => { const th = add(monday(s), 3); return Math.floor((Date.parse(th) - Date.parse(th.slice(0, 4) + '-01-01')) / 6048e5) + 1 }
export const dayNo = (s: string) => Number(s.slice(8))
export const tm = time
export const span = (x: { start: number; minutes: number }) => `${tm(x.start)} – ${tm(x.start + x.minutes)}`
export const snap = (m: number) => Math.round(m / 15) * 15
export const range = (from: string, n: number) => Array.from({ length: n }, (_, i) => add(from, i))

const saved = <T>(k: string, or: T): T => { try { return JSON.parse(pref.get(k) ?? '') as T } catch { return or } }
const mq = phoneScreen
export const cal = reactive({
  view: (pref.get('ws.cal.view') === 'month' ? 'month' : 'week') as 'week' | 'month',
  anchor: ymd(new Date()),
  today: ymd(new Date()),
  /** Minutes since midnight */
  now: 0,
  members: [] as CalMember[],
  events: [] as CalEvent[],
  slots: [] as Slot[],
  others: [] as Other[],
  feed: [] as Feed[],
  feedDays: {} as Record<string, { title: string; sub: number }[]>,
  /** Day → identifier; the names are in i18n */
  holidays: {} as Record<string, string>,
  birthdays: {} as Record<string, { name: string; id: number }[]>,
  subs: [] as Sub[],
  presence: {} as Record<string, Presence>,
  absences: [] as Absence[],
  shown: saved<number[]>('ws.cal.with', []),
  loading: false, loaded: false,
  narrow: mq.matches,
  phoneDays: 35,  // Phone: days shown from the start day, grows while scrolling
  phoneTop: '',
  jump: 0,        // Phone: "Today" scrolls to the top even if today is already selected
  form: null as EventForm | null,
  pending: null as null | { id: number; day: string },
})
mq.addEventListener('change', () => { cal.narrow = mq.matches })

function tick() { const d = new Date(); cal.now = d.getHours() * 60 + d.getMinutes(); cal.today = ymd(d) }
tick()
window.setInterval(tick, 30_000)

export const member = (id: number) => cal.members.find((m) => m.id === id)
export const colleagues = () => cal.members.filter((m) => m.id !== state.me.id)
const WHAT = { date: 'calendar.newDate', time: 'calendar.newTime', title: 'calendar.newTitle', place: 'calendar.newPlace' } as const
export function newsText(n: News): string {
  if (n.kind === 'invited') return t('calendar.newInvite')
  if (n.kind === 'booked') return t('calendar.newBooking')
  if (n.kind === 'changed') return n.what.map((w) => t(WHAT[w])).join(', ')
  return t(n.series === '' ? 'calendar.declined' : n.series === 'one' ? 'calendar.declinedOn' : 'calendar.declinedFrom', { name: n.who, day: shortDay(n.day) })
}
export const isPast = (x: Span) => x.day < cal.today || (x.day === cal.today && x.start + x.minutes <= cal.now)
export const subOf = (id: number) => cal.subs.find((s) => s.id === id)

export function period(): [string, number] {
  if (cal.narrow && cal.view === 'week') return [monday(cal.anchor), cal.phoneDays + 6]
  return cal.view === 'month' ? [monday(cal.anchor.slice(0, 8) + '01'), 42] : [monday(cal.anchor), 7]
}

let version = 0
/** An older response must not overwrite a newer state */
export async function load() {
  const [from, n] = period(), v = ++version
  cal.loading = true
  try {
    const r = await api<any>('GET', `/api/calendar?from=${from}&to=${add(from, n)}${cal.view === 'week' && cal.shown.length ? '&with=' + cal.shown.join(',') : ''}`)
    if (v !== version) return
    Object.assign(cal, { members: r.members, events: keep('event', r.events), slots: keep('slot', r.slots), others: r.others, feed: keep('feed', r.feed), feedDays: r.feedDays, holidays: r.holidays, birthdays: r.birthdays, subs: keep('sub', r.subscriptions), presence: r.presence, absences: keep('absence', r.absences), loaded: true })
    const left = cal.shown.filter((id) => member(id))
    if (left.length !== cal.shown.length) setShown(left)
    if (cal.pending) {
      const p = cal.pending, e = cal.events.find((x) => x.id === p.id && x.day === p.day)
      cal.pending = null
      if (e) openEvent(e)
    }
  } catch (e) { toast((e as Error).message) } finally { if (v === version) cal.loading = false }
}

export function hideGone() { Object.assign(cal, { events: keep('event', cal.events), slots: keep('slot', cal.slots), feed: keep('feed', cal.feed), subs: keep('sub', cal.subs), absences: keep('absence', cal.absences) }) }

function setShown(ids: number[]) { cal.shown = ids; pref.set('ws.cal.with', JSON.stringify(ids)) }
export function toggleShown(id: number) {
  if (!cal.shown.includes(id) && cal.shown.length >= SHOWN) return
  setShown(cal.shown.includes(id) ? cal.shown.filter((x) => x !== id) : colleagues().map((m) => m.id).filter((x) => x === id || cal.shown.includes(x)))
  load()
}

export function openEvent(e: CalEvent) {
  cal.form = { ...e, with: e.with.map((w) => ({ ...w })), guests: e.guests.map((g) => ({ ...g })) }
  if (!e.news || e.id < 0) return
  for (const x of cal.events) if (x.id === e.id) x.news = null
  api('POST', `/api/events/${e.id}/seen`).catch(() => {})
}
export function showEvent(id: number, day: string) {
  cal.view = 'week'; cal.anchor = day; cal.pending = { id, day }
  if (cal.loaded) load()
}
export function newEvent(x: Partial<EventForm> = {}) {
  let day = x.day ?? (cal.view === 'week' && !cal.narrow && monday(cal.anchor) > cal.today ? monday(cal.anchor) : cal.today)
  if (!x.day) while (cal.holidays[day] || wd(day) > 4) day = add(day, 1)
  const taken = [...cal.events, ...cal.slots, ...awayAt(day).filter((a) => a.kind === 'away')].filter((e) => e.day === day)
  let start = day === cal.today ? Math.max(540, Math.ceil(cal.now / 30) * 30) : 540
  while (start < 1380 && taken.some((e) => e.start < start + 60 && e.start + e.minutes > start)) start += 30
  if (start > 1380) start = 540
  cal.form = { day, start, minutes: 60, timed: x.start !== undefined, whole: !!x.off && x.start === undefined, ...x }
  if (!cal.narrow && cal.view === 'week' && monday(day) !== monday(cal.anchor)) cal.anchor = day
}

export async function newEventElsewhere(x: Partial<EventForm>) {
  tick()
  const r = await api<{ members: CalMember[]; events: CalEvent[]; slots: Slot[]; feed: Feed[]; holidays: Record<string, string>; presence: Record<string, Presence>; absences: Absence[] }>('GET', `/api/calendar?from=${cal.today}&to=${add(cal.today, 28)}`)
  if (!cal.members.length) cal.members = r.members
  const taken = [...r.events.filter((e) => !e.cancelled), ...r.slots, ...r.feed, ...r.absences.filter((a) => a.kind === 'away')]
  const free = (day: string, s: number) => !taken.some((e) => e.day === day && e.start < s + 60 && e.start + e.minutes > s)
  for (const day of range(cal.today, 28)) {
    if (wd(day) > 4 || r.holidays[day] || r.presence[day]?.me === 'away') continue
    for (let s = day === cal.today ? Math.max(540, Math.ceil((cal.now + 1) / 30) * 30) : 540; s <= 960; s += 30) if (free(day, s)) { cal.form = { day, start: s, minutes: 60, away: true, ...x }; return }
  }
  cal.form = { day: add(cal.today, 1), start: 540, minutes: 60, away: true, ...x }
}

type Ask = 'calendar.askChange' | 'calendar.askMove' | 'calendar.askDelete' | 'calendar.askDecline'
export const scope = reactive({ ask: null as null | { title: string; what: Ask; /** this many connected days, instead of a recurring event */ days?: number; task?: boolean; pick: (s: 'one' | 'following' | null) => void } })
export const askScope = (title: string, what: Ask, days?: number, task?: boolean) => new Promise<'one' | 'following' | null>((pick) => { scope.ask = { title, what, days, task, pick: (s) => { scope.ask = null; pick(s) } } })

/** With minutes only its length changes */
export async function moveEvent(e: CalEvent, to: { day: string; start: number; minutes?: number }, copy: boolean) {
  const was = { day: e.day, start: e.start, minutes: e.minutes }, sized = to.minutes !== undefined
  if (!copy && to.day === was.day && to.start === was.start && (!sized || to.minutes === was.minutes)) return
  const when = sized ? span({ start: to.start, minutes: to.minutes! }) : `${shortDay(to.day)}, ${tm(to.start)}`
  try {
    if (copy) {
      await api('POST', '/api/events', { title: e.title, ...to, minutes: e.minutes, location: e.location, note: e.note, private: e.private, reminder: e.reminder, blocker: e.blocker })
      toast(t('calendar.copied', { when }))
    } else {
      Object.assign(e, to)
      const s = e.repeat ? await askScope(e.title, sized ? 'calendar.askChange' : 'calendar.askMove') : ''
      if (s === null) { Object.assign(e, was); return }
      const r = await api<{ warning?: string | null }>('PATCH', `/api/events/${e.id}`, { ...to, ...(s ? { scope: s, occ: was.day } : {}) })
      toast(r.warning || t(sized ? (e.guests.length ? 'calendar.resizedGuests' : 'calendar.resized') : e.guests.length ? 'calendar.movedGuests' : 'calendar.moved', { when }), s || e.guests.length || e.with.length ? undefined
        : async () => { await api('PATCH', `/api/events/${e.id}`, was); load() })
    }
  } catch (x) { toast((x as Error).message) }
  load()
}

export const PLACES: Record<Place, { name: Key; icon: string }> = { home: { name: 'calendar.home', icon: 'home' }, away: { name: 'calendar.away', icon: 'moon' } }
export const paint = reactive({ on: null as null | { kind: Place; from: string; to: string } })
export function placeOf(day: string): Place | null {
  const p = cal.presence[day], x = paint.on
  return p ? (x && p.can.includes(x.kind) && day >= x.from && day <= x.to ? x.kind : p.me) : null
}
/** If the whole day is marked, partial absences are ignored */
export const awayAt = (day: string) => (placeOf(day) === 'away' ? [] : cal.absences.filter((a) => a.day === day && a.kind !== placeOf(day)))
export function openAbsence(a: Absence) { cal.form = { day: a.day, start: a.start, minutes: a.minutes, off: true, place: a.kind, absence: a.id } }
/** Weekends and holidays do not count as a gap between connected days */
export async function openMark(day: string) {
  const kind = placeOf(day)
  if (!kind) return
  const r = await api<{ presence: Record<string, Presence>; holidays: Record<string, string> }>('GET', `/api/calendar?from=${add(day, -31)}&to=${add(day, 32)}`)
  const run = [day]
  for (const step of [-1, 1]) for (let d = add(day, step); r.presence[d]; d = add(d, step)) {
    if (r.presence[d].me !== kind) { if (!r.presence[d].can.includes(kind)) continue; break }
    run.push(d)
  }
  run.sort()
  const from = run[0], to = run[run.length - 1]
  cal.form = { day: from, to, start: 540, minutes: 60, off: true, whole: true, place: kind, marked: { from, to, day, n: run.length } }
}
export async function moveAbsence(a: Absence, to: { day: string; start: number; minutes?: number }) {
  const x = { day: to.day, start: to.start, minutes: to.minutes ?? a.minutes, kind: a.kind }
  if (x.day === a.day && x.start === a.start && x.minutes === a.minutes) return
  // Only on own workdays; within the same day the time may always change
  if (x.day !== a.day && !cal.presence[x.day]?.can.includes(a.kind)) { toast(t('calendar.notWorking', { day: shortDay(x.day) })); return }
  Object.assign(a, x)
  try { await api('PATCH', `/api/absences/${a.id}`, x); toast(t('calendar.resized', { when: `${shortDay(x.day)}, ${span(x)}` })) } catch (e) { toast((e as Error).message) }
  load()
}

/** Private and cancelled events and private and overdue tasks do not count */
export function weekShare() {
  const days = range(monday(cal.narrow && cal.view === 'week' && cal.phoneTop ? cal.phoneTop : cal.anchor), 7), sum = (l: Span[]) => l.reduce((n, x) => n + (days.includes(x.day) ? x.minutes : 0), 0)
  const events = sum(cal.events.filter((e) => !e.cancelled && !e.private)), tasks = sum(cal.slots.filter((s) => !s.missed && !s.private)), all = events + tasks
  return { events, tasks, share: all ? Math.round((events / all) * 100) : 0 }
}

export interface Mark { key: string; kind: 'hol' | 'bday' | 'feed' | Place; icon: string; color: string; name: string; tip: string; person?: CalMember; count?: number; contact?: number }
const KIND = { hol: ['calendar.holiday', 'popper', 'var(--k-hol)'], bday: ['calendar.birthday', 'cake', 'var(--k-bday)'], feed: ['calendar.subscribed', 'globe', 'var(--k-feed)'], home: ['calendar.home', 'home', 'var(--k-home)'], away: ['calendar.away', 'moon', 'var(--k-away)'] } as const
/** Up to four circles are shown one by one, otherwise grouped by kind, so never more than five */
export function marks(day: string): Mark[] {
  const l: Mark[] = []
  const push = (kind: Mark['kind'], key: string, name: string, x: Partial<Mark> = {}) => l.push({ kind, key: kind + key, name, icon: KIND[kind][1], color: KIND[kind][2], tip: `${name}\n${t(KIND[kind][0])}`, ...x })
  if (cal.holidays[day]) push('hol', '', t(`calendar.${cal.holidays[day]}` as Key))
  for (const b of cal.birthdays[day] ?? []) push('bday', String(b.id), b.name, { contact: b.id })
  ;(cal.feedDays[day] ?? []).forEach((f, i) => push('feed', String(i), f.title, { color: subOf(f.sub)?.color ?? KIND.feed[2], tip: `${f.title}\n${subOf(f.sub)?.name ?? ''}` }))
  for (const p of cal.presence[day]?.people ?? []) { const m = member(p.id); if (m) push(p.place, `${m.id}-${p.start ?? ''}`, m.name, { person: m, color: m.color, ...(p.minutes ? { tip: `${m.name}\n${t(PLACES[p.place].name)} ${span({ start: p.start!, minutes: p.minutes })}` } : {}) }) }
  if (l.length <= 4) return l
  return (Object.keys(KIND) as Mark['kind'][]).flatMap((k) => {
    const g = l.filter((x) => x.kind === k)
    return g.length < 2 ? g : [{ key: k, kind: k, icon: KIND[k][1], color: KIND[k][2], name: t(KIND[k][0]), count: g.length, tip: `${t(KIND[k][0])}\n${g.map((x) => x.name).join('\n')}` }]
  })
}

/** from and to: time span of all entries placed side by side */
export function columns<T extends { start: number; minutes: number }>(list: T[]): (T & { col: number; cols: number; from: number; to: number })[] {
  const all = list.map((x) => ({ ...x, col: 0, cols: 1, from: 0, to: 0 })).sort((a, b) => a.start - b.start || b.minutes - a.minutes)
  let group: typeof all = [], end = -1
  const flush = () => { const n = Math.max(0, ...group.map((x) => x.col + 1)); const from = Math.min(...group.map((x) => x.start)), to = Math.max(...group.map((x) => x.start + x.minutes)); group.forEach((x) => { Object.assign(x, { cols: n, from, to }) }); group = [] }
  for (const x of all) {
    if (x.start >= end) flush()
    const used = group.filter((g) => g.start + g.minutes > x.start).map((g) => g.col)
    while (used.includes(x.col)) x.col++
    group.push(x)
    end = Math.max(group.length > 1 ? end : 0, x.start + x.minutes)
  }
  flush()
  return all
}
