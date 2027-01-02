// Update and backup: large files are sent in small pieces, each call works for a few seconds only.
import { api, state } from '../api'
import { t, type Key } from '../i18n'

export interface BackupRow { id: string; kind: 'night' | 'update' | 'safety'; at: string; size: number }
export interface SystemInfo {
  version: string; dot: boolean; days: number; downloaded: string | null; backups: BackupRow[]
  update: { possible: boolean; project: string; hintOn: boolean; hint: { version: string } | null; previous: { version: string; at: number; until: number } | null }
  result: { ok: boolean; kind: string; version: string; at: number; error: string | null } | null
}
export interface Status { cron: string | null; backup: string | null; backupFailed: string | null; https: boolean; diskFree: number | null; diskTotal: number | null; cronUrl: string; version: string; open: boolean; probes: string[]; mark: string; level: '' | 'high' | 'normal'; folder: string }
type Part = (part: number) => void
interface Step { done: boolean; part: number }

export async function loadSystem(): Promise<SystemInfo> { const x = await api<SystemInfo>('GET', '/api/admin/system'); state.dot = x.dot; return x }

const age = (iso: string | null) => (iso ? (Date.now() - new Date(iso).getTime()) / 3600000 : Infinity)
/** What runs and what does not. issue: the most urgent problem with its explanation */
export function checks(s: Status, exposed: boolean) {
  const cronOk = age(s.cron) < 1 / 6, backupOk = !s.backupFailed && age(s.backup) < 36
  // On your own computer http is secure too
  const safe = s.https || window.isSecureContext, roomOk = s.diskFree === null || s.diskFree > 500e6
  const issue = ((): null | [Key, Key | null] => {
    if (exposed) return ['settings.exposed', 'settings.exposedText']
    if (!cronOk) return s.cron ? ['settings.cronStopped', 'settings.cronStoppedText'] : ['settings.cronMissing', 'settings.cronMissingText']
    if (!safe) return ['settings.noHttps', 'settings.noHttpsText']
    if (!roomOk) return ['settings.noRoom', 'settings.noRoomText']
    if (s.backupFailed) return ['settings.noBackupNow', null]
    if (s.backup && !backupOk) return ['settings.noBackup', 'settings.noBackupText']
    return null
  })()
  return { cronOk, backupOk, safe, roomOk, issue }
}

const PIECE = 1_048_576
const newId = () => [...crypto.getRandomValues(new Uint8Array(16))].map((x) => x.toString(16).padStart(2, '0')).join('')

export async function upload(file: File, part: Part): Promise<string> {
  const id = newId()
  if (!file.size) throw new Error(t('settings.notReadable'))
  for (let at = 0; at < file.size;) {
    part(at / file.size)
    // Read first, then send: some browsers do not release a dropped file, which would otherwise look like a lost connection.
    let piece: Blob
    try { piece = new Blob([await file.slice(at, at + PIECE).arrayBuffer()]) } catch { throw new Error(t('settings.notReadable')) }
    at = (await api<{ at: number }>('PUT', `/api/admin/system/upload/${id}?at=${at}`, piece, 5)).at
  }
  part(1)
  return id
}

export async function untilDone<T extends Step>(first: T, url: string, part: Part, body: unknown = {}): Promise<T> {
  let r = first
  while (!r.done) { part(r.part); r = await api<T>('POST', url, body, 5) }
  return r
}

export async function fetchUpdate(part: Part): Promise<string> {
  const id = newId(), url = '/api/admin/system/update/fetch'
  await untilDone(await api<Step>('POST', url, { upload: id }), url, part, { upload: id })
  return id
}
