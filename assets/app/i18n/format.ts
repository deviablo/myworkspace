// Days are always Y-m-d, times are minutes since midnight
import { i18n, locale, t } from './index'

const en = () => i18n.lang === 'en'
const date = (d: string) => new Date(Number(d.slice(0, 4)), Number(d.slice(5, 7)) - 1, Number(d.slice(8, 10)))
const list = (n: number, at: (i: number) => Date, o: Intl.DateTimeFormatOptions, l: string) => Array.from({ length: n }, (_, i) => at(i).toLocaleDateString(l, o))
const make = (l: string) => ({
  days: list(7, (i) => new Date(2024, 0, 1 + i), { weekday: 'long' }, l),
  short: list(7, (i) => new Date(2024, 0, 1 + i), { weekday: 'short' }, l).map((x) => x.replace('.', '')),
  months: list(12, (i) => new Date(2024, i, 1), { month: 'long' }, l),
})
const all: Record<string, ReturnType<typeof make>> = {}
const names = () => (all[locale()] ??= make(locale()))
const wd = (d: string) => (date(d).getDay() + 6) % 7

/** 0 = Monday */
export const weekday = (i: number) => names().days[i]
export const weekdayShort = (i: number) => names().short[i]
export const weekdayLetter = (i: number) => weekday(i)[0]
export const weekdays = () => names().short
export const month = (d: string) => names().months[Number(d.slice(5, 7)) - 1]
export const monthShort = (d: string) => { const m = month(d); return m.length < 5 ? m : m.slice(0, 3) + (en() ? '' : '.') }
export const dayDot = (d: string) => Number(d.slice(8, 10)) + (en() ? '' : '.')

/** "Di 12.1.", "Tue 12 Jan" */
export const shortDay = (d: string) => `${weekdayShort(wd(d))} ${en() ? `${dayDot(d)} ${monthShort(d)}` : `${dayDot(d)}${Number(d.slice(5, 7))}.`}`
export const longDay = (d: string) => `${weekday(wd(d))}, ${dayDot(d)} ${month(d)}`
/** "9:00"; the end of the day is "24:00" */
export const time = (m: number) => `${Math.floor(m / 60)}:${String(m % 60).padStart(2, '0')}`
export const number = (n: number) => n.toLocaleString(locale())
export const duration = (m: number) => (m < 60 ? t('general.minutes', { n: m }) : t('general.hours', { h: number(m / 60) }))

/** Weeks in the header: "11.–17. Januar 2027", "28 December 2026 – 3 January 2027" */
export function weekRange(a: string, b: string): string {
  if (a.slice(0, 7) === b.slice(0, 7)) return `${dayDot(a)}–${dayDot(b)} ${month(b)} ${b.slice(0, 4)}`
  return `${dayDot(a)} ${month(a)}${a.slice(0, 4) === b.slice(0, 4) ? '' : ' ' + a.slice(0, 4)} – ${dayDot(b)} ${month(b)} ${b.slice(0, 4)}`
}
export function weekRangeShort(a: string, b: string): string {
  if (en()) return `${dayDot(a)}${a.slice(0, 7) === b.slice(0, 7) ? '' : ' ' + monthShort(a)}–${dayDot(b)} ${monthShort(b)} ${b.slice(0, 4)}`
  return `${dayDot(a)}${a.slice(0, 7) === b.slice(0, 7) ? '' : Number(a.slice(5, 7)) + '.'}–${dayDot(b)}${Number(b.slice(5, 7))}.${b.slice(0, 4)}`
}
export function dayRange(a: string, b: string): string {
  if (a === b) return `${weekdayShort(wd(a))}, ${dayDot(a)} ${monthShort(a)}`
  return `${dayDot(a)}${a.slice(0, 7) === b.slice(0, 7) ? '' : ' ' + monthShort(a)}–${dayDot(b)} ${monthShort(b)}`
}

export const clock = (d: Date) => time(d.getHours() * 60 + d.getMinutes())
const daysAgo = (d: Date) => { const n = new Date(), day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime(); return Math.round((day(n) - day(d)) / 86400000) }
/** Point in time in lists: "9:14", "Gestern", "Mittwoch", "12. Oktober" */
export function shortDate(iso: string): string {
  const d = new Date(iso), n = daysAgo(d)
  if (n === 0) return clock(d)
  if (n === 1) return t('general.yesterday')
  if (n > 1 && n < 7) return d.toLocaleDateString(locale(), { weekday: 'long' })
  return d.toLocaleDateString(locale(), d.getFullYear() === new Date().getFullYear() ? { day: 'numeric', month: 'long' } : { day: 'numeric', month: 'long', year: 'numeric' })
}
/** "Heute, 9:14", "Mittwoch, 16:20", "12. Oktober 2026, 10:00" */
export function longDate(iso: string): string {
  const d = new Date(iso), n = daysAgo(d)
  if (n === 0) return t('general.today', { time: clock(d) })
  return t('general.atTime', { time: clock(d), day: n > 0 && n < 7 ? shortDate(iso) : d.toLocaleDateString(locale(), { day: 'numeric', month: 'long', year: 'numeric' }) })
}
export function fullDate(iso: string): string {
  const d = new Date(iso)
  return t('general.atTime', { time: clock(d), day: d.toLocaleDateString(locale(), { day: 'numeric', month: 'long', year: 'numeric' }) })
}
/** Within a sentence: "heute, 9:14", "gestern, 17:40", "Mittwoch, 16:20" */
export function inlineDate(iso: string): string {
  const d = new Date(iso), n = daysAgo(d)
  return n === 0 ? t('general.todayAt', { time: clock(d) }) : n === 1 ? t('general.yesterdayAt', { time: clock(d) }) : longDate(iso)
}
export const fileSize = (n: number) => (n > 1e6 ? (n / 1e6).toLocaleString(locale(), { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' MB' : Math.max(1, Math.round(n / 1e3)) + ' KB')
