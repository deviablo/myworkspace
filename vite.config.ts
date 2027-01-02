import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// A phone held sideways is wider than 760 px but still a phone. assets/app/screen.ts says the same for the code.
const PHONE = '(max-width: 760px), (pointer: coarse) and (max-height: 480px)'
const WIDE = ['(min-width: 761px) and (min-height: 481px)', '(min-width: 761px) and (pointer: fine)']
const screens = {
  postcssPlugin: 'screens',
  AtRule: { media: (r: { params: string }) => {
    if (r.params === '(--phone)') r.params = PHONE
    else if (r.params.includes('(--wide)')) r.params = WIDE.map((w) => r.params.replace('(--wide)', w)).join(', ')
  } },
}

// The web space only has finished files in public/build
export default defineConfig({
  plugins: [vue()],
  css: { postcss: { plugins: [screens] } },
  base: '/build/',
  // Page /components for development; bin/build-release.sh leaves it out
  define: { __COMPONENTS__: JSON.stringify(!process.env.RELEASE) },
  // public/ is already the domain's root folder and is not copied to build
  publicDir: false,
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: true,
    assetsInlineLimit: 0,
    rollupOptions: {
      input: {
        app: 'assets/app/main.ts',
        auth: 'assets/auth.ts',
      },
    },
  },
})
