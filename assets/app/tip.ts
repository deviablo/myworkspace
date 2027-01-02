import { phoneScreen } from './screen'
const EDGE = 12, GAP = 8

/** Where a tooltip fits completely: above its target (or below it with `under`), otherwise on the other side, never beyond the screen or behind the phone's navigation */
export function placeTip(box: HTMLElement, at: { left: number; right: number; top: number; bottom: number }, under = false) {
  const w = box.offsetWidth, h = box.offsetHeight
  const app = document.querySelector('.app'), nav = phoneScreen.matches ? document.querySelector('.rail')?.getBoundingClientRect() : undefined
  const top = GAP + (app ? parseFloat(getComputedStyle(app).paddingTop) || 0 : 0)
  const bottom = (nav?.height ? nav.top : innerHeight) - GAP
  const above = at.top - GAP - h, below = at.bottom + GAP
  const y = above >= top && !(under && below + h <= bottom) ? above : below + h <= bottom ? below : at.top - top > bottom - at.bottom ? above : below
  box.style.left = `${Math.max(EDGE, Math.min(innerWidth - w - EDGE, (at.left + at.right - w) / 2))}px`
  box.style.top = `${Math.max(top, Math.min(bottom - h, y))}px`
}
