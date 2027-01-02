<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { toast } from '../api'
import { locale, t } from '../i18n'
import { duration } from '../i18n/format'
import { board } from './board'
import { backlog, change, projectOf, tk } from './store'

const dayOf = (d: string) => new Date(d + 'T12:00').toLocaleDateString(locale(), { day: 'numeric', month: 'long', year: 'numeric' })
const open = ref(false), edit = ref(false), add = ref('')
const close = () => { open.value = false }
onMounted(() => document.addEventListener('click', close)); onUnmounted(() => document.removeEventListener('click', close))
const sum = (id: number | null) => backlog.value.reduce((n, x) => n + (id === null || x.project === id ? x.minutes : 0), 0)
const cur = computed(() => projectOf(board.project))
watch(cur, (p) => { if (!p) board.project = null }, { immediate: true })
const used = (id: number) => tk.sprint.running && tk.team.some((x) => x.project === id && x.inSprint)
const LOTS = 8
const q = ref(''), old = ref(false)
const fits = <T extends { name: string }>(l: T[]) => l.filter((p) => p.name.toLowerCase().includes(q.value.trim().toLowerCase())).sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }))
const active = computed(() => { const l = fits(tk.projects); return edit.value ? l : [...l.filter((p) => sum(p.id)), ...l.filter((p) => !sum(p.id))] })
const stored = computed(() => fits(tk.archive))
const many = computed(() => (edit.value && old.value ? tk.archive : tk.projects).length > LOTS)
watch([open, edit, old], () => { q.value = '' })
watch(edit, () => { old.value = false })
watch(() => tk.archive.length, (n) => { if (!n) old.value = false })
function pick(id: number | null) { board.project = id; close() }
async function drop(id: number) { if (!await change('DELETE', '/projects/' + id)) return; if (board.project === id) board.project = null; toast(t('tasks.archived'), () => { back(id) }) }
const back = (id: number) => change('PATCH', `/projects/${id}`, { restore: true })
async function create() { if (add.value.trim() && await change('POST', '/projects', { name: add.value })) add.value = '' }
</script>

<template>
  <div class="pj-bar">
    <button type="button" class="pj-cur" :aria-expanded="open" @click.stop="open = !open"><i v-if="cur" :style="{ background: cur.color }"></i><span>{{ cur?.name ?? t('tasks.allProjects') }}</span><small>{{ duration(sum(board.project)) }}</small><Icon name="chev" /></button>
    <div v-if="open" class="menu pj-menu" @click.stop>
      <label v-if="many" class="tk-find pj-find"><Icon name="search" /><input v-model="q" class="inp" type="search" :placeholder="t('general.search')" :aria-label="t('general.search')" autocomplete="off"></label>
      <div class="pj-scroll">
      <button v-if="!q" type="button" :class="{ sel: !cur }" @click="pick(null)"><i></i><span>{{ t('tasks.allProjects') }}</span><small>{{ duration(sum(null)) }}</small></button>
      <button v-for="p in active" :key="p.id" type="button" :class="{ sel: p.id === board.project }" @click="pick(p.id)"><i :style="{ background: p.color }"></i><span>{{ p.name }}</span><small>{{ sum(p.id) ? duration(sum(p.id)) : '–' }}</small></button>
      <p v-if="!active.length" class="pj-none">{{ t('general.noHits') }}</p>
      </div>
      <hr><button type="button" @click="edit = true; close()"><Icon name="pen" /><span>{{ t('tasks.manage') }}</span></button>
    </div>
  </div>
  <AppDialog v-if="edit" :title="t(old ? 'tasks.archive' : 'tasks.projects')" :hint="old ? t('tasks.archiveHint') : undefined" @close="old ? (old = false) : (edit = false)">
    <label v-if="many" class="tk-find pj-find"><Icon name="search" /><input v-model="q" class="inp" type="search" :placeholder="t('general.search')" :aria-label="t('general.search')" autocomplete="off"></label>
    <template v-if="!old">
    <div class="pj-scroll"><div v-for="p in active" :key="p.id" class="pj-row">
      <button type="button" class="pj-dot" :title="t('tasks.color')" :aria-label="t('tasks.color')" @click="change('PATCH', '/projects/' + p.id, { color: true })"><i :style="{ background: p.color }"></i></button>
      <input class="inp" :value="p.name" maxlength="60" :aria-label="t('tasks.projectName')" @change="change('PATCH', '/projects/' + p.id, { name: ($event.target as HTMLInputElement).value })">
      <IconButton icon="archive" :title="used(p.id) ? t('tasks.inUse') : t('tasks.toArchive')" :disabled="used(p.id)" @click="drop(p.id)" />
    </div>
    <p v-if="q && !active.length" class="pj-none">{{ t('general.noHits') }}</p></div>
    <form class="pj-row" @submit.prevent="create"><span class="pj-dot"><Icon name="plus" /></span><input v-model="add" class="inp" maxlength="60" :placeholder="t('tasks.newProject')" :aria-label="t('tasks.newProject')"><button type="submit" class="ib" :class="{ ok: add.trim() }" :disabled="!add.trim()" :title="t('general.save')" :aria-label="t('general.save')"><Icon name="check" /></button></form>
    <button v-if="tk.archive.length" type="button" class="pj-open" @click="old = true"><Icon name="archive" /><span>{{ t('tasks.archive') }}</span><small>{{ tk.archive.length }}</small><Icon name="next" /></button>
    </template>
    <div v-else class="pj-scroll">
      <div v-for="p in stored" :key="p.id" class="pj-row old"><span class="pj-dot"><i :style="{ background: p.color }"></i></span><span class="w">{{ p.name }}<small>{{ [p.tasks ? t('tasks.openIn', { n: p.tasks }) : '', t('tasks.goneOn', { day: dayOf(p.until) })].filter(Boolean).join(' · ') }}</small></span><button type="button" class="btn" @click="back(p.id)">{{ t('tasks.restore') }}</button></div>
      <p v-if="!stored.length" class="pj-none">{{ t('general.noHits') }}</p>
    </div>
  </AppDialog>
</template>
