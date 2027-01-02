// Shared by sign-in, invitation and installation (pages without Vue)
import './styles/app.css'
import './styles/app-extra.css'
import './styles/setup.css'
import './styles/look-public.css'
import { placeTip } from './app/tip'
import { createPasskey, getPasskey } from './app/webauthn'

function setup(root: ParentNode) {
  const $ = <T extends HTMLElement>(q: string) => root.querySelector<T>(q)
  const form = $<HTMLFormElement>('.setbox form')
  root.querySelectorAll<HTMLElement>('[data-hint]').forEach((b) => {
    const tip = b.nextElementSibling as HTMLElement
    const show = (on: boolean) => { tip.hidden = !on; if (on) placeTip(tip, b.getBoundingClientRect(), true) }
    for (const e of ['click', 'focus']) b.addEventListener(e, () => show(true)); b.addEventListener('blur', () => show(false))
    b.addEventListener('mouseenter', () => show(true)); b.addEventListener('mouseleave', () => show(false))
    b.addEventListener('keydown', (e) => { if (e.key === 'Escape') show(false) })
  })
  root.querySelectorAll<HTMLElement>('[data-eye]').forEach((b) => b.addEventListener('click', () => { const i = b.previousElementSibling as HTMLInputElement; i.type = i.type === 'password' ? 'text' : 'password'; b.setAttribute('aria-pressed', String(i.type === 'text')); i.focus() }))
  root.querySelectorAll<HTMLInputElement>('[data-strength]').forEach((i) => i.addEventListener('input', () => {
    const bar = i.closest('.field')!.querySelector<HTMLElement>('.pwb i')!
    bar.style.width = `${Math.min(1, i.value.length / 16) * 100}%`; bar.classList.toggle('ok', i.value.length >= 12)
  }))
  const name = $<HTMLInputElement>('[data-name-for]'), login = $<HTMLInputElement>('input[name=login]')
  if (name && login) {
    let own = login.value !== ''
    login.addEventListener('input', () => { own = login.value !== '' })
    name.addEventListener('input', () => { if (!own) login.value = name.value.trim().split(/\s/)[0].toLowerCase().replace(/\u00e4/g, 'ae').replace(/\u00f6/g, 'oe').replace(/\u00fc/g, 'ue').replace(/\u00df/g, 'ss').normalize('NFD').replace(/[^a-z0-9._-]/g, '') })
  }
  // Show the colour at once, in all shades as the server calculates them. Also on load, because the browser keeps the choice after "Back"
  const paint = () => { const r = $<HTMLInputElement>('input[name=accent]:checked'), css = document.getElementById('ws-theme'); if (r?.dataset.css && css) { css.textContent = r.dataset.css; document.getElementById('ws-icon')?.setAttribute('href', r.dataset.icon!); $('.setic img')?.setAttribute('src', r.dataset.icon!) } }
  root.querySelectorAll('input[name=accent]').forEach((r) => r.addEventListener('change', paint))
  paint()
  // Six digits are enough: go on without a click. Pasted codes may contain a space
  $<HTMLInputElement>('[data-six]')?.addEventListener('input', (e) => { const i = e.target as HTMLInputElement; if (/^\s*\d{3}\s?\d{3}\s*$/.test(i.value) && !i.readOnly) { i.readOnly = true; i.form!.requestSubmit() } })
  root.querySelectorAll<HTMLElement>('[data-saved]').forEach((b) => b.addEventListener('click', () => { const n = $<HTMLButtonElement>('[data-after-saved]'); if (n) n.disabled = false; $('[data-save-note]')?.remove() }))
  // Check that program and data are really blocked from outside: request every address it could be
  if (form?.matches('[data-probe]')) {
    Promise.all([...form.querySelectorAll<HTMLInputElement>('[data-url]')].map(async (i) => {
      try { i.value = `${(await (await fetch(i.dataset.url!, { cache: 'no-store', credentials: 'omit' })).text()).slice(0, 200)} ` } catch { i.value = '-' }
    })).then(() => { $('[data-probe-row]')?.classList.replace('wait', 'ok'); const n = $<HTMLButtonElement>('[data-after-probe]'); if (n) n.disabled = false })
  }
  // Ask for notifications right away, so the card in the workspace is not needed
  root.querySelectorAll<HTMLButtonElement>('[data-notify]').forEach((b) => b.addEventListener('click', async (e) => {
    if (!('Notification' in window) || !('PushManager' in window) || Notification.permission !== 'default') return
    e.preventDefault()
    b.disabled = true
    const p = await Promise.race([Notification.requestPermission(), new Promise<string>((r) => { window.setTimeout(() => r('default'), 60000) })]).catch(() => 'default')
    try { localStorage.setItem('ws.push.start', p === 'granted' ? 'yes' : 'no') } catch { /* then the card asks */ }
    b.form!.submit()
  }))
  if (form?.matches('[data-restore]')) restore(form)
}

function restore(form: HTMLFormElement) {
  const file = form.querySelector<HTMLInputElement>('input[type=file]')!, drop = form.querySelector<HTMLElement>('[data-drop]')!, err = form.querySelector<HTMLElement>('[data-error]')!, bar = form.querySelector<HTMLElement>('[data-bar]')!
  const head = { 'X-Setup': form.querySelector<HTMLInputElement>('[name=_token]')!.value }
  const picked = () => { const f = file.files?.[0]; if (f) { form.querySelector('[data-pick]')!.textContent = f.name; drop.classList.add('on') } }
  file.addEventListener('change', picked)
  drop.addEventListener('dragover', (e) => e.preventDefault())
  drop.addEventListener('drop', (e) => { e.preventDefault(); if (e.dataTransfer?.files.length) { file.files = e.dataTransfer.files; picked() } })
  const show = (key: string, part: number) => { bar.hidden = false; bar.querySelector('span')!.textContent = `${bar.dataset[key]} … ${Math.round(part * 100)} %`; bar.querySelector<HTMLElement>('i')!.style.width = `${part * 100}%` }
  const ask = async (url: string, o: RequestInit, tries = 5): Promise<Record<string, unknown>> => {
    let r: Response | undefined
    try { r = await fetch(url, { credentials: 'same-origin', ...o, headers: { ...head, ...(o.headers ?? {}) } }) } catch { /* try again in a moment */ }
    if (r?.ok) return r.json()
    if (r?.status === 422) throw new Error((await r.json()).error)
    if (tries < 2) throw new Error('')
    await new Promise((x) => { window.setTimeout(x, 1500) })
    return ask(url, o, tries - 1)
  }
  let running = false
  form.addEventListener('submit', async (e) => {
    if ((e as SubmitEvent).submitter?.getAttribute('name') === 'back') return
    e.preventDefault()
    const f = file.files?.[0]
    if (!f || running) return
    running = true; err.hidden = true
    try {
      const id = [...crypto.getRandomValues(new Uint8Array(16))].map((x) => x.toString(16).padStart(2, '0')).join('')
      for (let at = 0; at < f.size;) { show('upload', at / f.size); at = (await ask(`/install/upload/${id}?at=${at}`, { method: 'PUT', body: f.slice(at, at + 1048576), headers: { 'Content-Type': 'application/octet-stream' } })).at as number }
      let r = await ask('/install/restore', { method: 'POST', body: JSON.stringify({ upload: id, password: form.querySelector<HTMLInputElement>('[data-password]')!.value }) })
      while (!r.done) { show(r.phase as string, r.part as number); r = await ask('/install/restore', { method: 'POST', body: '{}' }) }
      location.reload()
    } catch (x) { err.textContent = (x as Error).message || '–'; err.hidden = false; bar.hidden = true; running = false }
  })
}

/** Called again after the language changes */
function start(root: ParentNode) {
  root.querySelectorAll<HTMLButtonElement>('button.sw[data-field]').forEach((b) => {
    b.addEventListener('click', (e) => {
      e.preventDefault()
      b.classList.toggle('on')
      const f = document.getElementById(b.dataset.field!) as HTMLInputElement | null
      if (f) f.value = b.classList.contains('on') ? '1' : ''
    })
  })

  root.querySelectorAll<HTMLElement>('[data-copy]').forEach((b) => {
    b.addEventListener('click', async () => { try { await navigator.clipboard.writeText(b.dataset.copy!) } catch { (b.previousElementSibling as HTMLInputElement | null)?.select?.() } })
  })

  root.querySelectorAll<HTMLElement>('[data-poll]').forEach((el) => {
    const t = window.setInterval(async () => {
      try {
        const r = await fetch(el.dataset.poll!, { credentials: 'same-origin' })
        if ((await r.json()).ok) { window.clearInterval(t); location.reload() }
      } catch { /* try again */ }
    }, 3000)
  })

  root.querySelectorAll<HTMLElement>('[data-download]').forEach((b) => {
    b.addEventListener('click', () => {
      const a = document.createElement('a')
      a.href = URL.createObjectURL(b.dataset.name?.endsWith('.ics') ? new Blob([b.dataset.download!.trim().replace(/\r?\n/g, '\r\n') + '\r\n'], { type: 'text/calendar' }) : new Blob([b.dataset.download! + '\n'], { type: 'text/plain' }))
      a.download = b.dataset.name ?? 'codes.txt'
      a.click()
    })
  })
  root.querySelectorAll<HTMLElement>('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()))

  root.querySelectorAll<HTMLButtonElement>('[data-passkey-login]').forEach((b) => {
    const form = b.closest('form') as HTMLFormElement
    const run = async () => {
      const err = form.querySelector<HTMLElement>('[data-passkey-error]')
      try {
        b.disabled = true
        const o = await (await fetch(b.dataset.passkeyLogin!, { credentials: 'same-origin' })).json()
        form.querySelector<HTMLInputElement>('[data-passkey-code]')!.value = JSON.stringify(await getPasskey(o))
        form.submit()
      } catch { if (err) err.hidden = false; b.disabled = false }
    }
    b.addEventListener('click', run)
    if (!form.querySelector('.err:not([hidden])')) run()
  })

  root.querySelectorAll<HTMLButtonElement>('[data-passkey-create]').forEach((b) => {
    b.addEventListener('click', async () => {
      const form = b.closest('form') as HTMLFormElement
      const err = document.querySelector<HTMLElement>('[data-passkey-error]')
      try {
        b.disabled = true
        const o = await (await fetch(b.dataset.passkeyCreate!, { method: 'POST', credentials: 'same-origin' })).json()
        const f = document.createElement('input'); f.type = 'hidden'; f.name = 'passkey'; f.value = JSON.stringify(await createPasskey(o))
        form.querySelectorAll<HTMLInputElement>('[required]').forEach((i) => (i.required = false))
        form.appendChild(f); form.submit()
      } catch { if (err) err.hidden = false; b.disabled = false }
    })
  })

  setup(root)

  // Keep typed text: fetch the page in the other language and carry the fields over
  root.querySelectorAll<HTMLAnchorElement>('[data-lang]').forEach((a) => a.addEventListener('click', async (e) => {
    e.preventDefault()
    try {
      const doc = new DOMParser().parseFromString(await (await fetch(a.href, { credentials: 'same-origin' })).text(), 'text/html')
      const next = doc.querySelector('.auth')!, now = document.querySelector('.auth')!
      const fields = (el: Element) => [...el.querySelectorAll<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>('input:not([type=hidden]), textarea, select')]
      const old = fields(now)
      fields(next).forEach((f, i) => { const o = old[i]; if (o?.name !== f.name) return; if (f instanceof HTMLInputElement && /radio|checkbox/.test(f.type)) f.checked = (o as HTMLInputElement).checked; else f.value = o.value })
      const kept = now.querySelector<HTMLInputElement>('#remember'), sw = next.querySelector('.sw')
      if (kept?.value && sw) { sw.classList.add('on'); next.querySelector<HTMLInputElement>('#remember')!.value = '1' }
      now.replaceWith(next)
      document.title = doc.title; document.documentElement.lang = doc.documentElement.lang
      start(next)
    } catch { location.href = a.href }
  }))
}

// Booking: a day or a time changes only its part of the page. What was typed is kept when another time is chosen
const typed = new Map<string, string>()
const TYPED = '.bkpane input:not([type=hidden], [type=radio], .bkhp), .bkpane textarea'
async function swap(url: string, kind: string, push: boolean) {
  document.querySelectorAll<HTMLInputElement>(TYPED).forEach((f) => typed.set(f.name, f.value))
  const way = document.querySelector<HTMLInputElement>('.bkkinds input:checked')
  if (way) typed.set('kind', way.value)
  try {
    const r = await fetch(url, { credentials: 'same-origin' })
    const doc = new DOMParser().parseFromString(await r.text(), 'text/html'), next = doc.querySelector('.auth')
    if (!r.ok || !next) { location.href = url; return }
    next.querySelectorAll<HTMLInputElement>(TYPED).forEach((f) => { f.value ||= typed.get(f.name) ?? '' })
    next.querySelectorAll<HTMLInputElement>('.bkkinds input').forEach((f) => { f.checked ||= f.value === typed.get('kind') })
    next.classList.add('swapped', kind)
    document.querySelector('.auth')!.replaceWith(next)
    needPhone()
    if (push) history.pushState({ swap: true }, '', url)
    start(next)
    if (kind === 'step') window.scrollTo(0, 0)
    next.querySelector<HTMLElement>(kind === 'day' ? '.bkdays .on' : '.bkhead a, .bkdays .on')?.focus({ preventScroll: true })
  } catch { location.href = url }
}
document.addEventListener('click', (e) => {
  const a = (e.target as Element).closest<HTMLAnchorElement>('a[data-swap]')
  if (!a || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
  e.preventDefault()
  void swap(a.href, a.dataset.swap!, true)
})
window.addEventListener('popstate', () => { if (document.querySelector('.bkcard')) void swap(location.href, 'step', false) })
// A call back needs a number: say so right away, not after sending
const needPhone = () => { const way = document.querySelector<HTMLInputElement>('.bkkinds input:checked'), tel = document.querySelector<HTMLInputElement>('.bkphone input'); if (tel && document.querySelector('.bkkinds')) tel.required = way?.value === 'phone' }
document.addEventListener('change', (e) => { if ((e.target as Element).matches('.bkkinds input')) needPhone() })
needPhone()
// A second click must not book again
document.addEventListener('submit', (e) => { const f = e.target as HTMLFormElement; if (f.matches('[data-once]')) window.setTimeout(() => { f.querySelector<HTMLButtonElement>('[type=submit]')!.disabled = true }) })
window.addEventListener('pageshow', (e) => { if (e.persisted) document.querySelectorAll<HTMLButtonElement>('[data-once] [type=submit]').forEach((b) => { b.disabled = false }) })
start(document)

// Signed out: the number on the app icon belongs to nobody any more
;(navigator as { clearAppBadge?: () => Promise<void> }).clearAppBadge?.().catch(() => {})
