<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppHeader from '@/shared/ui/navigation/AppHeader.vue';
import AppSkipLink from '@/shared/ui/navigation/AppSkipLink.vue';
import AppAuthFrame from '@/shared/ui/surfaces/AppAuthFrame.vue';
import AppBrandLink from './AppBrandLink.vue';
import AppShellPreferences from './AppShellPreferences.vue';
withDefaults(defineProps<{ framed?: boolean }>(), { framed: true });
</script>

<template>
  <div
    class="public-layout"
    :class="{ 'public-layout--wide': !framed }"
  >
    <AppSkipLink target="public-main" />
    <AppHeader :sticky="framed ? false : 'desktop'">
      <template #leading><AppBrandLink :show-name="!framed" /></template>
      <template #actions>
        <AppShellPreferences />
        <AppButton
          v-if="!framed"
          variant="secondary"
          :to="{ name: 'login' }"
        >
          {{ $t('nav.login') }}
        </AppButton>
      </template>
    </AppHeader>

    <main
      id="public-main"
      class="public-layout__main"
      :class="{ 'public-layout__main--framed': framed }"
      tabindex="-1"
      data-route-focus
    >
      <AppAuthFrame v-if="framed">
        <slot>
          <RouterView v-slot="{ Component, route }">
            <component
              :is="Component"
              :key="route.name"
            />
          </RouterView>
        </slot>
      </AppAuthFrame>
      <RouterView v-else />
    </main>
  </div>
</template>

<style scoped>
.public-layout {
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  background: var(--bg);
  transition: var(--theme-transition);
}

.public-layout--wide {
  --app-header-content-width: calc(var(--page-width-standard) + 2 * var(--app-shell-gutter));
}

.public-layout__main {
  flex: 1 0 auto;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  padding-inline: var(--app-shell-gutter);
}
.public-layout__main--framed {
  padding-block: var(--space-24);
}

.public-layout__main:focus {
  outline: none;
}

@media (min-width: 768px) {
  .public-layout__main--framed {
    padding-block: var(--space-48);
  }
}
</style>
