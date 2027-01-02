<script setup lang="ts">
import { computed, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import MiniUi from '../settings/MiniUi.vue'
import { api, state, toast } from '../api'
import { t, type Key } from '../i18n'
import { install, platform, pwa, system, type System } from '../pwa'
import { copy } from '../settings/ui'

const os = platform(), here = system()
const SYSTEMS: readonly (readonly [System, string, 'any' | 'maskable' | 'apple', readonly Key[], Key])[] = [
  ['ios', 'iPhone, iPad', 'apple', ['settings.ios1', 'settings.ios2', 'settings.ios3'], 'settings.offIos'],
  ['android', 'Android', 'maskable', ['settings.android1', 'settings.android2'], 'settings.offAndroid'],
  ['mac', 'Mac', 'apple', ['settings.mac1', 'settings.mac2', 'settings.mac3'], 'settings.offMac'],
  ['windows', 'Windows', 'any', ['settings.windows1', 'settings.desktop2'], 'settings.offDesktop'],
  ['linux', 'Linux', 'any', ['settings.linux1', 'settings.desktop2'], 'settings.offDesktop'],
]
// Chrome from Flathub is sandboxed and needs this permission to create menu entries
const FLATPAK = 'flatpak override --user --filesystem=~/.local/share/applications:create --filesystem=~/.local/share/icons:create com.google.Chrome'
const done = computed(() => pwa.app || pwa.installed)
const phone = (k: System) => k === 'ios' || k === 'android'

async function go() { if (await install()) { toast(t('settings.installed')); open.value = null } }

const open = ref<System | null>(null), qr = ref('')
const cur = computed(() => SYSTEMS.find(([k]) => k === open.value))
const steps = computed<Key[]>(() => {
  const [k, , , all] = cur.value!
  if (k !== here) return phone(k) && !phone(here) ? ['settings.scan', ...all.slice(1)] : [...all]
  if (os === 'ios' || os === 'mac-safari') return all.slice(1)
  if (os === 'android') return ['settings.browserMenu', 'settings.addHome']
  // Chrome and Edge do not always offer it themselves, then their menu helps
  if (os === 'desktop') return ['settings.browserMenu', 'settings.asApp']
  return [...all]
})
const firefox = computed(() => open.value === here && os === 'firefox')
function show(k: System) {
  open.value = k
  if (phone(k) && !phone(here) && !qr.value) api<{ svg: string }>('GET', '/api/account/qr').then((r) => { qr.value = r.svg }).catch(() => {})
}
</script>

<template>
  <div class="page s-page">
    <section class="s-hero s-app">
      <div class="s-appt">
        <img :src="state.icons.any" width="92" height="92" alt="">
        <h2>{{ t('settings.asYourApp') }}</h2>
        <span v-if="done" class="s-yes"><Icon name="check" />{{ t('settings.installed') }}</span>
        <p v-if="pwa.bar" class="s-nobar"><kbd><Icon name="up" /></kbd>{{ t('settings.hideBar') }}</p>
        <button v-else type="button" class="btn sug" @click="pwa.prompt ? go() : show(here)"><Icon name="download" /> {{ t('settings.install') }}</button>
      </div>
      <div class="s-scene" aria-hidden="true">
        <div class="s-desk"><div class="s-win"><header><b>My Workspace</b><s></s><s></s><s></s></header><MiniUi /></div><div class="s-dock"><i></i><i></i><img :src="state.icons.any" alt=""><i></i><i></i></div></div>
        <div class="s-phone"><div><i v-for="n in 5" :key="n"></i><img :src="state.icons.maskable" alt=""><i v-for="n in 6" :key="n"></i></div></div>
      </div>
    </section>
    <h3 class="s-h">{{ t('settings.everywhere') }}</h3>
    <div class="s-5 sys">
      <button v-for="[k, name, icon] in SYSTEMS" :key="k" type="button" class="s-sys" @click="show(k)"><span class="s-wall" :class="k"><img :src="state.icons[icon]" :class="icon" alt=""></span><b>{{ name }}</b><small v-if="k === here">{{ t('settings.thisDevice') }}</small></button>
    </div>

    <AppDialog v-if="cur" :title="cur[1]" @close="open = null">
      <div class="s-how"><span class="s-wall" :class="cur[0]"><img :src="state.icons[cur[2]]" :class="cur[2]" alt=""></span><span v-if="phone(cur[0]) && !phone(here)" class="s-qr" role="img" :aria-label="t('settings.qrOf')" v-html="qr"></span></div>
      <template v-if="cur[0] === here && done"><p class="s-mid"><b>{{ t('settings.installed') }}</b></p></template>
      <button v-else-if="cur[0] === here && pwa.prompt" type="button" class="btn sug wide" @click="go"><Icon name="download" /> {{ t('settings.install') }}</button>
      <template v-else>
        <p v-if="firefox" class="s-mid">{{ t('settings.firefox') }}</p>
        <ol class="s-steps"><li v-for="(x, i) in steps" :key="x"><i>{{ i + 1 }}</i>{{ t(x) }}</li></ol>
      </template>
      <p v-if="cur[0] === 'ios' && !pwa.app" class="s-off" style="margin-top:16px">{{ t('settings.pushIos') }}</p>
      <p v-if="cur[0] === here && done" class="s-off">{{ t(cur[4]) }}</p>
      <details v-if="cur[0] === 'linux'" class="s-more"><summary>{{ t('settings.noIcon') }}</summary>
        <p>{{ t('settings.flatpak') }}</p>
        <div class="s-url"><input class="inp" readonly :value="FLATPAK" :aria-label="t('settings.command')" @focus="($event.target as HTMLInputElement).select()"><button type="button" class="btn" @click="copy(FLATPAK, 'settings.copied')">{{ t('settings.copy') }}</button></div>
      </details>
    </AppDialog>
  </div>
</template>
