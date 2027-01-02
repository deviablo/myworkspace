import { reactive } from 'vue'
import { api, avStyle, state } from './api'

// People in the workspace by email address, so that mails and contacts of colleagues show their profile picture
export interface Person { id: number; name: string; color: string; avatar: string | null; addresses: string[] }
const byAddr = reactive(new Map<string, Person>())
export const team = reactive<Person[]>([])
let loading: Promise<void> | null = null
export function loadPeople(force = false) {
  if (loading && !force) return loading
  loading = api<Person[]>('GET', '/api/people').then((list) => {
    byAddr.clear(); team.splice(0, team.length, ...list)
    // May have been changed on another device
    state.me.avatar = list.find((p) => p.id === state.me.id)?.avatar ?? null
    list.forEach((p) => p.addresses.forEach((a) => byAddr.set(a.toLowerCase(), p)))
  }).catch(() => { loading = null })
  return loading
}
export const personByAddr = (addr?: string | null) => (addr ? byAddr.get(addr.toLowerCase()) ?? null : null)
export const faceFor = (addr: string | null | undefined, color: string) => { const p = personByAddr(addr); return p ? avStyle(p) : { background: color } }
