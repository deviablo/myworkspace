<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { shortDate, shortDay } from '../i18n/format'
import { showEvent } from '../cal/store'
import { compose } from '../mail/compose'
import { addrLine, colorFor, mail, openHit, type Thread } from '../mail/store'
import { faceFor } from '../people'
import { birthdayText, blank, book, type Contact, roleOf } from './store'

/** account: the mailbox being viewed; it determines the address book */
const props = defineProps<{ address: string; name: string; account: number }>()
const emit = defineEmits<{ close: [] }>()
const router = useRouter()
const c = ref<Contact | null>(null)
interface Ev { id: number; day: string; title: string; start: number; past?: boolean }
const hist = ref<null | { mails: (Thread & { acct: number; folder: string })[]; events: Ev[] }>(null)
let seq = 0
async function load() {
  c.value = (await api<{ contact: Contact | null }>('GET', `/api/contacts/find?account=${props.account}&address=${encodeURIComponent(props.address)}`).catch(() => ({ contact: null }))).contact
}
watch(() => [props.address, props.account, book.n], load, { immediate: true })
watch(() => props.address, async (a) => {
  const n = ++seq
  hist.value = null
  const h = await api('GET', `/api/contacts/history?address=${encodeURIComponent(a)}`).catch(() => ({ mails: [], events: [] }))
  if (n === seq) hist.value = h
}, { immediate: true })
const name = computed(() => c.value?.name ?? (props.name || props.address))
const edit = () => { book.form = { c: c.value ? { ...c.value } : blank(props.address, props.name), account: props.account } }
function write() { compose({ acct: props.account, to: addrLine({ name: name.value === props.address ? '' : name.value, addr: props.address }) }) }
function openEvent(e: Ev) { showEvent(e.id, e.day); router.push('/calendar') }
async function openMail(m: Thread & { acct: number; folder: string }) { await router.push('/mail'); try { await openHit(m) } catch (e) { toast((e as Error).message) } }
</script>

<template>
  <aside class="kc" :aria-label="t('contacts.contact')">
    <IconButton class="kc-x" icon="x" :title="t('general.close')" @click="emit('close')" />
    <div class="kc-top"><span class="avatar xl" :style="faceFor(address, colorFor(name))">{{ name[0]?.toUpperCase() }}</span><h2>{{ name }}</h2><small v-if="c && roleOf(c)">{{ roleOf(c) }}</small></div>
    <div class="k-two kc-do"><button type="button" class="btn sug" :disabled="!mail.accounts.length" :title="mail.accounts.length ? undefined : t('contacts.noBox')" @click="write"><Icon name="pen" /> {{ t('contacts.write') }}</button><button type="button" class="btn" @click="edit"><Icon v-if="!c" name="plus" /> {{ t(c ? 'general.edit' : 'contacts.add') }}</button></div>
    <p><Icon name="mail" /><span>{{ address }}</span></p>
    <template v-if="c">
      <p v-if="c.phone"><Icon name="call" /><a :href="'tel:' + c.phone.replace(/[^+\d]/g, '')">{{ c.phone }}</a></p>
      <p v-if="c.street || c.zip || c.city"><Icon name="pin" /><span class="pre">{{ [c.street, `${c.zip} ${c.city}`.trim()].filter(Boolean).join('\n') }}</span></p>
      <p v-if="c.birthday"><Icon name="cake" /><span>{{ birthdayText(c.birthday) }}</span></p>
      <p v-if="c.note"><Icon name="text" /><span class="pre">{{ c.note }}</span></p>
    </template>
    <div v-if="!hist" class="kc-wait"><span class="spin"></span>{{ t('contacts.searching') }}</div>
    <template v-else>
      <template v-if="hist.events.length"><h3>{{ t('contacts.events') }}</h3>
        <button v-for="e in hist.events" :key="e.id + e.day" type="button" class="kc-row" :class="{ past: e.past }" @click="openEvent(e)"><Icon name="cal" /><span class="w">{{ e.title }}</span><time>{{ shortDay(e.day) }}</time></button>
      </template>
      <template v-if="hist.mails.length"><h3>{{ t('contacts.mails') }}</h3>
        <button v-for="m in hist.mails" :key="m.acct + m.thread" type="button" class="kc-row" @click="openMail(m)"><Icon name="mail" /><span class="w">{{ m.subject || t('general.noSubject') }}</span><time>{{ shortDate(m.date) }}</time></button>
      </template>
      <div v-if="!hist.events.length && !hist.mails.length" class="kc-wait">{{ t('contacts.nothing') }}</div>
    </template>
  </aside>
</template>
