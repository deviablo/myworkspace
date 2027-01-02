<!-- Phone: bottom sheet for one day -->
<script setup lang="ts">
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { longDay } from '../i18n/format'
import { sheet } from './sheet'
import SideBar from './SideBar.vue'
import { cal, newEvent, openMark, type Place, placeOf, PLACES } from './store'

const close = () => { sheet.open = ''; sheet.day = '' }
function off(place: Place) { const day = sheet.day, had = placeOf(day) === place; close(); if (had) openMark(day); else newEvent({ day, off: true, place }) }
function event() { const day = sheet.day; close(); newEvent({ day }) }
</script>

<template>
  <AppDialog v-if="sheet.day" :title="longDay(sheet.day)" @close="close">
    <button type="button" class="btn wide" @click="event"><Icon name="cal" /> {{ t('calendar.event') }}</button>
    <template v-if="cal.presence[sheet.day]?.can.length"><button v-for="k in (['away', 'home'] as Place[])" :key="k" type="button" class="btn wide" @click="off(k)"><Icon :name="PLACES[k].icon" /> {{ t(PLACES[k].name) }}<Icon v-if="placeOf(sheet.day) === k" name="check" /></button></template>
  </AppDialog>
  <AppDialog v-else-if="sheet.open === 'side'" :title="t('calendar.manage')" @close="close"><SideBar /></AppDialog>
</template>
