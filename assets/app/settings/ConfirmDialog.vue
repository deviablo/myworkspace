<script setup lang="ts">
import { ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, confirm } from '../api'
import { t } from '../i18n'
import { getPasskey, passkeysSupported } from '../webauthn'

const code = ref(''), error = ref(''), busy = ref(false)
const ask = confirm.ask!, key = !!ask.passkey && passkeysSupported()
async function send(body: object) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await api('POST', '/api/account/confirm', body); ask.answer(true) } catch (e) { error.value = (e as Error).message; code.value = '' } finally { busy.value = false }
}
async function passkey() { try { await send({ passkey: await getPasskey(ask.passkey) }) } catch { /* cancelled: try again or use a code */ } }
const typed = () => { if (code.value.replace(/\D/g, '').length === 6) send({ code: code.value }) }
</script>
<template>
  <AppDialog :title="t('settings.areYou')" :action="ask.code ? t('settings.confirmMe') : undefined" :disabled="code.replace(/\D/g, '').length !== 6" :busy="busy" @close="ask.answer(false)" @act="send({ code })">
    <button v-if="key" type="button" class="btn sug y-wide" :disabled="busy" @click="passkey"><Icon name="key" /> {{ t('settings.usePasskey') }}</button>
    <template v-if="ask.code"><p class="y-note">{{ t('settings.areYouCode') }}</p>
      <form @submit.prevent="send({ code })"><input v-model="code" class="inp y-code" inputmode="numeric" maxlength="7" autocomplete="one-time-code" placeholder="000000" :aria-label="t('settings.code')" @input="typed"></form></template>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
  </AppDialog>
</template>
