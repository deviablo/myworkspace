<!-- Development only: the design guide with real parts of the app (/components). Not in the package. -->
<script setup lang="ts">
import { ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import DurationPick from '../components/DurationPick.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PageHead from '../components/PageHead.vue'
import PersonFace from '../components/PersonFace.vue'
import SplitLine from '../components/SplitLine.vue'
import SwitchRow from '../components/SwitchRow.vue'
import { ICONS } from '../icons'

const root = document.documentElement
const dark = ref(root.dataset.theme === 'dark'), narrow = ref(false)
function theme() { dark.value = !dark.value; if (dark.value) root.dataset.theme = 'dark'; else delete root.dataset.theme }
/** Name, where it is used. The value is read from the page, so the guide cannot be out of date. */
const COLORS: [string, [string, string][]][] = [
  ['Basics', [['--bg', 'Behind everything'], ['--paper', 'Cards, windows, fields'], ['--surface', 'Side columns'], ['--fill', 'Hover, switches'], ['--line', 'Borders of fields and buttons'], ['--line-soft', 'Borders of cards, separators'], ['--ink', 'Text'], ['--muted', 'Secondary text']]],
  ['Accent and states', [['--accent', 'The one main action, today'], ['--danger', 'Deletes for good'], ['--ok', 'Worked'], ['--warn', 'Needs attention']]],
  ['Calendar', [['--k-ev', 'Work event'], ['--k-task', 'Task'], ['--k-priv', 'Private event or task'], ['--k-home', 'Working from home'], ['--k-away', 'Away'], ['--k-bday', 'Birthday'], ['--k-hol', 'Public holiday'], ['--k-feed', 'Subscribed calendar']]],
]
const TYPE: [number, number, string][] = [[28, 600, 'Large name'], [18, 600, 'Page title'], [16, 600, 'Window title'], [15, 600, 'Card heading'], [14, 400, 'Text and buttons'], [13, 400, 'Label'], [12, 400, 'Secondary']]
const SPACE = [2, 4, 6, 8, 10, 12, 16, 20, 24], CORNERS: [number, string][] = [[8, 'Small parts'], [12, 'Buttons, fields'], [16, 'Cards'], [20, 'Windows']]
const view = ref<'week' | 'month'>('week'), minutes = ref<number | null>(45), on = ref(true), split = ref(200)
const dlg = ref<'' | 'form' | 'confirm' | 'danger'>('')
const people = [{ id: 1, name: 'Anna Kern', color: '#3b82c4' }, { id: 2, name: 'Ben Roth', color: '#8a6a4f' }, { id: 3, name: 'Clara Weiß', color: '#5f8f3a' }]
</script>

<template>
  <PageHead title="Design guide" action="Create">
    <template #switch><ChoiceBar v-model="view" :options="[['week', 'Week'], ['month', 'Month']]" label="View" /></template>
  </PageHead>
  <div class="content tk">
    <div class="tk-head"><button type="button" class="btn" @click="theme">{{ dark ? 'Light' : 'Dark' }}</button><button type="button" class="btn" @click="narrow = !narrow">{{ narrow ? 'Wide' : 'Narrow' }}</button></div>
    <div class="g" :style="{ width: narrow ? '343px' : 'auto' }">
      <h2>1. Windows</h2>
      <section class="card"><p class="verdict yes"><Icon name="check" />Every window looks like this</p>
        <div class="dlg"><div class="dh"><b>New event</b><IconButton icon="x" title="Close" /></div><div class="db"><label class="field"><span>Title</span><input class="inp" value="Site visit"></label><label class="field"><span>Repeat</span><select class="inp"><option>Every week</option></select></label></div><div class="df"><button type="button" class="btn">Delete</button><button type="button" class="btn sug">Save</button></div></div>
      </section>
      <section class="card"><h3>Rules</h3><ul>
        <li>The title is on the left in its own row, 16 and bold. A line separates it from the content.</li>
        <li>The X is in that same row, always on the right.</li>
        <li>24 inside, 16 on the phone. Corners 20.</li>
        <li>The buttons are in a row of their own at the bottom: the quiet one on the left, the main action on the right.</li>
        <li>On the phone a window comes from below and keeps clear of the edge.</li>
        <li>Build it with <code>AppDialog</code>. Only the event window places itself next to the event and uses the same <code>dh</code>, <code>db</code> and <code>df</code>.</li>
      </ul><p><button type="button" class="btn" @click="dlg = 'form'">Form</button> <button type="button" class="btn" @click="dlg = 'confirm'">Question</button> <button type="button" class="btn" @click="dlg = 'danger'">Delete</button></p></section>
      <section class="card"><p class="verdict no"><Icon name="x" />Not like this: no title row, the X floats next to the content</p>
        <div class="old bad"><IconButton icon="x" title="Close" /><ChoiceBar v-model="view" :options="[['week', 'Event'], ['month', 'Away']]" label="Kind" /><label class="field" style="margin-top:16px"><span>Title</span><input class="inp"></label><button type="button" class="btn sug">Save</button></div>
      </section>

      <h2>2. Colours</h2>
      <section v-for="[name, list] in COLORS" :key="name" class="card"><h3>{{ name }}</h3><div class="sw-l"><div v-for="[v, use] in list" :key="v"><i :style="{ background: `var(${v})` }"></i><span>{{ use }}<small>{{ v }}</small></span></div></div></section>
      <section class="card"><h3>Work and private</h3><p class="rule">Private has its own colour and the lock in every view. Events are filled, tasks have a circle.</p><div class="cal">
        <div class="k-ev"><b>Team meeting</b><span class="t">9:00</span></div>
        <div class="k-ev priv"><b>Sports</b><span class="t">18:00</span><span class="k-ics"><Icon name="lock" /></span></div>
        <div class="k-task"><button type="button" class="k-tick" aria-label="Done"></button><span class="w">File receipts</span></div>
        <div class="k-task priv"><button type="button" class="k-tick" aria-label="Done"></button><span class="w">Water the plants</span><span class="k-ics"><Icon name="lock" /></span></div>
      </div></section>

      <h2>3. Type, spacing, corners</h2>
      <section class="card ty"><h3>Type</h3><div v-for="[n, w, use] in TYPE" :key="n"><span :style="{ fontSize: n + 'px', fontWeight: w }">{{ use }}</span><small>{{ n }} px</small></div></section>
      <section class="card"><h3>Spacing</h3><p class="rule">Only these steps.</p><div class="sp"><div v-for="n in SPACE" :key="n"><i :style="{ width: n + 'px' }"></i>{{ n }}</div></div></section>
      <section class="card"><h3>Corners</h3><p class="rule">The larger the part, the rounder.</p><div class="sp"><div v-for="[n, use] in CORNERS" :key="n"><u :style="{ borderRadius: n + 'px' }"></u>{{ n }} · {{ use }}</div></div></section>

      <h2>4. Buttons and fields</h2>
      <section class="card"><h3>Buttons</h3><p class="rule">40 high, 44 on the phone. One orange button per window or page.</p><p><button type="button" class="btn sug">Main action</button> <button type="button" class="btn">Quiet</button></p><p><button type="button" class="btn dest">Delete</button> <button type="button" class="btn sug" disabled>Locked</button> <IconButton icon="pen" title="Edit" /></p></section>
      <section class="card"><h3>Fields</h3><p class="rule">The label is above the field, 13. Same height as buttons.</p><label class="field"><span>Text</span><input class="inp" value="Example"></label><label class="field"><span>Choice</span><select class="inp"><option>Never</option></select></label></section>
      <section class="card"><h3>Choice<HintDot text="Locked, it looks the same but cannot be changed." /></h3><p><ChoiceBar v-model="view" :options="[['week', 'Week'], ['month', 'Month']]" label="View" /></p><p><ChoiceBar v-model="view" :options="[['week', 'Week'], ['month', 'Month']]" label="Locked" locked /></p></section>
      <section class="card"><h3>Duration</h3><DurationPick v-model="minutes" /></section>
      <section class="card"><h3>On or off</h3><p class="rule">Always a switch, never a checkbox or a button. In windows it is on the left, in the lists of the settings on the right.</p><SwitchRow v-model="on" label="Private" hint="Others only see “Busy”." /><SwitchRow v-model="on" label="Locked" disabled reason="Blocked in the browser" /></section>
      <section class="card"><h3>Several of a group</h3><p class="rule">Tiles, only where more than one can be chosen: kinds of meeting, weekdays.</p><div class="k-pick"><label v-for="[n, i] in [['Video', 'video'], ['Call back', 'call'], ['On site', 'pin']]" :key="n" class="k-toggle"><input type="checkbox" :checked="n === 'Video'"><Icon :name="i" />{{ n }}</label></div><p><span class="pill" tabindex="0" :data-tip="'Home office\nAnna Kern\nBen Roth'">Point at me</span></p></section>

      <h2>5. People, states, empty places</h2>
      <section class="card"><h3>People</h3><p><PersonFace v-for="p in people" :key="p.id" :person="p" /></p><p><PersonFace v-for="p in people" :key="p.id" :person="p" size="sm" /> <PersonFace :person="people[0]" size="lg" /></p></section>
      <section class="card"><h3>Badges</h3><p><span class="pill ok">All good</span> <span class="pill warn">3×</span> <span class="pill bad">Error</span> <span class="badge">5</span> <span class="badge acc">2</span></p></section>
      <button type="button" class="freecard"><Icon name="plus" />Free seat</button>
      <section class="card" style="padding:0;overflow:hidden"><div :style="{ display: 'grid', gridTemplateColumns: `${split}px 1px 1fr`, height: '140px' }"><div style="padding:18px">List</div><SplitLine v-model="split" name="components" :initial="200" :min="120" :rest="100" /><div style="padding:18px">Content</div></div></section>

      <h2>6. Icons</h2>
      <section class="card" style="grid-column:1/-1"><p class="rule">One line, one meaning each. What is selected is also softly filled.</p><div style="display:flex;flex-wrap:wrap;gap:14px"><Icon v-for="(_, n) in ICONS" :key="n" :name="n" :title="n" /></div></section>
    </div>
  </div>
  <AppDialog v-if="dlg" :title="dlg === 'danger' ? 'Really delete?' : 'A dialog'" :confirm="dlg !== 'form'" :danger="dlg === 'danger'" :action="dlg === 'danger' ? 'Delete' : 'Save'" @close="dlg = ''" @act="dlg = ''"><label class="field"><span>Field</span><input class="inp"></label></AppDialog>
</template>

<style scoped>
.g { display: grid; gap: 16px; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); align-items: start; }
.g > h2, .all { grid-column: 1 / -1; } .g > h2 { margin: 24px 0 0; font-size: 18px; } .g > h2:first-child { margin-top: 0; }
.g p.rule { margin: 0 0 12px; color: var(--muted); font-size: 13px; }
.sw-l { display: grid; gap: 10px; } .sw-l > div { display: flex; align-items: center; gap: 12px; } .sw-l i { width: 40px; height: 40px; flex: none; border: 1px solid var(--line); border-radius: 12px; } .sw-l small { display: block; color: var(--muted); font-size: 12px; }
.ty > div { display: flex; align-items: baseline; gap: 16px; padding: 6px 0; } .ty small { margin-left: auto; color: var(--muted); font-size: 12px; white-space: nowrap; }
.sp { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 16px; } .sp > div { display: grid; justify-items: center; gap: 6px; font-size: 12px; color: var(--muted); } .sp i { display: block; height: 32px; background: var(--accent); } .sp u { display: block; width: 72px; height: 56px; border: 1.5px solid var(--ink); }
.dlg { width: 100%; max-width: 440px; max-height: none; animation: none; overflow: visible; } .dlg .dh, .dlg .df { position: static; background: transparent; }
.bad { opacity: .75; } .verdict { display: flex; align-items: center; gap: 6px; margin: 0 0 10px; font-weight: 600; } .verdict.yes { color: var(--ok); } .verdict.no { color: var(--danger); }
.old { position: relative; max-width: 440px; padding: 20px; border: 1px solid var(--line-soft); border-radius: 20px; background: var(--paper); } .old .ib { position: absolute; top: 20px; right: 6px; }
.cal { display: grid; gap: 8px; } .cal .k-ev, .cal .k-task { position: relative; min-height: 52px; } .cal .k-task { align-items: center; }
</style>
