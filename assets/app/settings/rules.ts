import { reactive } from 'vue'
import { api } from '../api'
import { t, type Key } from '../i18n'
import { SPECIAL, type Folder } from '../mail/store'

export type Cond = { f: 'from' | 'to' | 'subject'; op: 'contains' | 'is' | 'ends'; v: string }
export interface Rule { id: number; conditions: Cond[]; target: string; markRead: boolean; enabled: boolean; hits?: number }
export interface RuleBox { id: number; name: string; address: string; rules: Rule[] }

export const FIELDS: Record<Cond['f'], Key> = { from: 'settings.from', to: 'settings.to', subject: 'settings.subject' }
export const OPS: Record<Cond['op'], Key> = { contains: 'settings.contains', is: 'settings.is', ends: 'settings.ends' }

type Target = Pick<Folder, 'path' | 'name' | 'parent' | 'special'>
export const folders = reactive<Record<number, Target[]>>({})
export async function loadFolders(id: number) { if (!folders[id]?.length) try { folders[id] = await api('GET', `/api/mail/${id}/rules/folders`) } catch { folders[id] = [] } }
export const targets = (id: number) => {
  const all = folders[id] ?? []
  return [...['ar', 'sp', 'tr'].map((r) => all.find((f) => f.special === r)).filter((f): f is Target => !!f), ...all.filter((f) => !f.special)]
}
export const targetName = (id: number, path: string) => { const f = folders[id]?.find((x) => x.path === path); return f ? (f.special ? t(SPECIAL[f.special][0]) : f.name) : path.split(/[/.]/).pop() ?? path }
export const condHead = (c: Cond) => `${t(FIELDS[c.f])} · ${t(OPS[c.op])}`
