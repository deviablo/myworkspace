// Makes the site installable and shows its own page when offline.
// Content is deliberately not cached: mails, events and notes stay on the server only.
const CACHE = 'ws-offline'
self.addEventListener('install', (e) => { self.skipWaiting(); e.waitUntil(keep()) })
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()))
self.addEventListener('message', (e) => { if (e.data === 'offline-page') e.waitUntil(keep()) })

async function keep() {
  try {
    const r = await fetch('/offline', { cache: 'no-store' })
    if (r.ok && !r.redirected) await (await caches.open(CACHE)).put('/offline', r)
  } catch { /* next time */ }
}

self.addEventListener('fetch', (e) => {
  if (e.request.mode !== 'navigate') return
  e.respondWith(fetch(e.request).catch(async () => (await (await caches.open(CACHE)).match('/offline')) ?? Response.error()))
})

// Notifications
// Safari and everything on the iPhone revoke the permission if a push message shows no notification. Others may skip it while a window
// is open. The app on the home screen does not identify as "Safari", so only WebKit counts.
const WEBKIT = /AppleWebKit/.test(navigator.userAgent) && !/Chrome|Chromium|Edg|Android/.test(navigator.userAgent)
const windows = async () => (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).filter((c) => !/^\/(login|logout|invite|install|book|reply|offline)/.test(new URL(c.url).pathname))
/** A window that does not answer promptly, e.g. because it is still loading, gets a notification instead */
const taken = (c, push) => new Promise((done) => {
  const { port1, port2 } = new MessageChannel()
  port1.onmessage = () => done(true)
  setTimeout(() => done(false), 1000)
  c.postMessage({ push }, [port2])
})

self.addEventListener('push', (e) => {
  let d = {}
  try { d = e.data.json() } catch { /* show something anyway, otherwise the browser revokes the permission */ }
  e.waitUntil((async () => {
    const open = (await windows()).find((c) => c.visibilityState === 'visible')
    if (open && !WEBKIT && !d.test && await taken(open, d)) return
    // The same tag replaces the previous notification instead of alerting again
    await self.registration.showNotification(d.title || 'My Workspace', { body: d.body || '', tag: d.tag, lang: d.lang, icon: '/app-symbol/any-192.png', badge: '/app-symbol/badge-96.png', data: { url: d.url || '/' } })
  })())
})

self.addEventListener('notificationclick', (e) => {
  e.notification.close()
  const url = new URL(e.notification.data?.url || '/', self.location.origin)
  if (url.origin !== self.location.origin) return
  e.waitUntil((async () => {
    const all = await windows()
    const c = all.find((x) => x.visibilityState === 'visible') ?? all[0]
    if (!c) { await self.clients.openWindow(url.href); return }
    c.postMessage({ open: url.pathname + url.search })
    await c.focus()
  })())
})

// The browser renewed the subscription: pass it on right away, otherwise nothing would arrive until the next visit
self.addEventListener('pushsubscriptionchange', (e) => {
  e.waitUntil((async () => {
    let sub = e.newSubscription
    if (!sub) {
      const { key } = await (await fetch('/api/push', { credentials: 'same-origin', headers: { 'X-Workspace': '1' } })).json()
      sub = await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
    }
    await fetch('/api/push/device', { method: 'POST', credentials: 'same-origin', headers: { 'X-Workspace': '1', 'Content-Type': 'application/json' }, body: JSON.stringify(sub.toJSON()) })
  })().catch(() => {}))
})
