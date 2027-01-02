import { reactive } from 'vue'
import { api } from '../api'
import { type Key, t } from '../i18n'
import { keep, remove } from '../undo'

export type Kind = 'video' | 'phone' | 'place'
export interface BookingLink {
  id: number; title: string; kinds: Kind[]; videoUrl: string; address: string; duration: number; blocker: number; lead: number; maxPerDay: number
  /** null: workdays and working hours from the settings */
  weekdays: number[] | null; from: number | null; to: number | null; url: string
}
export const MAX = 3
export const bk = reactive({
  links: [] as BookingLink[],
  mailbox: true,
  usual: { workdays: [0, 1, 2, 3, 4], hours: Array.from({ length: 7 }, () => [540, 1020]) },
  edit: null as null | (Omit<BookingLink, 'id' | 'url'> & { id: number | null; busy: boolean; error: string }),
  show: null as null | BookingLink,
})

export const KINDS: { k: Kind; name: Key; icon: string }[] = [{ k: 'video', name: 'calendar.video', icon: 'video' }, { k: 'phone', name: 'calendar.phone', icon: 'call' }, { k: 'place', name: 'calendar.inPerson', icon: 'pin' }]
export const kindsText = (l: { kinds: Kind[] }) => l.kinds.map((k) => t(KINDS.find((x) => x.k === k)!.name)).join(', ')

export async function loadLinks() {
  const r = await api<{ links: BookingLink[]; mailbox: boolean }>('GET', '/api/booking-links')
  bk.links = keep('link', r.links); bk.mailbox = r.mailbox
}
export function removeLink(id: number) {
  remove({ url: '/api/booking-links/' + id, text: t('calendar.linkDeleted'), hides: { link: (l) => l.id === id }, reload: () => loadLinks().catch(() => {}) })
  bk.links = keep('link', bk.links)
}
async function open(l: Omit<BookingLink, 'id' | 'url'> & { id: number | null }) {
  try { bk.usual = await api('GET', '/api/settings/calendar') } catch { /* carry on with the usual hours */ }
  bk.edit = { ...l, kinds: [...l.kinds], weekdays: l.weekdays && [...l.weekdays], busy: false, error: '' }
}
export const newLink = () => open({ id: null, title: '', kinds: ['video'], videoUrl: '', address: '', duration: 30, blocker: 15, lead: 1, maxPerDay: 8, weekdays: null, from: null, to: null })
export const editLink = (l: BookingLink) => { bk.show = null; return open(l) }
