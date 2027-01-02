// Card in the open workspace: reminders, and what the service worker passes on because the window is visible.
// If it is not, a system notification is shown instead (push.ts). Never both.
import { reactive } from 'vue'
import { api } from './api'
import { push } from './push'
import { tm } from './cal/store'
import { t } from './i18n'

interface Reminder { id: number; day: string; start: number; title: string; at: string; location: string; minutes: number }
export interface Card { title: string; text: string; url: string }
export const reminders = reactive({ card: null as Card | null })

export function inTime(m: number): string {
  if (m === 0) return t('general.now')
  if (m >= 1440) return t('general.tomorrow')
  return m >= 60 ? t('general.inHours', { n: Math.round(m / 60) }) : t('general.inMinutes', { n: m })
}
/** Safari and the iPhone demand a system notification for every push message, even with the window open; then there is no card (as in public/sw.js) */
const system = () => push.state === 'on' && /AppleWebKit/.test(navigator.userAgent) && !/Chrome|Chromium|Edg|Android/.test(navigator.userAgent)

const shown = new Set<string>(JSON.parse(sessionStorage.getItem('ws.reminded') || '[]'))
const timers: number[] = []

export function show(key: string, card: Card) {
  if (shown.has(key)) return
  shown.add(key)
  sessionStorage.setItem('ws.reminded', JSON.stringify([...shown]))
  reminders.card = card
}
function fire(r: Reminder) {
  if (document.visibilityState !== 'visible' || system()) return
  show(`${r.id}|${r.day}|${r.start}`, { title: r.title, text: [tm(r.start), inTime(r.minutes), r.location].filter(Boolean).join(' · '), url: `/calendar?event=${r.id}&day=${r.day}` })
}

async function refresh() {
  timers.splice(0).forEach((x) => window.clearTimeout(x))
  try {
    const list = await api<Reminder[]>('GET', '/api/reminders')
    for (const r of list) {
      const ms = new Date(r.at).getTime() - Date.now()
      // If the window was closed, a notification has already been shown
      if (ms <= 0) { if (push.state === 'off' || push.state === 'none' || push.state === 'blocked' || push.state === 'app') fire(r) }
      else if (ms < 6 * 60000) timers.push(window.setTimeout(() => fire(r), ms))
    }
  } catch { /* next time */ }
}

export function startReminders() {
  refresh()
  window.setInterval(refresh, 5 * 60000)
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refresh() })
}
