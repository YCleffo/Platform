<script setup lang="ts">
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
import AppAuthFrame from '@/shared/ui/surfaces/AppAuthFrame.vue';
import AppBrandLink from './AppBrandLink.vue';
import AppShellPreferences from './AppShellPreferences.vue';
</script>

<template>
  <div class="auth-layout">
    <AppSkipLink target="auth-main" />
    <AppHeader :sticky="false">
      <template #leading><AppBrandLink /></template>
      <template #actions><AppShellPreferences class="auth-layout__actions" /></template>
    </AppHeader>

    <main
      id="auth-main"
      class="auth-layout__main"
      tabindex="-1"
      data-route-focus
    >
      <AppAuthFrame class="auth-layout__frame">
        <slot>
          <RouterView v-slot="{ Component, route }">
            <component
              :is="Component"
              :key="route.name"
            />
          </RouterView>
        </slot>
      </AppAuthFrame>
    </main>
  </div>
</template>

<style scoped>
.auth-layout {
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  background: var(--bg);
  transition: var(--theme-transition);
}

.auth-layout__main {
  flex: 1 0 auto;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  padding: var(--space-24) var(--app-shell-gutter);
}

.auth-layout__main:focus {
  outline: none;
}

@media (min-width: 768px) {
  .auth-layout__main {
    padding-block: var(--space-48);
  }
}
</style>
