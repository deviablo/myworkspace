// Dark mode follows the system setting. Runs before the first paint, otherwise the page briefly flashes white in the dark.
(() => {
  const dark = window.matchMedia('(prefers-color-scheme: dark)')
  const apply = () => { if (dark.matches) document.documentElement.setAttribute('data-theme', 'dark'); else document.documentElement.removeAttribute('data-theme') }
  apply()
  dark.addEventListener('change', apply)
})()
