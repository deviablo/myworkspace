<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, pref, state, toast } from '../api'
import { t } from '../i18n'
import { account, accFace, act, folderOf, leave, loadList, mail, ORDER, selectAccount, special, SPECIAL } from './store'

defineProps<{ open: boolean }>()
const emit = defineEmits<{ close: [] }>()
const route = useRoute(), router = useRouter()
const inBook = computed(() => route.path === '/mail/contacts')
const acc = computed(() => account())
const acctMenu = ref(false), fmenu = ref<string | null>(null)
const ownOpen = ref(pref.get('ws.mail.own') !== '0')
watch(ownOpen, (v) => pref.set('ws.mail.own', v ? '1' : '0'))
const sysFolders = computed(() => ORDER.map((r) => mail.folders.find((f) => f.special === r)).filter(Boolean) as typeof mail.folders)
const ownFolders = computed(() => mail.folders.filter((f) => !f.special).sort((a, b) => a.path.localeCompare(b.path)))
const depth = (p: string) => { let d = 0, x = folderOf(p); while (x?.parent && folderOf(x.parent) && !folderOf(x.parent)!.special) { d++; x = folderOf(x.parent) } return d }
const others = computed(() => mail.accounts.some((a) => a.id !== mail.acct && a.unread))
const anyErr = computed(() => mail.accounts.some((a) => a.error))
const isOn = (path: string) => !inBook.value && !mail.q && mail.folder === path

function closeMenus() { acctMenu.value = false; fmenu.value = null }
const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') closeMenus() }
onMounted(() => { document.addEventListener('click', closeMenus); document.addEventListener('keydown', esc) })
onUnmounted(() => { document.removeEventListener('click', closeMenus); document.removeEventListener('keydown', esc) })

async function pickFolder(path: string) {
  closeMenus(); emit('close')
  const same = mail.folder === path && !mail.q && !mail.done
  mail.done = false
  mail.folder = path; mail.q = ''
  if (inBook.value) router.push('/mail')
  if (same) return
  leave()
  await loadList()
}
async function pickAccount(id: number) { closeMenus(); emit('close'); await selectAccount(id) }

const dropOn = ref<string | null>(null)
async function drop(path: string) {
  const list = mail.drag
  mail.drag = null; dropOn.value = null
  if (!list || (path === mail.folder && !mail.q)) return
  try { await act(path === special('tr') ? 'trash' : path === special('ar') ? 'archive' : 'move', list, path) } catch (e) { toast((e as Error).message) }
}

const dlg = ref<null | 'new' | 'delete'>(null), busy = ref(false)
const fresh = ref({ name: '', parent: '' }), gone = ref('')
const renaming = ref<string | null>(null), renameVal = ref('')
const change = async (body: Record<string, string>) => { mail.folders = await api('POST', `/api/mail/${mail.acct}/folders`, body) }
function startNew(parent = '') { closeMenus(); fresh.value = { name: '', parent }; dlg.value = 'new' }
async function createOk() {
  const n = fresh.value.name.trim(); if (!n) return
  try { await change({ action: 'create', path: fresh.value.parent, name: n }); dlg.value = null; ownOpen.value = true; toast(t('mail.folderMade', { name: n })) } catch (e) { toast((e as Error).message) }
}
async function startRename(path: string) { closeMenus(); renaming.value = path; renameVal.value = folderOf(path)?.name ?? ''; await nextTick(); (document.getElementById('renameInp') as HTMLInputElement | null)?.select() }
async function finishRename(save: boolean) {
  const path = renaming.value, f = path ? folderOf(path) : null, n = renameVal.value.trim()
  renaming.value = null
  if (!save || !path || !f || !n || n === f.name) return
  // The server builds the new path; umlauts are encoded in it
  try { const was = mail.folders.map((x) => x.path); await change({ action: 'rename', path, name: n }); if (mail.folder === path) await pickFolder(mail.folders.find((x) => x.name === n && !was.includes(x.path))?.path ?? 'INBOX'); toast(t('mail.folderRenamed')) } catch (e) { toast((e as Error).message) }
}
const goneInfo = computed(() => { const f = folderOf(gone.value), subs = mail.folders.filter((x) => x.path !== gone.value && (x.path.startsWith(gone.value + '/') || x.path.startsWith(gone.value + '.'))); return { f, subs: subs.length, n: [f, ...subs].reduce((a, x) => a + (x?.total ?? 0), 0) } })
async function deleteOk() {
  busy.value = true
  try { await change({ action: 'delete', path: gone.value }); if (!folderOf(mail.folder)) await pickFolder('INBOX'); toast(t('mail.folderGone')) } catch (e) { toast((e as Error).message) } finally { busy.value = false; dlg.value = null }
}
</script>

<template>
  <div v-if="open" class="drawerscrim" @click="emit('close')"></div>
  <div class="side mailside" :class="{ open }">
    <div class="folders">
      <button v-for="f in sysFolders" :key="f.path" type="button" class="frow" :class="{ on: isOn(f.path), drop: dropOn === f.path }" :aria-current="isOn(f.path) || undefined" @click="pickFolder(f.path)"
        @dragover.prevent="mail.drag && f.special !== 'dr' && f.special !== 'se' && (dropOn = f.path)" @dragleave="dropOn = null" @drop.prevent="drop(f.path)">
        <Icon :name="SPECIAL[f.special][1]" /><span class="n">{{ t(SPECIAL[f.special][0]) }}</span>
        <span v-if="f.special === 'in' && f.unread" class="badge acc">{{ f.unread }}</span>
        <span v-else-if="f.special === 'dr' && f.total" class="badge">{{ f.total }}</span>
      </button>
      <RouterLink to="/mail/contacts" class="frow" :class="{ on: inBook }" @click="emit('close')"><Icon name="book" /><span class="n">{{ t('general.contacts') }}</span></RouterLink>
      <div class="fhead"><button type="button" class="fh" :aria-expanded="ownOpen" @click.stop="ownOpen = !ownOpen"><Icon :name="ownOpen ? 'chev' : 'next'" /> {{ t('mail.ownFolders') }}</button><IconButton v-if="acc?.manage" icon="plus" :title="t('mail.newFolder')" class="sm" @click.stop="startNew()" /></div>
      <template v-if="ownOpen">
        <template v-for="f in ownFolders" :key="f.path">
          <div v-if="renaming === f.path" class="frow edit" :style="{ paddingLeft: 10 + depth(f.path) * 22 + 'px' }"><Icon name="move" /><input id="renameInp" v-model="renameVal" class="inp rn" @keydown.enter="finishRename(true)" @keydown.esc="finishRename(false)" @blur="finishRename(true)" @click.stop /></div>
          <div v-else class="frow" :class="{ on: isOn(f.path), hasmenu: fmenu === f.path, drop: dropOn === f.path }" :style="{ paddingLeft: 10 + depth(f.path) * 22 + 'px' }" role="button" tabindex="0" @click="pickFolder(f.path)" @keydown.enter.self="pickFolder(f.path)"
            @dragover.prevent="mail.drag && (dropOn = f.path)" @dragleave="dropOn = null" @drop.prevent="drop(f.path)">
            <Icon name="move" /><span class="n">{{ f.name }}</span><span v-if="f.unread" class="badge">{{ f.unread }}</span>
            <IconButton v-if="acc?.manage" icon="dots" :title="t('mail.editFolder')" class="sm fmore" @click.stop="fmenu = fmenu === f.path ? null : f.path" />
            <div v-if="fmenu === f.path" class="menu" style="right:0;top:calc(100% + 2px);min-width:200px" @click.stop>
              <button type="button" @click="startRename(f.path)"><Icon name="pen" /> {{ t('mail.rename') }}</button>
              <button v-if="depth(f.path) === 0" type="button" @click="startNew(f.path)"><Icon name="plus" /> {{ t('mail.subfolder') }}</button>
              <hr><button type="button" class="danger" @click="closeMenus(); gone = f.path; dlg = 'delete'"><Icon name="trash" /> {{ t('general.delete') }}</button>
            </div>
          </div>
        </template>
      </template>
    </div>
    <div v-if="acc" class="switchwrap">
      <button type="button" class="switcher" :title="t('mail.switchBox')" :aria-expanded="acctMenu" @click.stop="acctMenu = !acctMenu">
        <span class="avatar" :style="accFace(acc)">{{ acc.name[0] }}<i v-if="anyErr" class="swdot err"></i><i v-else-if="others" class="swdot" :title="t('mail.otherNew')"></i></span>
        <span class="a"><b>{{ acc.name }} <span v-if="acc.shared" class="lockic" :title="t('mail.sharedBox')"><Icon name="people" /></span></b><small>{{ acc.address }}</small></span>
        <Icon name="up" />
      </button>
      <div v-if="acctMenu" class="menu" style="left:0;right:0;bottom:calc(100% + 6px)" @click.stop>
        <template v-for="(a, i) in mail.accounts" :key="a.id">
          <template v-if="a.shared && !mail.accounts[i - 1]?.shared"><hr v-if="i > 0"><div class="msh">{{ t('mail.sharedBoxes') }}</div></template>
          <button type="button" @click="pickAccount(a.id)"><span class="avatar sm" :style="accFace(a)">{{ a.name[0] }}</span><span style="flex:1;min-width:0"><b>{{ a.name }}</b> <span v-if="a.shared" class="lockic"><Icon name="people" /></span><br><span class="small" :class="a.error ? 'errtxt' : 'muted'">{{ a.error ? t('mail.loginFailed') : a.address }}</span></span><Icon v-if="a.id === mail.acct" name="check" /><span v-if="a.unread" class="badge acc">{{ a.unread }}</span></button>
        </template>
        <template v-if="state.me.role === 'admin'"><hr><button type="button" @click="acctMenu = false; router.push(state.single ? '/settings/mail' : mail.accounts.find((a) => a.id === mail.acct)?.shared ? `/settings/mailboxes?open=${mail.acct}` : `/settings/team?open=m${state.me.id}`)"><Icon name="gear" /> {{ t('mail.manageBoxes') }}</button></template>
      </div>
    </div>
  </div>

  <AppDialog v-if="dlg === 'new'" :title="t('mail.newFolder')" :action="t('mail.create')" :disabled="!fresh.name.trim()" @close="dlg = null" @act="createOk">
    <label class="field"><span>{{ t('mail.folderName') }}</span><input v-model="fresh.name" class="inp" autofocus @keydown.enter="createOk" /></label>
    <label class="field"><span>{{ t('mail.storeIn') }}</span><select v-model="fresh.parent" class="inp"><option value="">{{ t('mail.ownFolders') }}</option><option v-for="f in ownFolders.filter((x) => depth(x.path) === 0)" :key="f.path" :value="f.path">{{ f.name }}</option></select></label>
  </AppDialog>
  <AppDialog v-if="dlg === 'delete' && goneInfo.f" :title="t('mail.delFolder', { name: goneInfo.f.name })" confirm danger :action="t('general.delete')" :busy="busy" @close="dlg = null" @act="deleteOk">
    <p style="margin-top:0">{{ goneInfo.subs ? t('mail.delFolderSubs', { n: goneInfo.subs }) : t('mail.delFolderText') }}</p>
    <p class="small muted" style="margin:0">{{ goneInfo.n ? t('mail.delFolderMails', { n: goneInfo.n }) : t('mail.delFolderEmpty') }}</p>
  </AppDialog>
</template>
