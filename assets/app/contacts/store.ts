import { reactive } from 'vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { dayDot, month } from '../i18n/format'

/** box: the shared mailbox it belongs to; null = own address book */
export interface Contact { id: number; box: number | null; address: string; name: string; position: string; company: string; phone: string; birthday: string; street: string; zip: string; city: string; note: string }
export type Draft = Omit<Contact, 'id' | 'box'> & { id: number | null }
export const book = reactive({
  /** account: the mailbox whose address book it is saved in */
  form: null as null | { c: Draft; account: number },
  n: 0,
})
export const blank = (address = '', name = ''): Draft => ({ id: null, address, name, position: '', company: '', phone: '', birthday: '', street: '', zip: '', city: '', note: '' })
export const roleOf = (c: { position: string; company: string }) => [c.position, c.company].filter(Boolean).join(' · ')
/** Without the year if none is given: "14 March", "14 March 1990" */
export const birthdayText = (b: string) => { const d = b.length > 5 ? b : '2000-' + b; return `${dayDot(d)} ${month(d)}${b.length > 5 ? ' ' + b.slice(0, 4) : ''}` }
export async function removeContact(c: { id: number }) {
  await api('DELETE', `/api/contacts/${c.id}`)
  book.n++
  toast(t('contacts.deleted'), async () => { await api('POST', `/api/contacts/${c.id}/restore`); book.n++ })
}
