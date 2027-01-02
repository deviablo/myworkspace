import { api } from '../api'
import { onChange } from '../changes'

export interface Suggestion { name: string; addr: string }
const cache = new Map<string, Suggestion[]>()
onChange('contacts', () => { cache.clear() })
export async function suggest(q: string, account: number): Promise<Suggestion[]> {
  const k = account + ':' + q.toLowerCase()
  if (cache.has(k)) return cache.get(k)!
  try {
    const r = await api<Suggestion[]>('GET', `/api/contacts/suggest?q=${encodeURIComponent(q)}&account=${account}`)
    cache.set(k, r)
    return r
  } catch { return [] }
}
