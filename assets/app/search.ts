import { reactive } from 'vue'

export const spot = reactive({ open: false, contact: null as null | { id: number; box: number | null } })
