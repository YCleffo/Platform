<script setup lang="ts">
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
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
      <div class="auth-layout__card">
        <RouterView v-slot="{ Component, route }">
          <component
            :is="Component"
            :key="route.name"
          />
        </RouterView>
      </div>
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
  flex: 1;
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding: var(--space-24) var(--pad-page-mobile-horizontal);
}

.auth-layout__main:focus {
  outline: none;
}

.auth-layout__card {
  width: 100%;
  max-width: 420px;
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-l);
  box-shadow: var(--shadow-card);
  padding: var(--space-24);
  transition: var(--theme-transition);
}

@media (min-width: 768px) {
  .auth-layout__main {
    align-items: center;
    padding: var(--space-48) var(--pad-page-desktop);
  }
}
</style>
