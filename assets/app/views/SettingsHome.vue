<!-- The start of the settings: every card already shows what is behind it -->
<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import { api, avStyle, boxStyle, state } from '../api'
import { t } from '../i18n'
import { weekdayShort } from '../i18n/format'
import { loadAccounts, mail } from '../mail/store'
import { everyone, type SharedBox, type Workspace } from '../settings/people'
import SignatureEditor from '../settings/SignatureEditor.vue'
import { checks, type Status } from '../settings/system'

interface Week { workdays: number[]; homeofficeDays: number[]; hours: [number, number][] }
const admin = state.me.role === 'admin'
const week = ref<Week>(), me = ref<{ sessions: unknown[]; signature: string }>(), sign = ref<string>()
const w = ref<Workspace>(), boxes = ref<SharedBox[]>(), status = ref<Status>()
/** Each card fills by itself; one that gets no data still leads to its page */
const fill = async <T>(url: string, set: (x: T) => unknown) => { await api<T>('GET', url).then(set).catch(() => {}) }
onMounted(() => {
  fill<Week>('/api/settings/calendar', (x) => { week.value = x })
  fill<NonNullable<typeof me.value>>('/api/account', async (x) => {
    me.value = x
    await loadAccounts().catch(() => {})
    const own = mail.accounts.filter((a) => !a.shared), main = own.find((a) => a.main) ?? own[0]
    if (main) await fill<{ html: string }>(`/api/mail/${main.id}/signature`, (s) => { sign.value = s.html })
    sign.value ??= x.signature
  })
  if (!admin) return
  fill<Workspace>('/api/admin/workspace', (x) => { w.value = x })
  fill<Status>('/api/admin/status', (x) => { status.value = x })
  if (!state.single) fill<SharedBox[]>('/api/admin/shared', (x) => { boxes.value = x })
})

const FROM = 360, TO = 1260
const kind = (i: number) => (!week.value?.workdays.includes(i) ? '' : week.value.homeofficeDays.includes(i) ? 'home' : 'work')
const bar = (i: number) => {
  if (!week.value || !kind(i)) return undefined
  const [a, b] = week.value.hours[i].map((m) => Math.max(0, Math.min(100, ((m - FROM) / (TO - FROM)) * 100)))
  return { top: a + '%', bottom: 100 - b + '%' }
}
const people = computed(() => (w.value ? everyone(w.value) : []))
const free = computed(() => Math.max(0, (w.value?.maxPeople ?? 0) - people.value.length))
const broken = computed(() => boxes.value?.some((b) => b.error))
const issue = computed(() => (status.value ? checks(status.value, status.value.open).issue : undefined))
</script>

<template>
  <div class="page s-page s-start">
    <nav class="so" :aria-label="t('general.settings')">
      <RouterLink to="/settings/profile" class="so-c so-me">
        <span class="avatar" :style="avStyle(state.me)">{{ state.me.name[0] }}</span>
        <span class="w"><b>{{ state.me.name }}</b><small>{{ t('settings.profileLead') }}</small><em v-if="me"><Icon name="shield" />{{ t('settings.devicesIn', { n: me.sessions.length }) }}</em></span><Icon name="next" />
      </RouterLink>

      <RouterLink to="/settings/calendar" class="so-c so-week">
        <h2>{{ t('general.calendar') }}<Icon name="next" /></h2>
        <span class="so-days" aria-hidden="true"><span v-for="i in [0, 1, 2, 3, 4, 5, 6]" :key="i" :class="kind(i)"><i><u v-if="kind(i)" :style="bar(i)"><Icon v-if="kind(i) === 'home'" name="home" /></u></i>{{ weekdayShort(i) }}</span></span>
      </RouterLink>

      <RouterLink to="/settings/mail" class="so-c so-mail">
        <h2>{{ t('general.mail') }}<Icon name="next" /></h2>
        <span class="so-paper" aria-hidden="true"><i></i><i></i><i></i><SignatureEditor v-if="sign" :key="sign" v-model="sign" readonly /><small v-else-if="sign === ''">{{ t('settings.noSignature') }}</small></span>
      </RouterLink>

      <RouterLink to="/settings/app" class="so-c so-app">
        <h2>{{ t('settings.app') }}<Icon name="next" /></h2><small>{{ t('settings.asYourApp') }}</small>
        <span class="so-dev" aria-hidden="true"><i v-for="n in 4" :key="n"></i><img :src="state.icons.any" alt=""><i v-for="n in 4" :key="'b' + n"></i></span>
      </RouterLink>

      <template v-if="admin">
        <RouterLink to="/settings/team" class="so-c so-team">
          <h2>{{ t('settings.team') }}<Icon name="next" /></h2>
          <span class="so-faces"><PersonFace v-for="p in people.slice(0, people.length > 7 ? 6 : 7)" :key="p.key" :person="p" :class="{ wait: p.key[0] === 'i' }" /><span v-if="people.length > 7" class="avatar more">+{{ people.length - 6 }}</span><span v-if="free" class="avatar plus"><Icon name="plus" /></span></span>
          <small v-if="w">{{ free ? t('settings.freePlaces', { n: free }) : t('settings.allPlaces') }}</small>
        </RouterLink>

        <RouterLink v-if="!state.single" to="/settings/mailboxes" class="so-c so-box">
          <h2>{{ t('settings.mailboxes') }}<Icon name="next" /></h2>
          <span v-if="boxes" class="so-faces"><span v-for="b in boxes.slice(0, boxes.length > 3 ? 2 : 3)" :key="b.id" class="avatar" :style="boxStyle(b)" :title="b.name">{{ b.name[0] }}</span><span v-if="boxes.length > 3" class="avatar more">+{{ boxes.length - 2 }}</span><span class="avatar plus"><Icon name="plus" /></span></span>
          <small v-if="boxes" :class="{ bad: broken }">{{ broken ? t('settings.loginFailed') : boxes.length ? t('settings.boxesN', { n: boxes.length }) : t('settings.noShared') }}</small>
        </RouterLink>

        <RouterLink to="/settings/system" class="so-c so-sys" :class="{ ok: issue === null, warn: issue }">
          <h2>{{ t('settings.system') }}<Icon name="next" /></h2>
          <template v-if="issue !== undefined"><span class="so-tick"><Icon :name="issue ? 'warn' : 'check'" /></span><b>{{ t(issue ? issue[0] : 'settings.allGood') }}</b></template>
        </RouterLink>
      </template>
    </nav>
  </div>
</template>
