<script setup lang="ts">
import { computed, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import FacePick from './FacePick.vue'
import HintDot from '../components/HintDot.vue'
import SignatureEditor from './SignatureEditor.vue'
import SwitchRow from '../components/SwitchRow.vue'
import ServerFields from '../mail/ServerFields.vue'
import { api, boxStyle, squareJpeg, state, toast } from '../api'
import { t } from '../i18n'
import { emptyServer, type Provider } from '../mail/server'
import type { Box, OwnBox, Person } from './people'

/**
 * url: collection to create in, with box the mailbox itself. who: whose mailbox, owner: their full name.
 * people: shared mailbox, who gets access. boxes: the person's private mailboxes, main mailbox first.
 */
const props = defineProps<{ url: string; box?: Box; who?: string; owner?: string; people?: (Person & { key: string })[]; first?: boolean; boxes?: OwnBox[]; signature?: string }>()
const emit = defineEmits<{ close: []; saved: [number] }>()
const name = ref(props.box?.name ?? (props.first ? t('settings.office') : '')), address = ref(props.box?.address ?? ''), password = ref('')
const server = ref(props.box ? { ...props.box.server } : emptyServer()), provider = ref<Provider | null>(null)
const keys = ref(props.people?.map((p) => p.key) ?? [])
const busy = ref(false), error = ref('')
const mine = computed(() => props.boxes?.find((b) => b.id === props.box?.id))
const signature = ref(mine.value?.signature ?? props.boxes?.[0]?.signature ?? props.signature ?? ''), main = ref(mine.value?.main ?? !props.boxes?.length)
// Without a name the server uses the start of the address
const sender = computed(() => props.people
  ? `${state.me.name} · ${props.box?.displayName || name.value.trim() || address.value.trim().split('@')[0] || '…'}`
  : props.box?.displayName || props.owner || state.me.name)
const ids = (k: 'm' | 'i') => keys.value.filter((x) => x[0] === k).map((x) => Number(x.slice(1)))
const image = ref(''), picker = ref<HTMLInputElement>()
async function pickImage(ev: Event) {
  const el = ev.target as HTMLInputElement, file = el.files?.[0]
  el.value = ''
  if (file) image.value = await squareJpeg(file, 256, true).catch(() => { toast(t('settings.badImage')); return image.value })
}
async function save() {
  if (!address.value || (!props.box && !password.value)) return
  busy.value = true; error.value = ''
  try {
    const r = await api<{ id: number }>(props.box ? 'PATCH' : 'POST', props.box ? `${props.url}/${props.box.id}` : props.url, {
      name: name.value, address: address.value, ...(server.value.imapHost ? server.value : {}), ...(password.value ? { password: password.value } : {}),
      ...(props.boxes ? { signature: signature.value, main: main.value } : {}),
      ...(props.people && !props.box ? { members: ids('m'), invited: ids('i') } : {}),
    })
    let done = t(props.box ? 'general.saved' : 'settings.boxAdded')
    // The mailbox already exists, a failed image must not change that
    if (image.value) await api('POST', `${props.url}/${r.id}/avatar`, { image: image.value }).catch((e: Error) => { done = e.message })
    toast(done); emit('saved', r.id)
  } catch (x) { error.value = (x as Error).message; busy.value = false }
}
</script>

<template>
  <AppDialog wide :title="box ? box.name : who ? t('settings.boxFor', { name: who }) : t('settings.newBox')" :action="t(box ? 'general.save' : 'settings.setUp')" :busy="busy" :disabled="!address || (!box && !password) || !!provider?.refused" @close="emit('close')" @act="save">
    <form @submit.prevent="save">
      <div v-if="error" class="err" role="alert">{{ error }}</div>
      <div v-if="people && !box" class="s-newpic">
        <span class="s-cam"><button type="button" :title="t('settings.changeImage')" :aria-label="t('settings.changeImage')" @click="picker?.click()"><span class="avatar" :style="boxStyle(image ? { data: image } : null)">{{ (name.trim() || address.trim() || '?')[0].toUpperCase() }}</span><i><Icon name="image" /></i></button><input ref="picker" type="file" accept="image/*" hidden @change="pickImage"></span>
        <button v-if="image" type="button" class="s-link" @click="image = ''">{{ t('settings.removeImage') }}</button>
      </div>
      <div class="row2"><div class="field"><span>{{ t('settings.boxLabel') }}<HintDot :text="t(people ? 'settings.senderHint' : 'settings.boxLabelHint', { name: sender })" /></span><input v-model="name" class="inp" maxlength="80" :aria-label="t('settings.boxLabel')" :placeholder="t(people ? 'settings.egShared' : 'settings.egBox')"></div>
        <label class="field"><span>{{ t('settings.address') }}</span><input v-if="!box" v-model="address" class="inp" type="email" autocomplete="off"><span v-else class="inp ro">{{ address }}</span></label></div>
      <label class="field"><span>{{ t('settings.boxPassword') }}</span><input v-model="password" class="inp" type="password" autocomplete="new-password" :placeholder="box ? t('settings.unchanged') : ''"><small v-if="who && !state.single" class="help">{{ t('settings.hidden', { name: who }) }}</small></label>
      <ServerFields v-model="server" v-model:provider="provider" :address="address" :edit="!!box" />
      <template v-if="boxes">
        <div class="field" style="margin-top:16px"><span>{{ t('settings.signature') }}</span><SignatureEditor v-model="signature" /></div>
        <SwitchRow v-if="boxes.length > (box ? 1 : 0)" v-model="main" :label="t('settings.mainBox')" :hint="t('settings.mainBoxHint')" :disabled="mine?.main" :reason="mine?.main ? t('settings.mainBoxFixed') : undefined" />
      </template>
      <div v-if="people && !box" class="field" style="margin:16px 0 0"><span>{{ t('settings.whoMay') }}</span><FacePick v-model="keys" :people="people" /></div>
      <button hidden></button>
    </form>
  </AppDialog>
</template>
