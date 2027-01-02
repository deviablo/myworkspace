<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import FlagIcon from '../components/FlagIcon.vue'
import Icon from '../components/Icon.vue'
import MiniUi from '../settings/MiniUi.vue'
import LangPick from '../settings/LangPick.vue'
import { api, bytes, state, toast, when } from '../api'
import { t, type Key, type Lang } from '../i18n'
import { dayDot, monthShort, weekdayShort } from '../i18n/format'
import { freshOffline } from '../pwa'
import type { Workspace } from '../settings/people'
import { attempt, copy, queue } from '../settings/ui'
import AppDialog from '../components/AppDialog.vue'
import { checks, loadSystem, type Status, type SystemInfo } from '../settings/system'
import BackupCard from '../settings/BackupCard.vue'
import UpdateCard from '../settings/UpdateCard.vue'

const sys = ref<SystemInfo | null>(null)
const s = ref<Status | null>(null), w = ref<Workspace | null>(null)
let timer = 0
const status = async () => { s.value = await api<Status>('GET', '/api/admin/status') }
onMounted(async () => { timer = window.setInterval(() => { status().catch(() => {}) }, 30000); [, w.value, sys.value] = await Promise.all([status(), api<Workspace>('GET', '/api/admin/workspace'), loadSystem()]) })
onUnmounted(() => window.clearInterval(timer))
/** Is anything exposed? Tested the way a stranger would: requested without signing in */
const open = ref(false)
onMounted(async () => {
  const x = await api<Status>('GET', '/api/admin/status').catch(() => null)
  if (!x) return
  const got = await Promise.all(x.probes.map((u) => fetch(u, { cache: 'no-store', credentials: 'omit' }).then((r) => r.text()).catch(() => '')))
  open.value = x.open || got.some((g) => g.includes(x.mark))
})

const ok = computed(() => checks(s.value!, open.value))
const cronOk = computed(() => ok.value.cronOk), backupOk = computed(() => ok.value.backupOk), safe = computed(() => ok.value.safe), roomOk = computed(() => ok.value.roomOk), issue = computed(() => ok.value.issue)
// Security level: it is changed at the host, the workspace detects it by itself
const raise = ref(false), looking = ref(false)
async function check() {
  looking.value = true
  await status().catch(() => {})
  looking.value = false
  if (s.value!.level === 'high') { raise.value = false; open.value = false; toast(t('settings.levelHigh')) } else toast(t('settings.levelNotYet'))
}
const version = computed(() => (s.value!.version ? t('settings.version', { version: s.value!.version }) : t('settings.devVersion')))

const line = queue()
async function save(patch: Partial<Workspace>) {
  const was = { ...w.value! }
  Object.assign(w.value!, patch)
  const ok = await attempt(() => line(async () => { w.value = await api<Workspace>('PUT', '/api/admin/settings', patch) }))
  if (!ok) w.value = was
  if (patch.accent) paint()
}
function paint() {
  const x = w.value!
  document.getElementById('ws-theme')!.textContent = x.themeCss
  document.getElementById('ws-icon')?.setAttribute('href', x.favicon)
  document.querySelector('link[rel="apple-touch-icon"]')?.setAttribute('href', x.icons.apple)
  document.querySelector('.titlebar img')?.setAttribute('src', x.icons.any)
  state.icons = x.icons
  freshOffline()
}
const own = computed(() => !!w.value && !w.value.accents.includes(w.value.accent))
const dlg = ref<null | 'color' | 'days' | 'lang' | 'save' | 'update'>(null)
/** The last seven days: was there a backup? */
const nights = computed(() => {
  const saved = new Set((sys.value?.backups ?? []).map((b) => new Date(b.at).toDateString()))
  return [6, 5, 4, 3, 2, 1, 0].map((n) => { const d = new Date(); d.setDate(d.getDate() - n); return { day: d.toDateString(), name: weekdayShort((d.getDay() + 6) % 7), saved: saved.has(d.toDateString()) } })
})
const facts = computed(() => {
  const x = s.value!
  return [
    { icon: 'repeat', name: 'settings.auto', ok: cronOk.value, text: x.cron ? when(x.cron) : t('settings.waiting') },
    { icon: 'lock', name: 'settings.connection', ok: safe.value, text: t(x.https ? 'settings.encrypted' : safe.value ? 'settings.localOnly' : 'settings.plain') },
    { icon: 'archive', name: 'settings.backup', ok: backupOk.value || (!x.backup && !x.backupFailed), text: x.backup ? when(x.backup) : t('settings.firstBackup') },
    { icon: 'disk', name: 'settings.storage', ok: roomOk.value, text: x.diskTotal ? t('settings.roomOf', { free: bytes(x.diskFree), all: bytes(x.diskTotal) }) : t('settings.room', { free: bytes(x.diskFree) }) },
  ] as const
})
</script>

<template>
  <div class="page s-page">
    <template v-if="s && w && sys">
      <section class="card s-pulse" :class="issue ? 'warn' : 'ok'">
        <span class="s-ring" aria-hidden="true"><svg viewBox="0 0 120 120"><circle v-for="(x, i) in facts" :key="x.name" cx="60" cy="60" r="53" pathLength="100" :class="{ warn: !x.ok }" :style="{ '--i': i }" /></svg><img :src="state.icons.any" alt=""></span>
        <div class="w"><h2>{{ t(issue ? issue[0] : 'settings.allGood') }}</h2><p>{{ issue ? (issue[1] ? t(issue[1]) : s.backupFailed) : t('settings.allGoodText') }}</p>
          <div v-if="issue && !open && !cronOk" class="s-url"><input class="inp" readonly :value="s.cronUrl" :aria-label="t('settings.cronUrl')" @focus="($event.target as HTMLInputElement).select()"><button type="button" class="btn" @click="copy(s.cronUrl, 'settings.copied')"><Icon name="copy" /> {{ t('settings.copy') }}</button></div>
          <ul class="s-facts"><li v-for="x in facts" :key="x.name" :class="{ warn: !x.ok }" tabindex="0" :data-tip="t(x.name) + '\n' + x.text" :aria-label="t(x.name) + ': ' + x.text"><Icon :name="x.icon" />{{ t(x.name) }}</li></ul></div>
      </section>
      <section v-if="s.level" class="card s-gap s-lvl"><Icon name="lock" /><div class="w"><b>{{ t(s.level === 'high' ? 'settings.levelHigh' : 'settings.levelNormal') }}</b><p>{{ t(s.level === 'high' ? 'settings.levelHighText' : 'settings.levelNormalText') }}</p></div><button v-if="s.level === 'normal'" type="button" class="btn" @click="raise = true">{{ t('settings.levelRaise') }}</button></section>

      <div class="so sy s-gap">
        <button type="button" class="so-c sy-3" @click="dlg = 'color'"><h3>{{ t('settings.accent') }}<Icon name="next" /></h3><span class="sy-dots" aria-hidden="true"><i v-for="c in w.accents" :key="c" :class="{ on: c === w.accent }" :style="{ '--c': c }"></i><i v-if="own" class="on" :style="{ '--c': w.accent }"></i></span></button>
        <button type="button" class="so-c" @click="dlg = 'days'"><h3>{{ t('settings.holidays') }}<Icon name="next" /></h3><span v-if="w.holidays[0]" class="sy-day"><span class="sy-leaf"><small>{{ monthShort(w.holidays[0].day) }}</small><b>{{ Number(w.holidays[0].day.slice(8)) }}</b></span><span class="w"><b>{{ t(`calendar.${w.holidays[0].key}` as Key) }}</b><small>{{ w.holidayState || t('settings.nationwide') }}</small></span></span></button>
        <button type="button" class="so-c" @click="dlg = 'lang'"><h3>{{ t('general.language') }}<Icon name="next" /></h3><span class="sy-day"><FlagIcon :lang="w.language" /><span class="w"><b>{{ t(w.language === 'de' ? 'settings.inGerman' : 'settings.inEnglish') }}</b><small>{{ t(w.language === 'de' ? 'settings.dayGerman' : 'settings.dayEnglish') }}</small></span></span></button>
        <button type="button" class="so-c" @click="dlg = 'save'"><h3>{{ t('settings.backups') }}<Icon name="next" /></h3><span class="sy-nights" aria-hidden="true"><i v-for="n in nights" :key="n.day" :class="{ on: n.saved }"><Icon v-if="n.saved" name="check" /><small>{{ n.name }}</small></i></span><small>{{ s.backup ? when(s.backup) : t('settings.firstBackup') }}</small></button>
        <button type="button" class="so-c" @click="dlg = 'update'"><h3>{{ t('settings.update') }}<Icon name="next" /></h3><b class="sy-big">{{ s.version || version }}</b><small :class="{ news: sys.update.hint }">{{ sys.update.hint ? t('settings.versionThere', { version: sys.update.hint.version }) : t('settings.noNewer') }}</small></button>
      </div>

      <AppDialog v-if="dlg === 'color'" :title="t('settings.accent')" @close="dlg = null"><MiniUi />
        <div class="s-colors nine" role="radiogroup" :aria-label="t('settings.accent')">
          <button v-for="c in w.accents" :key="c" type="button" role="radio" :style="{ '--c': c }" :class="{ on: w.accent === c }" :aria-checked="w.accent === c" :aria-label="c" :autofocus="w.accent === c" @click="save({ accent: c })"><Icon v-if="w.accent === c" name="check" /></button>
          <label :class="{ on: own }" :style="own ? { '--c': w.accent, background: w.accent } : {}" :title="t('settings.ownColor')"><Icon v-if="own" name="check" /><input type="color" :value="w.accent" :aria-label="t('settings.ownColor')" @change="save({ accent: ($event.target as HTMLInputElement).value })"></label>
        </div></AppDialog>
      <AppDialog v-if="dlg === 'days'" :title="t('settings.holidays')" @close="dlg = null">
        <label class="field" data-holiday><span>{{ t('settings.state') }}</span><select class="inp" :value="w.holidayState" @change="save({ holidayState: ($event.target as HTMLSelectElement).value })"><option value="">{{ t('settings.nationwide') }}</option><option v-for="x in w.states" :key="x" :value="x">{{ x }}</option></select></label>
        <div class="s-hols"><div v-for="h in w.holidays" :key="h.day"><span><b>{{ dayDot(h.day) }}</b> {{ monthShort(h.day) }}</span>{{ t(`calendar.${h.key}` as Key) }}</div></div></AppDialog>
      <AppDialog v-if="dlg === 'lang'" :title="t('settings.workspaceLang')" @close="dlg = null"><p class="y-note">{{ t('settings.langHint') }}</p><LangPick class="s-gap" :model-value="w.language" :label="t('settings.workspaceLang')" @update:model-value="(l) => save({ language: l })" /></AppDialog>
      <AppDialog v-if="dlg === 'save'" :title="t('settings.backups')" @close="dlg = null"><BackupCard :info="sys" @change="(x) => (sys = x)" /></AppDialog>
      <AppDialog v-if="dlg === 'update'" :title="t('settings.update')" @close="dlg = null"><UpdateCard :info="sys" :version="version" @change="(x) => (sys = x)" /></AppDialog>
      <AppDialog v-if="raise" :title="t('settings.levelHigh')" :action="t('settings.levelCheck')" :busy="looking" @close="raise = false" @act="check">
        <p style="margin-top:0">{{ t('settings.levelHow') }}</p>
        <dl class="s-path"><dt>{{ t('settings.levelOld') }}</dt><dd>…/{{ s.folder }}</dd><dt>{{ t('settings.levelNew') }}</dt><dd>…/{{ s.folder }}<b>/public</b></dd></dl>
        <p class="s-off">{{ t('settings.levelNote') }}</p>
      </AppDialog>
    </template>
  </div>
</template>
