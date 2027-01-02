<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import HintDot from '../components/HintDot.vue'
import { api, state, toast } from '../api'
import { t } from '../i18n'
import { monthShort } from '../i18n/format'
import { mail } from '../mail/store'
import { book, type Contact, removeContact } from './store'

const emit = defineEmits<{ saved: [Contact] }>()
const { c, account } = book.form!
const f = reactive({ ...c })
const [y, m, d] = c.birthday.length > 5 ? c.birthday.split('-') : ['', ...(c.birthday ? c.birthday.split('-') : ['', ''])]
const b = reactive({ day: d, month: m, year: y })
const busy = ref(false), error = ref('')
const box = computed(() => mail.accounts.find((a) => a.id === account && a.shared))
const two = (n: number) => String(n).padStart(2, '0')
const close = () => { book.form = null }
async function save() {
  if (busy.value || !f.name.trim() || !f.address.trim()) return
  if ((b.day || b.month || b.year) && !(b.day && b.month)) { error.value = t('contacts.halfBirthday'); return }
  busy.value = true; error.value = ''
  const { id, ...body } = f
  const birthday = b.day && b.month ? `${b.year ? b.year + '-' : ''}${b.month}-${b.day}` : ''
  try {
    const r = await api<Contact>(id ? 'PATCH' : 'POST', '/api/contacts' + (id ? '/' + id : ''), { ...body, birthday, ...(id ? {} : { account }) })
    toast(t(id ? 'general.saved' : 'contacts.added')); book.n++; close(); emit('saved', r)
  } catch (e) { error.value = (e as Error).message } finally { busy.value = false }
}
async function cancel() {
  if (f.id) { try { await removeContact({ id: f.id }) } catch (e) { error.value = (e as Error).message; return } }
  close()
}
</script>

<template>
  <AppDialog :title="t(f.id ? 'contacts.contact' : 'contacts.new')" :action="t('general.save')" :cancel="t('general.delete')" :confirm="!!f.id" closable :busy="busy" :disabled="!f.name.trim() || !f.address.trim()" @close="close" @cancel="cancel" @act="save">
    <form class="k-form" @submit.prevent="save">
      <div v-if="error" class="err">{{ error }}</div>
      <label class="field"><span>{{ t('contacts.name') }}<HintDot v-if="!state.single" :text="box ? t('contacts.whoSees', { box: box.name }) : t('contacts.onlyYou')" /></span><input v-model="f.name" class="inp" maxlength="120" autocomplete="off" autofocus></label>
      <label class="field"><span>{{ t('contacts.email') }}</span><input v-model="f.address" class="inp" type="email" maxlength="200" autocomplete="off"></label>
      <div class="k-two">
        <label class="field"><span>{{ t('contacts.position') }}</span><input v-model="f.position" class="inp" maxlength="80" autocomplete="off"></label>
        <label class="field"><span>{{ t('contacts.company') }}</span><input v-model="f.company" class="inp" maxlength="120" autocomplete="off"></label>
        <label class="field"><span>{{ t('contacts.phone') }}</span><input v-model="f.phone" class="inp" inputmode="tel" maxlength="40" autocomplete="off"></label>
        <div class="field" role="group" :aria-label="t('contacts.birthday')"><span>{{ t('contacts.birthday') }}</span><div class="k-bday">
          <select v-model="b.day" class="inp" :aria-label="t('contacts.noDay')"><option value="">–</option><option v-for="n in 31" :key="n" :value="two(n)">{{ n }}</option></select>
          <select v-model="b.month" class="inp" :aria-label="t('contacts.noMonth')"><option value="">–</option><option v-for="n in 12" :key="n" :value="two(n)">{{ monthShort(`2000-${two(n)}-01`) }}</option></select>
          <input v-model="b.year" class="inp" inputmode="numeric" maxlength="4" pattern="[0-9]{4}" :placeholder="t('contacts.year')" :aria-label="t('contacts.year')">
        </div></div>
      </div>
      <label class="field"><span>{{ t('contacts.street') }}</span><input v-model="f.street" class="inp" maxlength="120" autocomplete="off"></label>
      <div class="k-zip">
        <label class="field"><span>{{ t('contacts.zip') }}</span><input v-model="f.zip" class="inp" maxlength="10" autocomplete="off"></label>
        <label class="field"><span>{{ t('contacts.city') }}</span><input v-model="f.city" class="inp" maxlength="80" autocomplete="off"></label>
      </div>
      <label class="field" style="margin-bottom:0"><span>{{ t('contacts.note') }}</span><textarea v-model="f.note" class="inp" rows="2" maxlength="4000"></textarea></label>
      <button type="submit" hidden></button>
    </form>
  </AppDialog>
</template>
