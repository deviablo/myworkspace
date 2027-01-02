<script setup lang="ts">
import Icon from '../components/Icon.vue'
import { state } from '../api'
import { t } from '../i18n'
import { duration } from '../i18n/format'
import { projectOf, rhythm, type OwnTask, tk } from '../tasks/store'
import { drag, startDrag } from './drag'
import { wasDragged } from '../drag'
import { checkTask, limitOf, placeTask, plan, todo } from './tasks'

const open = (x: OwnTask) => { if (!wasDragged() && !x.done) plan.open = { task: x, slot: null, occ: x.occ } }
function grab(e: PointerEvent, x: OwnTask) { if (!x.done) startDrag(e, { label: x.title, minutes: x.minutes, until: limitOf(x.team), drop: (at) => { if (at !== 'tray') placeTask(x, at) } }, false) }
</script>

<template>
  <aside class="k-tray" :class="{ over: drag.tray }" :aria-label="t('calendar.myTasks')">
    <section v-for="[name, list] in ([['sprint', todo], ['extra', tk.own]] as ['sprint' | 'extra', OwnTask[]][])" :key="name">
      <h2>{{ t(`calendar.${name}`) }}<span>{{ list.filter((x) => !x.done).length || '' }}</span><button type="button" class="ib sm" :title="t(name === 'extra' ? 'calendar.newOwnTask' : 'tasks.newProjectTask')" :aria-label="t(name === 'extra' ? 'calendar.newOwnTask' : 'tasks.newProjectTask')" @click="plan.open = { task: null, slot: null, occ: null, own: name === 'extra' }"><Icon name="plus" /></button></h2>
      <div v-if="name === 'sprint' && !tk.sprint.running" class="k-none">{{ t('calendar.notStarted') }}</div>
      <div v-for="x in list" :key="x.id + (x.occ ?? '')" class="k-card" :class="{ priv: x.private, done: x.done, grab: !x.done }" :role="x.done ? undefined : 'button'" :tabindex="x.done ? undefined : 0" :title="x.title" @pointerdown="grab($event, x)" @click="open(x)" @keydown.enter.self.prevent="open(x)" @keydown.space.self.prevent="open(x)">
        <button v-if="!x.team && !x.repeat" type="button" class="k-tick" :class="{ on: x.done }" :aria-label="t(x.done ? 'calendar.uncheck' : 'calendar.check', { title: x.title })" :aria-pressed="x.done" @click.stop="checkTask(x)"><Icon name="check" /></button>
        <span class="w">{{ x.title }}<small v-if="projectOf(x.project)" class="pj"><i :style="{ background: projectOf(x.project)!.color }"></i>{{ projectOf(x.project)!.name }}</small><small v-if="x.note && !x.done">{{ x.note }}</small></span>
        <span v-if="x.back && !x.done" class="k-back" :title="t('calendar.leftOver')">↩</span>
        <span v-if="x.open" class="k-open" :title="t('calendar.openSprints', { n: x.open })">{{ x.open }}×</span>
        <Icon v-if="x.private" name="lock" :title="t('general.private')" /><Icon v-if="x.repeat" name="repeat" :title="rhythm(x)" />
        <small v-if="!x.done" class="du">{{ duration(x.minutes) }}</small>
      </div>
    </section>
  </aside>
</template>
