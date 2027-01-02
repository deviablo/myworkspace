<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import BoxDialog from '../settings/BoxDialog.vue'
import BoxPanel from '../settings/BoxPanel.vue'
import Icon from '../components/Icon.vue'
import { api, boxStyle } from '../api'
import { t } from '../i18n'
import { everyone, type Person, type SharedBox, type Workspace } from '../settings/people'
import { leavePage, ui } from '../settings/ui'

const route = useRoute(), router = useRouter()
const boxes = ref<SharedBox[] | null>(null), people = ref<(Person & { key: string })[]>([])
let turn = 0
async function load() { const mine = ++turn; const [b, w] = await Promise.all([api<SharedBox[]>('GET', '/api/admin/shared'), api<Workspace>('GET', '/api/admin/workspace')]); if (mine !== turn) return; people.value = everyone(w); boxes.value = b }
const sel = computed(() => boxes.value?.find((b) => String(b.id) === route.query.open))
const show = (id?: number) => (id && !route.query.open ? router.push : router.replace)({ query: id ? { open: id } : {} })
const adding = ref(false)
const add = () => { adding.value = true }
onMounted(load)
watchEffect(() => { ui.panel = !!sel.value; if (boxes.value && route.query.open && !sel.value) show() })
onUnmounted(leavePage)
async function added(id: number) { adding.value = false; await load(); show(id) }
</script>

<template>
  <div class="page s-page">
    <div v-if="boxes" class="s-5 s-team">
      <button v-for="b in boxes" :key="b.id" type="button" class="s-card s-box" :class="{ on: b.id === sel?.id }" @click="show(b.id)">
        <span class="avatar" :style="boxStyle(b)">{{ b.name[0] }}</span><b>{{ b.name }}</b><small :class="{ bad: b.error }" :title="b.address"><template v-if="b.error">{{ t('settings.loginFailed') }}</template><template v-else>{{ b.address.split('@')[0] }}<span>@{{ b.address.split('@')[1] }}</span></template></small>
      </button>
      <button type="button" class="freecard s-new" @click="add"><Icon name="plus" /><span>{{ t('settings.newBox') }}<small>{{ t('settings.boxForTeam') }}</small></span></button>
    </div>
  </div>
  <BoxPanel v-if="sel" :key="sel.id" :box="sel" :people="people" :changed="load" @close="show()" />
  <BoxDialog v-if="adding" url="/api/admin/shared" :people="people" @close="adding = false" @saved="added" />
</template>
