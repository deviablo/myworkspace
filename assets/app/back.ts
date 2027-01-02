// Phones stop all timers in the background, so on return the app must not wait for the next tick.

/** Several signals in quick succession count once. Returns the unsubscribe function. */
export function onBack(fn: () => void): () => void {
  let last = 0
  const go = () => {
    if (document.visibilityState !== 'visible' || Date.now() - last < 2000) return
    last = Date.now()
    fn()
  }
  document.addEventListener('visibilitychange', go)
  // Safari sometimes brings an app back with this event only
  window.addEventListener('pageshow', go)
  // On a computer the focus changes all the time, e.g. from a mail back to the list
  if (window.matchMedia('(pointer: coarse)').matches) window.addEventListener('focus', go)
  return () => { document.removeEventListener('visibilitychange', go); window.removeEventListener('pageshow', go); window.removeEventListener('focus', go) }
}
