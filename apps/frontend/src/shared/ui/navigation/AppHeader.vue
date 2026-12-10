<script setup lang="ts">
withDefaults(defineProps<{ sticky?: boolean | 'desktop'; wrapActions?: boolean }>(), {
  sticky: true,
  wrapActions: false,
});
</script>

<template>
  <header
    class="app-header"
    :data-overlay-occluder="sticky ? '' : undefined"
    :class="{
      'app-header--sticky': sticky === true,
      'app-header--sticky-desktop': sticky === 'desktop',
      'app-header--wrap-actions': wrapActions,
    }"
  >
    <div class="app-header__inner">
      <div
        v-if="$slots.leading"
        class="app-header__leading"
      >
        <slot name="leading" />
      </div>
      <div class="app-header__center">
        <slot name="center" />
      </div>
      <div
        v-if="$slots.actions"
        class="app-header__actions"
      >
        <slot name="actions" />
      </div>
    </div>
  </header>
</template>

<style scoped>
.app-header {
  inline-size: 100%;
  background: var(--surface);
  border-bottom: 1px solid var(--border);
  padding-top: env(safe-area-inset-top);
  transition: var(--theme-transition);
}

.app-header--sticky {
  position: sticky;
  top: 0;
  z-index: var(--z-sticky-header);
}

.app-header__inner {
  display: flex;
  max-inline-size: var(--app-header-content-width, var(--app-shell-max-width));
  margin-inline-start: var(--app-header-content-start, auto);
  margin-inline-end: auto;
  align-items: center;
  gap: var(--space-12);
  min-height: 60px;
  padding: var(--space-8) var(--app-shell-gutter);
}

.app-header__leading {
  display: flex;
  align-items: center;
  min-width: 0;
  flex: 0 0 auto;
}

.app-header__center {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  justify-content: center;
}

.app-header__actions {
  display: flex;
  align-items: center;
  gap: var(--space-4);
  flex: 0 0 auto;
}

.app-header--wrap-actions .app-header__inner {
  flex-wrap: wrap;
}

.app-header--wrap-actions .app-header__center {
  /* Leave room for navigation before deciding whether actions need their own line. */
  flex-basis: min(100%, 8rem);
}

.app-header--wrap-actions .app-header__actions {
  flex: 0 1 auto;
  min-width: 0;
  flex-wrap: wrap;
  margin-inline-start: auto;
}

@media (min-width: 768px) {
  .app-header--sticky-desktop {
    position: sticky;
    top: 0;
    z-index: var(--z-sticky-header);
  }

  .app-header__inner {
    min-height: 68px;
    gap: var(--space-24);
    padding-block: var(--space-12);
  }

  .app-header__center {
    justify-content: flex-start;
  }
}

@media (min-width: 768px) and (max-width: 1023px) {
  .app-header__inner {
    gap: var(--space-16);
  }
}
</style>
