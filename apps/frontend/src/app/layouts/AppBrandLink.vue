<script setup lang="ts">
import { Layers } from '@/shared/ui/icons';
import type { RouteLocationRaw } from 'vue-router';

defineProps<{ to?: RouteLocationRaw; compact?: boolean; showName?: boolean }>();
</script>

<template>
  <RouterLink
    class="app-brand-link"
    aria-current-value="false"
    :to="to ?? { name: 'catalog' }"
    :aria-label="$t('app.name')"
  >
    <span
      class="app-brand-link__mark"
      aria-hidden="true"
    >
      <Layers size="var(--icon-s)" />
    </span>
    <span
      v-if="!compact"
      class="app-brand-link__name"
      :class="{ 'app-brand-link__name--adaptive': !showName }"
    >
      {{ $t('app.name') }}
    </span>
  </RouterLink>
</template>

<style scoped>
.app-brand-link {
  display: inline-flex;
  align-items: center;
  gap: var(--gap-s);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-brand-link__mark {
  display: grid;
  place-items: center;
  width: var(--control-h-s);
  height: var(--control-h-s);
  border-radius: var(--radius-control-m);
  background: var(--accent);
  color: var(--on-accent);
  transition: var(--theme-transition);
}

.app-brand-link__name {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
}

@media (max-width: 479px) {
  .app-brand-link__name--adaptive {
    display: none;
  }
}
</style>
