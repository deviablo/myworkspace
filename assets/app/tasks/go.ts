import type { Router } from 'vue-router'
import { cal, load } from '../cal/store'
import { openSlot, plan } from '../cal/tasks'
import { tk } from './store'

export async function goTask(router: Router, x: { id: number; team: boolean }) {
  if (x.team) { await router.push({ path: '/tasks', query: { id: x.id } }); return }
  const at = tk.next.find((y) => y.task === x.id)
  if (!at) {
    const own = tk.own.find((y) => y.id === x.id)
    await router.push('/calendar')
    if (own && !own.done) plan.open = { task: own, slot: null, occ: own.occ }
    return
  }
  cal.view = 'week'; cal.anchor = at.day
  await router.push('/calendar'); await load()
  const slot = cal.slots.find((y) => y.task === x.id && y.day === at.day)
  if (slot) openSlot(slot)
}
