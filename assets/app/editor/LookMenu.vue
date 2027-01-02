<!-- sizes: size as well; own: also a custom colour -->
<script setup lang="ts">
import { computed } from 'vue'
import type { Editor } from '@tiptap/core'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { COLORS, lookOf, setLook, SIZES } from './look'

const props = defineProps<{ editor: Editor; sizes?: boolean; own?: boolean }>()
const tone = computed(() => lookOf(props.editor, 'tone')), scale = computed(() => lookOf(props.editor, 'scale'))
</script>

<template>
  <div class="lkm" role="group" :aria-label="t(sizes ? 'notes.look' : 'notes.color')">
    <div v-if="sizes" class="lks"><button v-for="[v, name] in SIZES" :key="v" type="button" :class="['lk-' + (v || 'normal'), { on: scale === v }]" :aria-pressed="scale === v" @click="setLook(editor, 'scale', v)">{{ t(name) }}</button></div>
    <div class="lkc">
      <button v-for="[v, name] in COLORS" :key="v" type="button" :data-color="v || undefined" :class="{ on: tone === v }" :title="t(name)" :aria-label="t(name)" :aria-pressed="tone === v" @click="setLook(editor, 'tone', v)"><Icon v-if="tone === v" name="check" /></button>
      <label v-if="own" class="lko" :class="{ on: tone[0] === '#' }" :title="t('notes.colorOwn')"><input type="color" :value="tone[0] === '#' ? tone : '#1f4e8c'" :aria-label="t('notes.colorOwn')" @change="setLook(editor, 'tone', ($event.target as HTMLInputElement).value.toLowerCase())"></label>
    </div>
  </div>
</template>
