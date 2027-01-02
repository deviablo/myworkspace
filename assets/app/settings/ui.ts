import { onBeforeUnmount, reactive } from 'vue'
import { toast } from '../api'
import { t, type Key } from '../i18n'

export const ui = reactive({ panel: false })

export const leavePage = () => { ui.panel = false }

export async function attempt(run: () => Promise<unknown>, done?: Key, p: Record<string, string | number> = {}): Promise<boolean> {
  try { await run(); if (done) toast(t(done, p)); return true } catch (e) { toast((e as Error).message); return false }
}

/** One change after the other, so that the last one also arrives last */
export function queue() {
  let last: Promise<unknown> = Promise.resolve()
  return <T>(run: () => Promise<T>): Promise<T> => { const next = last.then(run, run); last = next.catch(() => {}); return next }
}

export function later(save: () => unknown, ms = 700) {
  let timer = 0
  const flush = () => { if (timer) { window.clearTimeout(timer); timer = 0; save() } }
  onBeforeUnmount(flush)
  return { soon: () => { window.clearTimeout(timer); timer = window.setTimeout(flush, ms) }, flush }
}

export const copy = async (text: string, done: Key) => { try { await navigator.clipboard.writeText(text); toast(t(done)) } catch { toast(t('general.failed')) } }
