<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PageHead from '../components/PageHead.vue'
import { api, toast } from '../api'
import { onChange } from '../changes'
import { cal } from '../cal/store'
import { t } from '../i18n'
import MailSide from '../mail/MailSide.vue'
import { compose } from '../mail/compose'
import { account, addrLine, colorFor, loadAccounts, loadFolders, mail, selectAccount } from '../mail/store'
import { faceFor, loadPeople } from '../people'
import { spot } from '../search'
import ContactCard from './ContactCard.vue'
import ContactForm from './ContactForm.vue'
import { blank, book, type Contact, roleOf } from './store'

const list = ref<Contact[]>([]), loaded = ref(false), drawer = ref(false)
const cur = ref<Contact | null>(null)
let seq = 0
async function load() {
  const n = ++seq
  try {
    const l = await api<Contact[]>('GET', `/api/contacts?account=${Math.max(0, mail.acct)}`)
    if (n !== seq) return
    list.value = l
    cur.value = l.find((c) => c.id === cur.value?.id) ?? null
    loaded.value = true
  } catch (e) { toast((e as Error).message) }
}
onMounted(async () => {
  loadPeople()
  if (!mail.accounts.length) await loadAccounts().catch(() => {})
  if (mail.acct && !mail.folders.length) loadFolders()
  if (!spot.contact) await load()
  await openPending()
})
async function openPending() {
  const p = spot.contact
  if (!p) return
  spot.contact = null
  const to = p.box ?? (account()?.shared ? mail.accounts.find((a) => !a.shared)?.id : mail.acct)
  if (to && to !== mail.acct) await selectAccount(to)
  await load()
  cur.value = list.value.find((c) => c.id === p.id) ?? null
}
watch(() => spot.contact, openPending)
watch(() => [mail.acct, book.n], ([a], [b]) => { if (a !== b) { cur.value = null; list.value = [] } load() })
const off = onChange('contacts', () => (book.form ? false : void load()))
onUnmounted(off)
const add = () => { book.form = { c: blank(), account: Math.max(0, mail.acct) } }
const write = (c: Contact) => compose({ to: addrLine({ name: c.name, addr: c.address }) })
const acc = computed(() => account())
</script>

<template>
  <PageHead :title="t('general.contacts')" :action="cal.narrow ? t('contacts.new') : undefined" :no-fab="!!cur" @act="add">
    <template v-if="acc" #start><IconButton class="burger" icon="burger" :title="t('mail.foldersAndBoxes')" @click="drawer = true" /></template>
  </PageHead>
  <div class="content mail kbook" :class="{ alone: !acc, detail: cur }">
    <MailSide v-if="acc" :open="drawer" @close="drawer = false" />
    <div class="kcards">
      <div v-for="c in list" :key="c.id" class="kcard" :class="{ on: c.id === cur?.id }">
        <button type="button" class="kmain" :aria-pressed="c.id === cur?.id" @click="cur = c.id === cur?.id ? null : c"><span class="avatar" :style="faceFor(c.address, colorFor(c.name))">{{ c.name[0]?.toUpperCase() }}</span><span class="w"><b>{{ c.name }}</b><small>{{ roleOf(c) || c.address }}</small></span></button>
        <IconButton icon="mail" :title="mail.accounts.length ? t('contacts.writeTo', { name: c.name }) : t('contacts.noBox')" :disabled="!mail.accounts.length" @click="write(c)" />
      </div>
      <button v-if="loaded" type="button" class="freecard" @click="add"><Icon name="plus" />{{ t('contacts.new') }}</button>
    </div>
    <ContactCard v-if="cur" :address="cur.address" :name="cur.name" :account="Math.max(0, mail.acct)" @close="cur = null" />
  </div>
  <ContactForm v-if="book.form" @saved="load().then(() => { cur = list.find((c) => c.id === $event.id) ?? cur })" />
</template>
