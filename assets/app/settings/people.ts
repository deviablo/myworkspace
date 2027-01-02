import type { Lang } from '../i18n'
import type { Server } from '../mail/server'

export interface Shrink { notes: number; contacts: number }
export interface Person { id: number; name: string; first: string; login: string; color: string; role: 'admin' | 'user'; signature: string; avatar?: string | null; lastActive?: string | null; expiresAt?: string; expired?: boolean }
export interface Workspace {
  single: boolean; lastOther: boolean; shrinkInvitation: Shrink | null; shrinkMembers: Record<string, Shrink>
  accent: string; accents: string[]; themeCss: string; icons: Record<string, string>; favicon: string; holidayState: string; holidays: { day: string; key: string }[]; language: Lang; states: string[]
  colors: string[]; maxPeople: number; members: Person[]; invitations: Person[]
}
export interface Box { id: number; name: string; address: string; displayName: string; error: string | null; server: Server }
/** main: invitations are sent from here, its signature also applies in shared mailboxes */
export interface OwnBox extends Box { main: boolean; signature: string; owner: number | null; invitation: number | null }
export interface SharedBox extends Box { avatar: string | null; members: number[]; invited: number[] }
/** m3 = person 3, i5 = invited person 5 */
export const everyone = (w: Workspace) => [...w.members.map((p) => ({ ...p, key: 'm' + p.id })), ...w.invitations.map((p) => ({ ...p, key: 'i' + p.id }))]
export const adminUrl = (key: string) => `/api/admin/${key[0] === 'm' ? 'members' : 'invitations'}/${key.slice(1)}`
