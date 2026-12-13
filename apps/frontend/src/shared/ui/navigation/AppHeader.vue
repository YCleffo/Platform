<script setup lang="ts">
withDefaults(
  defineProps<{ sticky?: boolean | 'desktop'; wrapActions?: boolean; panelOpen?: boolean }>(),
  {
    sticky: true,
    wrapActions: false,
  },
);
</script>

<template>
  <header
    class="app-header app-header-band"
    :data-overlay-occluder="sticky ? '' : undefined"
    :class="{
      'app-header--sticky': sticky === true,
      'app-header--sticky-desktop': sticky === 'desktop',
      'app-header--wrap-actions': wrapActions,
      'app-header--panel-open': panelOpen,
    }"
  >
    <div class="app-header__inner">
      <div
        v-if="$slots.leading"
        class="app-header__leading"
        :inert="panelOpen || undefined"
        :aria-hidden="panelOpen || undefined"
      >
        <slot name="leading" />
      </div>
      <div
        class="app-header__center"
        :inert="panelOpen || undefined"
        :aria-hidden="panelOpen || undefined"
      >
        <slot name="center" />
      </div>
      <div
        v-if="$slots.actions"
        class="app-header__actions"
        :inert="panelOpen || undefined"
        :aria-hidden="panelOpen || undefined"
      >
        <slot name="actions" />
      </div>
      <slot name="panel" />
    </div>
  </header>
</template>

<style scoped>
.app-header {
  inline-size: 100%;
  background: var(--surface);
  padding-top: env(safe-area-inset-top);
  transition: var(--theme-transition);
}

.app-header--sticky {
  position: sticky;
  top: 0;
  z-index: var(--z-sticky-header);
}

.app-header__inner {
  position: relative;
  display: flex;
  max-inline-size: var(--app-header-content-width, var(--app-shell-max-width));
  margin-inline-start: var(--app-header-content-start, auto);
  margin-inline-end: auto;
  align-items: center;
  gap: var(--space-12);
  min-height: var(--app-header-mobile-min-height);
  padding: var(--space-8) var(--app-shell-gutter);
}

.app-header__leading,
.app-header__center,
.app-header__actions {
  transition:
    var(--theme-transition),
    opacity var(--motion-control-duration) var(--motion-ease);
}

.app-header--panel-open :is(.app-header__leading, .app-header__center, .app-header__actions) {
  opacity: 0;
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
    min-height: var(--app-header-desktop-min-height);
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
