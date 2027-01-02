// Interface texts in German and English. One file per area in de/ and en/, one line per key.
// German defines the keys; if English lacks one or has one too many, TypeScript reports it at build time.
import { reactive } from 'vue'
import deCalendar from './de/calendar'
import deContacts from './de/contacts'
import deNotes from './de/notes'
import deGeneral from './de/general'
import deMail from './de/mail'
import deSettings from './de/settings'
import deTasks from './de/tasks'
import enCalendar from './en/calendar'
import enContacts from './en/contacts'
import enNotes from './en/notes'
import enGeneral from './en/general'
import enMail from './en/mail'
import enSettings from './en/settings'
import enTasks from './en/tasks'

export type Lang = 'de' | 'en'
const de = { calendar: deCalendar, contacts: deContacts, general: deGeneral, mail: deMail, notes: deNotes, settings: deSettings, tasks: deTasks }
const texts = { de, en: { calendar: enCalendar, contacts: enContacts, general: enGeneral, mail: enMail, notes: enNotes, settings: enSettings, tasks: enTasks } }
type Texts = typeof de
export type Key = { [A in keyof Texts]: `${A}.${keyof Texts[A] & string}` }[keyof Texts]

export const i18n = reactive({ lang: (document.documentElement.lang === 'en' ? 'en' : 'de') as Lang })
export function setLang(l: Lang) { i18n.lang = l; document.documentElement.lang = l }

/** t('calendar.new') or with values: t('calendar.until', { day }). Two forms [one, many] are chosen by n. */
export function t(key: Key, p: Record<string, string | number> = {}): string {
  const [area, name] = key.split('.') as [keyof Texts, string]
  const x = (texts[i18n.lang][area] as Record<string, string | readonly string[]>)[name]
  return (typeof x === 'string' ? x : x[p.n === 1 ? 0 : 1]).replace(/\{(\w+)\}/g, (_, k: string) => String(p[k] ?? ''))
}

/** English means British */
export const locale = () => (i18n.lang === 'de' ? 'de-DE' : 'en-GB')
