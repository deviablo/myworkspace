<!-- Circles below the date: holiday, birthdays, all-day entries, absences -->
<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { avStyle } from '../api'
import { spot } from '../search'
import { marks } from './store'

const props = defineProps<{ day: string }>()
const router = useRouter()
const list = computed(() => marks(props.day))
function contact(id: number) { spot.contact = { id, box: null }; router.push('/mail/contacts') }
</script>

<template>
  <div class="k-marks" :class="{ tight: list.length > 3, full: list.length > 4 }">
    <component :is="m.contact ? 'button' : 'span'" v-for="m in list" :key="m.key" :type="m.contact ? 'button' : undefined" class="k-mark" :class="[m.kind, { person: m.person }]" :tabindex="m.count ? 0 : undefined" :role="m.contact ? undefined : 'img'"
      :data-tip="m.tip" :aria-label="m.tip.replaceAll('\n', ', ')" @pointerdown.stop @click.stop="m.contact && contact(m.contact)">
      <i :style="m.person ? avStyle(m.person) : { background: m.color }"><template v-if="m.count">{{ m.count }}</template><template v-else-if="m.person">{{ m.person.name[0] }}</template><Icon v-else :name="m.icon" /></i>
      <em v-if="m.person || m.count"><Icon :name="m.icon" /></em>
    </component>
  </div>
</template>
