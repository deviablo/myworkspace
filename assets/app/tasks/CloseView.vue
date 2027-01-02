<!-- Joint review of the sprint. Deliberately no reasons and no evaluation per person. -->
<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import { state } from '../api'
import { t } from '../i18n'
import { people, projectOf, sprintTasks, type Task, tk } from './store'
import TaskMark from './TaskMark.vue'

const byPerson = (l: Task[]) => l.map((x) => ({ x, p: people.value.find((p) => p.id === x.who) })).sort((a, b) => people.value.indexOf(a.p!) - people.value.indexOf(b.p!))
const done = computed(() => byPerson(sprintTasks.value.filter((x) => x.done))), open = computed(() => byPerson(sprintTasks.value.filter((x) => !x.done)))
const all = computed(() => sprintTasks.value.length)
const R = 78, C = 2 * Math.PI * R
const projects = computed(() => {
  const by = new Map<number | null, { name: string; color: string; all: number; done: number }>()
  for (const x of sprintTasks.value) {
    const p = projectOf(x.project), g = by.get(p?.id ?? null) ?? { name: p?.name ?? t('tasks.moreProjects'), color: p?.color ?? 'var(--muted)', all: 0, done: 0 }
    g.all++; if (x.done) g.done++
    by.set(p?.id ?? null, g)
  }
  const l = [...by.values()].sort((a, b) => b.all - a.all || b.done - a.done || a.name.localeCompare(b.name))
  if (l.length <= 5) return l
  const rest = l.slice(4)
  return [...l.slice(0, 4), { name: t('tasks.moreProjects'), color: 'var(--muted)', all: rest.reduce((n, g) => n + g.all, 0), done: rest.reduce((n, g) => n + g.done, 0) }]
})
const most = computed(() => Math.max(1, ...projects.value.map((g) => g.all)))
const last = computed(() => [...tk.history.slice(-4), { n: tk.sprint.n, done: done.value.length, open: open.value.length }])
const top = computed(() => Math.max(1, ...last.value.map((h) => h.done + h.open)))
const tip = (h: { n: number; done: number; open: number }) => [t('calendar.sprintN', { n: h.n }), t('tasks.nDone', { n: h.done }), t('tasks.nOpen', { n: h.open })].join('\n')
</script>

<template>
  <div class="tk-close">
    <section class="card"><h3>{{ t('tasks.achieved') }}</h3>
      <div class="tk-chart" role="img" :aria-label="t('tasks.doneOfAll', { done: done.length, all })">
        <svg viewBox="0 0 190 190" aria-hidden="true"><circle cx="95" cy="95" :r="R" class="rest" /><circle v-if="done.length" cx="95" cy="95" :r="R" class="got" :stroke-linecap="done.length < all ? 'round' : 'butt'" :stroke-dasharray="`${(done.length / all) * C} ${C}`" transform="rotate(-90 95 95)" /></svg>
        <div aria-hidden="true"><b>{{ done.length }}</b><span>{{ t('tasks.ofAll', { n: all }) }}</span></div>
      </div>
    </section>
    <section class="card"><h3>{{ t('tasks.projects') }}</h3>
      <div class="tk-prog"><div v-for="g in projects" :key="g.name" role="img" :aria-label="`${g.name}: ${t('tasks.doneOfAll', { done: g.done, all: g.all })}`"><p><span :title="g.name">{{ g.name }}</span><b>{{ g.done }}</b><small>{{ t('tasks.ofAll', { n: g.all }) }}</small></p><i :style="{ '--c': g.color, width: (100 * g.all) / most + '%' }"><u :style="{ width: (100 * g.done) / g.all + '%' }"></u></i></div></div>
    </section>
    <section class="card"><h3>{{ t('tasks.lastSprints') }}<span class="tk-key"><i class="d"></i>{{ t('general.done') }}<i class="o"></i>{{ t('tasks.open') }}</span></h3>
      <div class="tk-bars"><div v-for="h in last" :key="h.n" tabindex="0" role="img" :data-tip="tip(h)" :aria-label="tip(h).replaceAll('\n', ', ')" :class="{ now: h.n === tk.sprint.n }">
        <span><i v-if="h.open" class="o" :style="{ height: (100 * h.open) / top + '%' }"></i><i v-if="h.done" class="d" :style="{ height: (100 * h.done) / top + '%' }"></i></span><em>{{ h.n }}</em>
      </div></div>
    </section>
  </div>
  <div class="tk-close two">
    <section v-for="[name, list, ok] in ([[t('general.done'), done, true], [t('calendar.leftOver'), open, false]] as const)" :key="name" class="card tk-res">
      <h3><span class="tk-dot" :class="{ ok }"><Icon v-if="ok" name="check" /><template v-else>↩</template></span>{{ name }}<small>{{ list.length }}</small></h3>
      <div v-for="{ x, p } in list" :key="x.id" class="tk-line" :data-task="x.id" tabindex="-1"><PersonFace v-if="p && !state.single" :person="p" /><span class="w" :title="x.title">{{ x.title }}</span><span v-if="!ok && x.open" class="k-open" :title="t('calendar.openSprints', { n: x.open + 1 })">{{ x.open + 1 }}×</span><TaskMark :task="x" /></div>
    </section>
  </div>
</template>
