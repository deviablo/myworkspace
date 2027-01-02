<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PersonFace from '../components/PersonFace.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { month as monthName, weekdayLetter } from '../i18n/format'
import { tk } from '../tasks/store'
import { bk, MAX, newLink } from './bookings'
import { add, cal, colleagues, dayNo, load, monday, range, SHOWN, type Sub, toggleShown, wd, weekNo, weekShare } from './store'
import { editSub, newSub } from './subs'

defineProps<{ mini?: boolean }>()
const month = ref(cal.anchor.slice(0, 7))
watch(() => cal.anchor, (a) => { month.value = a.slice(0, 7) })
const cells = computed(() => range(monday(month.value + '-01'), 42))
function step(n: number) { const [y, m] = month.value.split('-').map(Number), d = new Date(y, m - 1 + n, 1); month.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }
const week = computed(() => monday(cal.anchor))
function sprint(d: string) {
  const s = tk.sprint.running ? tk.sprint.days : []
  if (!s.includes(d)) return ''
  return (d < cal.today ? 'was' : 'is') + (wd(d) === 0 || !s.includes(prev(d)) ? ' a' : '') + (wd(d) === 6 || !s.includes(next(d)) ? ' z' : '')
}
const prev = (d: string) => add(d, -1), next = (d: string) => add(d, 1)
const full = computed(() => cal.shown.length >= SHOWN)
const mine = computed(weekShare)
async function toggleSub(s: Sub) { try { await api('PATCH', `/api/subscriptions/${s.id}`, { shown: !s.shown }) } catch (e) { toast((e as Error).message) } load() }
</script>

<template>
  <div class="k-side">
    <div v-if="mini" class="k-mini kws">
      <div class="mt"><IconButton icon="prev" :title="t('calendar.prevMonth')" class="sm" @click="step(-1)" /><b>{{ monthName(month) }} {{ month.slice(0, 4) }}</b><IconButton icon="next" :title="t('calendar.nextMonth')" class="sm" @click="step(1)" /></div>
      <i class="kw" aria-hidden="true">{{ t('calendar.weekNoShort') }}</i><i v-for="i in 7" :key="i" aria-hidden="true">{{ weekdayLetter(i - 1) }}</i>
      <template v-for="(d, i) in cells" :key="d"><button v-if="i % 7 === 0" type="button" tabindex="-1" class="kw" :class="{ now: d === week }" :title="t('calendar.weekNoLong', { n: weekNo(d) })" @click="cal.anchor = d">{{ weekNo(d) }}</button><button type="button" tabindex="-1" :class="[sprint(d), { out: d.slice(0, 7) !== month, today: d === cal.today, week: cal.view === 'week' && monday(d) === week }]" :title="sprint(d) ? t('calendar.sprintN', { n: tk.sprint.n }) : undefined" @click="cal.anchor = d"><span>{{ dayNo(d) }}</span></button></template>
    </div>
    <section class="k-share" :aria-label="t('calendar.yourWeek')">
      <h4>{{ t('calendar.yourWeek') }}</h4>
      <div class="bar" aria-hidden="true"><i v-if="mine.events" :style="{ flex: mine.events }"></i><i v-if="mine.tasks" class="t" :style="{ flex: mine.tasks }"></i></div>
      <p><u></u>{{ t('calendar.weekEvents') }}<b>{{ mine.share }} %</b></p>
      <p><u class="t"></u>{{ t('general.tasks') }}<b>{{ mine.tasks ? 100 - mine.share : 0 }} %</b></p>
    </section>
    <template v-if="colleagues().length">
      <h3>{{ t('calendar.team') }}</h3>
      <button v-for="m in colleagues()" :key="m.id" type="button" class="k-row" :style="{ '--c': m.color }" :aria-pressed="cal.shown.includes(m.id)" :disabled="full && !cal.shown.includes(m.id)" :title="full && !cal.shown.includes(m.id) ? t('calendar.maxShown', { n: SHOWN }) : t('calendar.toggle')" @click="toggleShown(m.id)"><PersonFace :person="m" /><span class="n">{{ m.first }}</span><i class="bx"><Icon name="check" /></i></button>
    </template>
    <h3>{{ t('calendar.links') }}<button type="button" class="ib sm" :disabled="bk.links.length >= MAX" :title="bk.links.length >= MAX ? t('calendar.maxLinks', { n: MAX }) : t('calendar.newLink')" :aria-label="t('calendar.newLink')" @click="newLink"><Icon name="plus" /></button></h3>
    <button v-for="l in bk.links" :key="l.id" type="button" class="k-row" style="--c:var(--accent)" @click="bk.show = l"><span class="rd"><Icon name="link" /></span><span class="n">{{ l.title }}</span></button>
    <h3>{{ t('calendar.subscribed') }}<button type="button" class="ib sm" :disabled="cal.subs.length >= 3" :title="cal.subs.length >= 3 ? t('calendar.maxSubs', { n: 3 }) : t('calendar.subscribe')" :aria-label="t('calendar.subscribe')" @click="newSub"><Icon name="plus" /></button></h3>
    <div v-for="s in cal.subs" :key="s.id" class="k-sub">
      <button type="button" class="k-row" :style="{ '--c': s.color }" :aria-pressed="s.shown" :title="s.error ?? t('calendar.toggle')" @click="toggleSub(s)"><span class="rd"><Icon name="globe" /></span><span class="n">{{ s.name }}</span><Icon v-if="s.error" name="warn" class="bad" /><i class="bx"><Icon name="check" /></i></button>
      <IconButton icon="pen" :title="t('calendar.editX', { name: s.name })" class="sm" @click="editSub(s)" />
    </div>
  </div>
</template>
