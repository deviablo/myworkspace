import { reactive } from 'vue'
import type { Sub } from './store'

export const subs = reactive({ open: null as null | { id: number | null; url: string; name: string; blocking: boolean; error: string; busy: boolean } })
export const newSub = () => { subs.open = { id: null, url: '', name: '', blocking: false, error: '', busy: false } }
export const editSub = (s: Sub) => { subs.open = { id: s.id, url: s.url, name: s.name, blocking: s.blocking, error: s.error ?? '', busy: false } }
