/** Tab stays within an open window, so that Esc always reaches it and nothing behind it is triggered */
export function keepTab(box: HTMLElement, e: KeyboardEvent) {
  const l = [...box.querySelectorAll<HTMLElement>('a[href], button, input, select, textarea, [tabindex="0"], [contenteditable=true]')].filter((x) => !(x as HTMLButtonElement).disabled && x.tabIndex >= 0 && x.offsetParent)
  const a = document.activeElement, first = l[0], last = l[l.length - 1]
  if (!first) { e.preventDefault(); return }
  if (e.shiftKey && (a === first || a === box)) { e.preventDefault(); last.focus() } else if (!e.shiftKey && a === last) { e.preventDefault(); first.focus() }
}
