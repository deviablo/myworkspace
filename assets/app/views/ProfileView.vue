<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, avStyle, squareJpeg, state, toast, when } from '../api'
import { loadPeople } from '../people'
import { setLang, t, type Key, type Lang } from '../i18n'
import { longDate } from '../i18n/format'
import { freshOffline } from '../pwa'
import SecretInput from '../settings/SecretInput.vue'
import LangPick from '../settings/LangPick.vue'
import { attempt } from '../settings/ui'
import { createPasskey, passkeysSupported } from '../webauthn'

interface Sess { id: string; device: string; mobile: boolean; current: boolean; lastSeen: string; push?: boolean }
interface PassKey { id: number; name: string; created: string; used: string | null }
const data = ref<null | { login: string; passwordAt: string | null; totp: boolean; backupCodes: number; sessions: Sess[]; maxDevices: number }>(null)
const keys = ref<PassKey[]>([])
const load = async () => { [data.value, keys.value] = await Promise.all([api('GET', '/api/account'), api('GET', '/api/account/passkeys')]) }
onMounted(load)

async function chooseLang(l: Lang) {
  const old = state.me.language
  if (l === old) return
  state.me.language = l; setLang(l)
  if (await attempt(() => api('PUT', '/api/account/language', { language: l }))) { load(); freshOffline() } else { state.me.language = old; setLang(old) }
}
// Each card in its own language, so that it can always be recognised

const picker = ref<HTMLInputElement>(), picBusy = ref(false)
async function pickImage(ev: Event) {
  const el = ev.target as HTMLInputElement, file = el.files?.[0]
  el.value = ''
  if (!file) return
  picBusy.value = true
  await attempt(async () => {
    const image = await squareJpeg(file).catch(() => { throw new Error(t('settings.badImage')) })
    state.me.avatar = (await api<{ avatar: string }>('POST', '/api/account/avatar', { image })).avatar
    loadPeople(true)
  }, 'settings.imageSaved')
  picBusy.value = false
}
const removeImage = () => attempt(async () => { await api('DELETE', '/api/account/avatar'); state.me.avatar = null; loadPeople(true) }, 'settings.imageRemoved')

const pw = ref<null | { current: string; next: string; again: string; error: string; busy: boolean }>(null)
async function savePw() {
  const p = pw.value!
  if (p.next.length < 12) { p.error = t('settings.passwordShort'); return }
  if (p.next !== p.again) { p.error = t('settings.passwordsDiffer'); return }
  p.busy = true
  try { await api('POST', '/api/account/password', { current: p.current, new: p.next }); pw.value = null; toast(t('settings.passwordChanged')); load() }
  catch (e) { p.error = (e as Error).message; p.busy = false }
}

// Authenticator app: first the password, then the new code. Until then the old one stays valid.
const app = ref<null | { password: string; qr: string; secret: string; code: string; error: string; busy: boolean }>(null)
async function nextApp() {
  const a = app.value!
  a.busy = true; a.error = ''
  try {
    if (!a.qr) {
      Object.assign(a, await api<{ qr: string; secret: string }>('POST', '/api/account/totp', { password: a.password }))
      await nextTick()
      document.getElementById('s-code')?.focus()
    } else { await api('PUT', '/api/account/totp', { code: a.code }); app.value = null; toast(t('settings.appSet')); load() }
  } catch (e) { a.error = (e as Error).message } finally { if (app.value) app.value.busy = false }
}

const supported = passkeysSupported()
const list = ref(false), pk = ref<null | { name: string; busy: boolean; error: string }>(null), pkDel = ref<PassKey | null>(null)
function guessName() { const u = navigator.userAgent; return ['iPhone', 'iPad', 'Android', 'Mac', 'Windows', 'Linux'].find((x) => u.includes(x)) ?? 'Passkey' }
async function addKey() {
  const p = pk.value!
  p.busy = true; p.error = ''
  try {
    const response = await createPasskey(await api('POST', '/api/account/passkeys/options'))
    await api('POST', '/api/account/passkeys', { name: p.name, response })
    pk.value = null; toast(t('settings.passkeyAdded')); load()
  } catch (e) {
    const x = e as Error
    p.error = x.name === 'NotAllowedError' ? t('settings.passkeyStopped') : x.name === 'InvalidStateError' ? t('settings.passkeyExists') : x.message || t('general.failed'); p.busy = false
  }
}
async function removeKey() { await attempt(() => api('DELETE', `/api/account/passkeys/${pkDel.value!.id}`), 'settings.passkeyRemoved'); pkDel.value = null; load() }
const keyText = computed(() => keys.value.map((k) => k.name).join(', ') || t('settings.noPasskey'))

const codes = ref<null | { list: string[] | null; saved: boolean; busy: boolean }>(null)
async function newCodes() {
  codes.value!.busy = true
  if (!await attempt(async () => { codes.value = { list: (await api<{ codes: string[] }>('POST', '/api/account/backup-codes')).codes, saved: false, busy: false } })) codes.value = null
  load()
}
function download(l: string[]) {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([l.join('\n') + '\n'], { type: 'text/plain' }))
  a.download = t('settings.codesFile'); a.click()
}
const printPage = () => window.print()

async function logoutOne(s: Sess) { await attempt(() => api('DELETE', '/api/account/sessions/' + s.id), 'settings.loggedOut', { name: s.device }); load() }
async function logoutAll() { await attempt(() => api('DELETE', '/api/account/sessions'), 'settings.othersOut'); load() }
/** The ways to sign in, each opens its dialog */
const ways = computed<{ icon: string; name: Key; text: string; act: Key; off?: boolean; run: () => void }[]>(() => {
  const d = data.value
  if (!d) return []
  return [
    { icon: 'lock', name: 'settings.password', text: d.passwordAt ? t('settings.changedAt', { day: longDate(d.passwordAt) }) : t('settings.isSet'), act: 'settings.change', run: () => { pw.value = { current: '', next: '', again: '', error: '', busy: false } } },
    { icon: 'shield', name: 'settings.authApp', text: t(d.totp ? 'settings.isSet' : 'settings.notSet'), act: d.totp ? 'settings.setAgain' : 'settings.setUp', run: () => { app.value = { password: '', qr: '', secret: '', code: '', error: '', busy: false } } },
    { icon: 'key', name: 'settings.passkeys', text: keyText.value, act: 'settings.manage', off: !supported && !keys.value.length, run: () => { list.value = true } },
    { icon: 'ring', name: 'settings.codes', text: t('settings.codesLeft', { n: d.backupCodes }), act: 'settings.newCodes', run: () => { codes.value = { list: null, saved: false, busy: false } } },
  ]
})
</script>

<template>
  <div class="page s-page">
    <section class="s-hero">
      <span class="s-cam">
        <button type="button" :title="t('settings.changeImage')" :aria-label="t('settings.changeImage')" :disabled="picBusy" @click="picker?.click()"><span class="avatar" :style="avStyle(state.me)">{{ state.me.name[0] }}</span><i><Icon name="image" /></i></button>
        <input ref="picker" type="file" accept="image/*" hidden @change="pickImage">
      </span>
      <div class="w"><h2>{{ state.me.name }}</h2><p>{{ state.me.login }}<template v-if="!state.single"> · {{ t(state.me.role === 'admin' ? 'general.admin' : 'general.member') }}</template></p></div>
      <IconButton v-if="state.me.avatar" icon="trash" :title="t('settings.removeImage')" @click="removeImage" />
    </section>

    <template v-if="data">
      <div class="s-duo">
        <section class="card">
          <h3>{{ t('settings.signIn') }}</h3>
          <button v-for="x in ways" :key="x.icon" type="button" class="s-line" :disabled="x.off" :title="x.off ? t('settings.noPasskeys') : undefined" @click="x.run()"><span class="s-ico"><Icon :name="x.icon" /></span><span class="w"><b>{{ t(x.name) }}</b><small>{{ x.text }}</small></span><em>{{ t(x.act) }}</em><Icon name="next" /></button>
        </section>
        <section class="card s-devs">
          <h3>{{ t('settings.devices') }}<HintDot :text="t('settings.devicesHint', { n: data.maxDevices })" /><button v-if="data.sessions.length > 1" type="button" class="s-link" @click="logoutAll">{{ t('settings.logoutOthers') }}</button></h3>
          <div v-for="s in data.sessions" :key="s.id">
            <svg v-if="s.mobile" viewBox="0 0 96 60" aria-hidden="true"><rect x="32" y="2" width="32" height="56" rx="6" /><path d="M43 52h10M39 14h14M39 21h18" class="l" /></svg>
            <svg v-else viewBox="0 0 96 60" aria-hidden="true"><rect x="16" y="4" width="64" height="42" rx="5" /><path d="M6 52h84l-5 5H11z" /><path d="M26 16h22M26 24h34" class="l" /></svg>
            <span class="w"><b>{{ s.device }}</b><small :class="{ now: s.current }">{{ s.current ? t('settings.thisDevice') : s.push ? t('settings.pushOnly') : when(s.lastSeen) }}</small></span>
            <button v-if="!s.current" type="button" class="btn" @click="logoutOne(s)">{{ t('general.logout') }}</button>
          </div>
        </section>
      </div>

      <section class="card s-gap">
        <h3>{{ t('general.language') }}</h3>
        <LangPick :model-value="state.me.language" :label="t('general.language')" @update:model-value="chooseLang" />
      </section>
    </template>

    <AppDialog v-if="pw" :title="t('settings.changePassword')" :action="t('general.save')" :busy="pw.busy" @close="pw = null" @act="savePw">
      <form @submit.prevent="savePw">
        <div v-if="pw.error" class="err" role="alert">{{ pw.error }}</div>
        <input type="text" autocomplete="username" :value="state.me.login" hidden>
        <SecretInput v-model="pw.current" :label="t('settings.oldPassword')" auto="current-password" />
        <SecretInput v-model="pw.next" :label="t('settings.newPassword')" fresh><small class="help">{{ t('settings.passwordHelp') }}</small></SecretInput>
        <SecretInput v-model="pw.again" :label="t('settings.repeatPassword')" auto="new-password" style="margin-bottom:0" />
        <button hidden></button>
      </form>
    </AppDialog>

    <AppDialog v-if="app" :title="t('settings.authApp')" :action="t(app.qr ? 'settings.finish' : 'settings.next')" :busy="app.busy" :disabled="app.qr ? app.code.replace(/\D/g, '').length < 6 : !app.password" @close="app = null" @act="nextApp">
      <form @submit.prevent="nextApp">
        <div v-if="app.error" class="err" role="alert">{{ app.error }}</div>
        <SecretInput v-if="!app.qr" v-model="app.password" :label="t('settings.yourPassword')" auto="current-password" style="margin-bottom:0" />
        <template v-else>
          <div class="s-qr" v-html="app.qr"></div>
          <p class="s-secret">{{ t('settings.orType') }} <code>{{ app.secret }}</code></p>
          <label class="field" style="margin-bottom:0"><span>{{ t('settings.codeFromApp') }}</span><input id="s-code" v-model="app.code" class="inp" inputmode="numeric" autocomplete="one-time-code" maxlength="7"></label>
        </template>
        <button hidden></button>
      </form>
    </AppDialog>

    <AppDialog v-if="list && !pk && !pkDel" :title="t('settings.passkeys')" :hint="t('settings.passkeysHint')" :action="supported ? t('settings.add') : undefined" @close="list = false" @act="pk = { name: guessName(), busy: false, error: '' }">
      <div class="s-rows">
        <div v-for="k in keys" :key="k.id"><Icon name="key" /><span class="w">{{ k.name }}<small>{{ k.used ? t('settings.usedAt', { day: when(k.used) }) : t('settings.addedAt', { day: when(k.created) }) }}</small></span><button type="button" class="btn" @click="pkDel = k">{{ t('settings.remove') }}</button></div>
        <div v-if="!keys.length"><span class="w muted">{{ t('settings.noPasskey') }}</span></div>
      </div>
    </AppDialog>
    <AppDialog v-if="pk" :title="t('settings.addPasskey')" :action="t('settings.next')" :busy="pk.busy" :disabled="!pk.name.trim()" @close="pk = null" @act="addKey">
      <div v-if="pk.error" class="err" role="alert">{{ pk.error }}</div>
      <label class="field" style="margin-bottom:0"><span>{{ t('settings.name') }}</span><input v-model="pk.name" class="inp" maxlength="60" @keydown.enter.prevent="addKey"></label>
    </AppDialog>
    <AppDialog v-if="pkDel" :title="t('settings.removeAsk', { name: pkDel.name })" confirm danger :action="t('settings.remove')" @close="pkDel = null" @act="removeKey"><p style="margin:0">{{ t('settings.passkeyGone') }}</p></AppDialog>

    <AppDialog v-if="codes && !codes.list" :title="t('settings.newCodesAsk')" confirm :action="t('settings.newCodes')" :busy="codes.busy" @close="codes = null" @act="newCodes"><p style="margin:0">{{ t('settings.oldCodesGone') }}</p></AppDialog>
    <AppDialog v-if="codes?.list" :title="t('settings.codes')" :action="t('settings.finish')" :disabled="!codes.saved" :must="!codes.saved" @close="codes = null" @act="codes = null">
      <p class="alead" style="margin-top:0">{{ t('settings.codeOnce') }}</p>
      <div class="codes"><span v-for="c in codes.list" :key="c">{{ c }}</span></div>
      <div class="row2" style="margin-bottom:14px"><button class="btn" type="button" @click="download(codes.list); codes.saved = true">{{ t('settings.download') }}</button><button class="btn" type="button" @click="printPage(); codes.saved = true">{{ t('settings.print') }}</button></div>
      <p v-if="!codes.saved" class="muted small" style="margin:0;text-align:center">{{ t('settings.saveFirst') }}</p>
    </AppDialog>
  </div>
</template>
