import { createApp, nextTick } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'
import '../styles/app.css'
import '../styles/app-extra.css'
import '../styles/calendar.css'
import '../styles/settings.css'
import '../styles/look.css'
import App from './App.vue'
import { watch } from 'vue'
import { state } from './api'
import { i18n, t, type Key } from './i18n'
import { setupPwa } from './pwa'

declare const __COMPONENTS__: boolean
const admin = () => state.me.role === 'admin'
const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/calendar' },
    { path: '/tasks', component: () => import('./tasks/TasksPage.vue'), meta: { key: 'general.tasks' } },
    { path: '/mail/contacts', component: () => import('./contacts/ContactsPage.vue'), meta: { key: 'general.contacts' } },
    { path: '/mail', component: () => import('./mail/MailPage.vue'), meta: { key: 'general.mail' } },
    { path: '/calendar', component: () => import('./cal/CalendarPage.vue'), meta: { key: 'general.calendar' } },
    { path: '/notes/:id(\\d+)?', component: () => import('./notes/NotesPage.vue'), meta: { key: 'general.notes' } },
    {
      path: '/settings',
      component: () => import('./views/SettingsLayout.vue'),
      children: [
        { path: '', component: () => import('./views/SettingsHome.vue') },
        { path: 'profile', component: () => import('./views/ProfileView.vue'), meta: { key: 'settings.profile' } },
        { path: 'app', component: () => import('./views/AppView.vue'), meta: { key: 'settings.app' } },
        { path: 'calendar', component: () => import('./views/CalendarSettingsView.vue'), meta: { key: 'general.calendar' } },
        { path: 'mail', component: () => import('./views/MailSettingsView.vue'), meta: { key: 'general.mail' } },
        { path: 'team', component: () => import('./views/TeamView.vue'), meta: { key: 'settings.team', admin: true } },
        { path: 'mailboxes', component: () => import('./views/MailboxesView.vue'), meta: { key: 'settings.mailboxes', admin: true } },
        { path: 'system', component: () => import('./views/SystemView.vue'), meta: { key: 'settings.system', admin: true } },
        { path: ':rest(.*)', redirect: '/settings' },
      ],
    },
    // Component overview, not in the package (vite.config.ts)
    ...(__COMPONENTS__ ? [{ path: '/components', component: () => import('./views/ComponentsView.vue'), meta: { title: 'Components' } }] : []),
    { path: '/:rest(.*)*', redirect: '/calendar' },
  ],
})
router.beforeEach((to) => (to.meta.admin && !admin() ? '/settings/profile' : true))
// After an update, reload everything on the next navigation, unless someone is writing a mail
router.beforeEach((to, from) => { if (!state.stale || to.path === from.path || document.querySelector('.cw, .compose')) return true; state.leaving = true; location.href = to.fullPath; return false })
function pageTitle() {
  const to = router.currentRoute.value
  if (to.path === '/mail') return
  const name = to.meta.key ? t(to.meta.key as Key) : (to.meta.title as string | undefined)
  document.title = [name, to.path.startsWith('/settings') ? t('general.settings') : undefined].filter(Boolean).join(' · ') || 'My Workspace'
}
// A soft change between areas; within an area everything stays where it is
router.beforeResolve((to, from) => {
  const area = (p: string) => p.split('/')[1]
  if (!from.matched.length || area(to.path) === area(from.path) || !document.startViewTransition || matchMedia('(prefers-reduced-motion: reduce)').matches) return
  return new Promise<void>((go) => {
    document.startViewTransition(() => new Promise<void>((shown) => {
      const off = router.afterEach(() => { off(); nextTick(() => window.setTimeout(shown)) })
      go()
    }))
  })
})
router.afterEach(pageTitle)
watch(() => i18n.lang, pageTitle)
// After an update the old chunks are gone: reload the target page once instead of silently doing nothing
router.onError((err, to) => {
  const msg = String((err as Error)?.message ?? err)
  if (/dynamically imported module|Importing a module script failed|Failed to fetch|error loading dynamically/i.test(msg)) {
    if (sessionStorage.getItem('ws.reload') !== to.fullPath) { sessionStorage.setItem('ws.reload', to.fullPath); window.location.assign(to.fullPath) }
  }
})
router.afterEach(() => sessionStorage.removeItem('ws.reload'))

// Scrollbars take no space on some systems and 10 to 15 pixels on others, see --edge in look.css
const probe = document.createElement('div')
probe.style.cssText = 'position:fixed;top:0;left:-100px;visibility:hidden;pointer-events:none;width:60px;height:60px;overflow:scroll;scrollbar-width:thin'
document.body.append(probe)
// Zooming and plugging in a mouse change the width
new ResizeObserver(() => document.documentElement.style.setProperty('--sbw', probe.offsetWidth - probe.clientWidth + 'px')).observe(probe)

setupPwa()
createApp(App).use(router).mount('#app')
