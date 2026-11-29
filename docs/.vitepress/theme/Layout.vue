<script setup lang="ts">
import { useData, withBase } from 'vitepress'
import DefaultTheme from 'vitepress/theme'

const { theme } = useData()
</script>

<template>
  <DefaultTheme.Layout>
    <template #nav-bar-content-after>
      <a v-if="theme.privateDocumentation" class="sign-out" :href="withBase('/logout')" target="_self">Sign out</a>
    </template>
  </DefaultTheme.Layout>
</template>

<style scoped>
.sign-out {
  margin-inline: 0.75rem;
  font-size: 0.875rem;
  font-weight: 500;
}
.sign-out:hover { color: var(--vp-c-brand-1); }
</style>
