import { reactive } from 'vue'

interface InstallPrompt extends Event { prompt(): Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> }

const standalone = () => window.matchMedia('(display-mode: window-controls-overlay)').matches || window.matchMedia('(display-mode: standalone)').matches || window.matchMedia('(display-mode: minimal-ui)').matches || (navigator as any).standalone === true

export const pwa = reactive({
  prompt: null as InstallPrompt | null,
  app: standalone(),
  // Remembered so that the browser tab can show "Installed" afterwards
  installed: localStorage.getItem('ws.app') === '1',
  /** Chrome and Edge show their own bar in the app at first. Only the person can hide it. */
  bar: false,
})
interface Overlay extends EventTarget { visible: boolean }
function watchBar() {
  const o = (navigator as unknown as { windowControlsOverlay?: Overlay }).windowControlsOverlay
  if (!o || platform() !== 'desktop') return
  const look = () => { pwa.bar = pwa.app && !o.visible }
  o.addEventListener('geometrychange', look)
  look()
}

export type Platform = 'ios' | 'android' | 'mac-safari' | 'firefox' | 'desktop'
export function platform(): Platform {
  const ua = navigator.userAgent
  const ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  if (ios) return 'ios'
  if (/Android/.test(ua)) return 'android'
  if (/Firefox\//.test(ua)) return 'firefox'
  if (/Macintosh/.test(ua) && /Safari\//.test(ua) && !/Chrome|Chromium|Edg\//.test(ua)) return 'mac-safari'
  return 'desktop'
}

export type System = 'ios' | 'android' | 'mac' | 'windows' | 'linux'
export function system(): System {
  const p = platform(), ua = navigator.userAgent
  return p === 'ios' || p === 'android' ? p : /Mac/.test(ua) ? 'mac' : /Windows/.test(ua) ? 'windows' : 'linux'
}

export const freshOffline = () => { if ('serviceWorker' in navigator) navigator.serviceWorker.ready.then((r) => r.active?.postMessage('offline-page')).catch(() => {}) }

/** Height of the on-screen keyboard as --kb (iOS only shifts the visible viewport). Less than 100 px is no keyboard. */
function watchKeyboard() {
  const vv = window.visualViewport
  if (!vv) return
  const look = () => { const h = Math.round(window.innerHeight - vv.height - vv.offsetTop); document.documentElement.style.setProperty('--kb', (h > 100 && vv.scale === 1 ? h : 0) + 'px') }
  vv.addEventListener('resize', look); vv.addEventListener('scroll', look)
}

/** After turning the iPhone, iOS can keep the page shifted, so taps miss. Laying it out afresh puts it back. */
function watchTurning() {
  const root = document.documentElement
  const settle = () => {
    root.classList.remove('is-ios-app'); window.scrollTo(0, 0)
    requestAnimationFrame(() => { root.classList.add('is-ios-app'); window.scrollTo(0, 0) })
  }
  window.matchMedia('(orientation: portrait)').addEventListener('change', () => { for (const ms of [100, 600]) window.setTimeout(settle, ms) })
}

export function setupPwa() {
  watchKeyboard()
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').then(freshOffline).catch(() => {})
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); pwa.prompt = e as InstallPrompt; pwa.installed = false; localStorage.removeItem('ws.app') })
  window.addEventListener('appinstalled', () => { pwa.prompt = null; pwa.installed = true; localStorage.setItem('ws.app', '1') })
  window.matchMedia('(display-mode: standalone)').addEventListener('change', () => { pwa.app = standalone() })
  watchBar()
  if (pwa.app) {
    pwa.installed = true; localStorage.setItem('ws.app', '1')
    document.documentElement.classList.add('is-app')
    if (platform() === 'ios') { document.documentElement.classList.add('is-ios-app'); watchTurning() }
  }
}

export async function install(): Promise<boolean> {
  const p = pwa.prompt
  if (!p) return false
  await p.prompt()
  const { outcome } = await p.userChoice
  pwa.prompt = null
  return outcome === 'accepted'
}

export function badge(n: number) {
  const nav = navigator as any
  if (!nav.setAppBadge) return
  ;(n > 0 ? nav.setAppBadge(n) : nav.clearAppBadge()).catch(() => {})
}
