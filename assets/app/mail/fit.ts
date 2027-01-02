// Fits wide mails to narrow screens. Newsletters are usually built for 600 pixels, and the server removes their own phone rules
// along with all foreign styles. Fixed widths are made flexible first; if that is not enough, the mail is scaled down.
const NARROW = 500, BIGGEST = 28, SMALLEST = 0.5
/** No honest mail has more elements. Beyond this it is only scaled, otherwise a mail could freeze the window */
const MOST = 5000

export function fitter(doc: Document) {
  const body = doc.body, root = doc.documentElement
  let width = 0
  /** Original values, restored when the width changes, e.g. on rotation */
  const before = new Map<HTMLElement, { style: string | null; width: string | null }>()
  const touch = (el: HTMLElement) => { if (!before.has(el)) before.set(el, { style: el.getAttribute('style'), width: el.getAttribute('width') }) }
  const put = (el: HTMLElement, name: string, v: string | null) => { if (v === null) el.removeAttribute(name); else el.setAttribute(name, v) }
  const over = () => body.scrollWidth > body.clientWidth + 1
  function reset() {
    before.forEach((x, el) => { put(el, 'style', x.style); put(el, 'width', x.width) })
    before.clear()
    body.style.zoom = ''
    root.style.overflowX = body.style.overflowX = ''
  }
  const many = body.getElementsByTagName('*').length > MOST
  /** Measure everything first, then change: alternating would force a layout for every element */
  const pick = (which: (el: HTMLElement) => boolean) => (many ? [] : [...body.querySelectorAll<HTMLElement>('*')].filter((el) => !!el.style && which(el)))

  return () => {
    const w = root.clientWidth
    if (!w) return
    if (w !== width) {
      reset()
      width = w
      if (w < NARROW) for (const el of pick((x) => !!parseFloat(x.style.fontSize) && parseFloat(getComputedStyle(x).fontSize) > BIGGEST)) {
        touch(el)
        el.style.setProperty('font-size', BIGGEST + 'px', 'important')
        el.style.setProperty('line-height', '1.25', 'important')
      }
    }
    if (!over()) return
    body.style.zoom = ''
    for (const el of pick((x) => (x.hasAttribute('width') || !!x.style.width || !!x.style.minWidth) && x.offsetWidth > w)) {
      touch(el)
      el.removeAttribute('width')
      el.style.setProperty('width', /^T[DH]$/.test(el.tagName) ? 'auto' : '100%', 'important')
      el.style.setProperty('min-width', '0', 'important')
      el.style.setProperty('max-width', '100%', 'important')
      if (el.tagName === 'IMG') el.style.setProperty('height', 'auto', 'important')
    }
    if (!over()) return
    body.style.zoom = String(Math.max(SMALLEST, w / body.scrollWidth))
    if (over()) root.style.overflowX = body.style.overflowX = 'auto'
  }
}
