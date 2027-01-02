<script setup lang="ts">
defineProps<{ lang: 'de' | 'en' }>()
</script>

<template>
  <svg v-if="lang === 'de'" class="flag" viewBox="0 0 60 40" preserveAspectRatio="none" aria-hidden="true"><path fill="#000" d="M0 0h60v14H0z" /><path fill="#d00" d="M0 13.33h60v14H0z" /><path fill="#ffce00" d="M0 26.67h60V40H0z" /></svg>
  <svg v-else class="flag" viewBox="0 0 60 30" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
    <clipPath id="flag-gb"><path d="M30 15h30v15zv15H0zH0V0zV0h30z" /></clipPath>
    <path fill="#012169" d="M0 0h60v30H0z" /><path stroke="#fff" stroke-width="6" d="m0 0 60 30m0-30L0 30" /><path stroke="#c8102e" stroke-width="4" clip-path="url(#flag-gb)" d="m0 0 60 30m0-30L0 30" />
    <path stroke="#fff" stroke-width="10" d="M30 0v30M0 15h60" /><path stroke="#c8102e" stroke-width="6" d="M30 0v30M0 15h60" />
  </svg>
</template>
