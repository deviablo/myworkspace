<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, toast } from '../api'
import { compose } from '../mail/compose'
import { mail } from '../mail/store'
import { t } from '../i18n'
import { duration, weekday, weekdayShort } from '../i18n/format'
import { bk, type BookingLink, editLink, type Kind, KINDS, kindsText, loadLinks, removeLink } from './bookings'
import { tm } from './store'

const router = useRouter()
const f = computed(() => bk.edit!)
const more = ref(false)
watch(() => bk.edit?.id, () => { const e = bk.edit; more.value = !!e && (!!e.weekdays || e.from !== null || e.lead !== 1 || e.maxPerDay !== 8) })
const DUR = [15, 30, 45, 60, 90, 120], BLK = [0, 15, 30, 45, 60, 90, 120]
const LEAD = ['calendar.lead0', 'calendar.lead1', 'calendar.lead2', 'calendar.lead3'] as const
const mins = (s: string) => { const [h, m] = s.split(':').map(Number); return h * 60 + m }
const days = computed(() => f.value.weekdays ?? bk.usual.workdays.filter((d) => d < 5))
function toggleDay(d: number) { f.value.weekdays = [0, 1, 2, 3, 4].filter((x) => (x === d) !== days.value.includes(x)) }
function setTime(k: 'from' | 'to', v: string) {
  if (v === '') { f.value.from = f.value.to = null; return }
  f.value[k] = Number(v)
  const [a, b] = bk.usual.hours[days.value[0] ?? 0]
  f.value.from ??= a; f.value.to ??= b
}
function toggleKind(k: Kind) { f.value.kinds = KINDS.map((x) => x.k).filter((x) => (x === k) !== f.value.kinds.includes(x)) }

async function save() {
  const { id, busy: _b, error: _e, ...body } = f.value
  f.value.busy = true; f.value.error = ''
  try {
    const l = await api<BookingLink>(id ? 'PUT' : 'POST', '/api/booking-links' + (id ? '/' + id : ''), body)
    bk.edit = null; bk.show = l; loadLinks()
  } catch (e) { f.value.error = (e as Error).message; f.value.busy = false }
}
function cancel() {
  const id = f.value.id
  bk.edit = null
  if (id) removeLink(id)
}
async function copy(l: BookingLink) { try { await navigator.clipboard.writeText(l.url); toast(t('calendar.linkCopied')); bk.show = null } catch { toast(t('calendar.copyYourself')) } }
function byMail(l: BookingLink) {
  const esc = (s: string) => s.replace(/[&<>"]/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[x]!)
  compose({ subject: l.title, html: `${esc(t('calendar.mailHello'))}<br><br>${esc(t('calendar.mailPick'))}<br><a href="${esc(l.url)}">${esc(l.url)}</a>` })
  bk.show = null
}
</script>

<template>
  <AppDialog v-if="bk.edit" :title="t('calendar.link')" :action="t('general.save')" :cancel="t('general.delete')" :confirm="!!f.id" closable :busy="f.busy" :disabled="!f.title.trim() || !f.kinds.length || !days.length" @close="bk.edit = null" @cancel="cancel" @act="save">
    <form @submit.prevent="save">
      <div v-if="f.error" class="err">{{ f.error }}</div>
      <label class="field"><span>{{ t('calendar.about') }}</span><input v-model="f.title" class="inp" maxlength="120" autocomplete="off"></label>
      <div class="k-two">
        <label class="field"><span>{{ t('general.duration') }}</span><select v-model="f.duration" class="inp"><option v-for="m in DUR" :key="m" :value="m">{{ duration(m) }}</option></select></label>
        <label class="field"><span>{{ t('calendar.buffer') }}</span><select v-model="f.blocker" class="inp"><option v-for="m in BLK" :key="m" :value="m">{{ m ? t('calendar.each', { time: duration(m) }) : t('calendar.noBuffer') }}</option></select></label>
      </div>
      <div class="k-pick" role="group" :aria-label="t('calendar.kind')"><label v-for="k in KINDS" :key="k.k" class="k-toggle"><input type="checkbox" :checked="f.kinds.includes(k.k)" @change="toggleKind(k.k)"><Icon :name="k.icon" />{{ t(k.name) }}</label></div>
      <label v-if="f.kinds.includes('video')" class="field"><span>{{ t('calendar.videoLink') }}</span><input v-model="f.videoUrl" class="inp" inputmode="url" placeholder="https://"><small v-if="!f.videoUrl.trim()" class="help">{{ t('calendar.videoLater') }}</small></label>
      <label v-if="f.kinds.includes('place')" class="field"><span>{{ t('calendar.address') }}</span><textarea v-model="f.address" class="inp" rows="2" maxlength="300"></textarea></label>
      <button v-if="!more" type="button" class="k-more-btn" @click="more = true">{{ t('calendar.moreFields') }}</button>
      <template v-else>
        <div class="k-pick five" role="group" :aria-label="t('calendar.bookable')"><label v-for="d in 5" :key="d" class="k-toggle" :title="weekday(d - 1)"><input type="checkbox" :checked="days.includes(d - 1)" @change="toggleDay(d - 1)">{{ weekdayShort(d - 1) }}</label></div>
        <div class="k-two">
          <label class="field"><span>{{ t('calendar.from') }}</span><select class="inp" :value="f.from ?? ''" @change="setTime('from', ($event.target as HTMLSelectElement).value)"><option value="">{{ t('calendar.workTime') }}</option><option v-for="i in 96" :key="i" :value="(i - 1) * 15">{{ tm((i - 1) * 15) }}</option></select></label>
          <label class="field"><span>{{ t('calendar.to') }}</span><select class="inp" :value="f.to ?? ''" @change="setTime('to', ($event.target as HTMLSelectElement).value)"><option value="">{{ t('calendar.workTime') }}</option><option v-for="i in 96" :key="i" :value="i * 15">{{ tm(i * 15) }}</option></select></label>
        </div>
        <div class="k-two">
          <label class="field"><span>{{ t('calendar.earliest') }}</span><select v-model="f.lead" class="inp"><option v-for="(l, i) in LEAD" :key="i" :value="i">{{ t(l) }}</option></select></label>
          <label class="field"><span>{{ t('calendar.maxPerDay') }}</span><select v-model="f.maxPerDay" class="inp"><option v-for="n in [1, 2, 3, 4, 5, 6, 8, 10, 0]" :key="n" :value="n">{{ n ? t('calendar.events', { n }) : t('calendar.noLimit') }}</option></select></label>
        </div>
      </template>
      <small v-if="!bk.mailbox" class="help errtxt">{{ t('calendar.linkNoMailbox') }}</small>
      <button type="submit" hidden></button>
    </form>
  </AppDialog>

  <AppDialog v-if="bk.show" :title="bk.show.title" @close="bk.show = null">
    <p class="k-desc">{{ duration(bk.show.duration) }} · {{ kindsText(bk.show) }}</p>
    <div class="k-url">{{ bk.show.url }}</div>
    <div class="k-four">
      <button type="button" class="btn sug" @click="copy(bk.show)"><Icon name="copy" /> {{ t('calendar.copy') }}</button>
      <button v-if="mail.accounts.length" type="button" class="btn" @click="byMail(bk.show)"><Icon name="mail" /> {{ t('calendar.byMail') }}</button>
      <a class="btn" :href="bk.show.url" target="_blank" rel="noopener"><Icon name="eye" /> {{ t('calendar.preview') }}</a>
      <button type="button" class="btn" @click="editLink(bk.show)"><Icon name="pen" /> {{ t('general.edit') }}</button>
    </div>
  </AppDialog>
</template>
