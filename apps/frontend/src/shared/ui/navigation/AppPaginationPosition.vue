<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';

defineProps<{
  text: string;
  description?: string;
  numeric?: boolean;
  jumpLabel?: string;
  loading?: boolean;
}>();

defineEmits<{ jump: [] }>();
</script>

<template>
  <div
    class="app-pagination-position"
    :class="{ 'app-pagination-position--numeric': numeric }"
  >
    <AppButton
      v-if="jumpLabel"
      :variant="numeric ? 'secondary' : 'ghost'"
      :size="numeric ? 'm' : 's'"
      block
      tooltip
      :label="jumpLabel"
      :aria-description="description ?? text"
      :aria-disabled="loading || undefined"
      aria-haspopup="dialog"
      @click="!loading && $emit('jump')"
    >
      <span
        class="app-pagination-position__text"
        aria-live="polite"
      >
        {{ text }}
      </span>
    </AppButton>
    <span
      v-else
      class="app-pagination-position__text app-pagination-position__text--static"
      aria-live="polite"
    >
      {{ text }}
    </span>
  </div>
</template>

<style scoped>
.app-pagination-position {
  display: grid;
  inline-size: 21ch;
  max-inline-size: 100%;
  min-inline-size: 0;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-variant-numeric: tabular-nums;
}

.app-pagination-position__text {
  color: var(--text-2);
  overflow-wrap: anywhere;
  text-align: center;
  white-space: normal;
  transition: var(--theme-transition);
}

.app-pagination-position--numeric {
  inline-size: 13ch;
}

.app-pagination-position--numeric .app-pagination-position__text {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.app-pagination-position__text--static {
  align-content: center;
  min-block-size: var(--control-size-s);
}

.app-pagination-position--numeric .app-pagination-position__text--static {
  min-block-size: var(--control-size-m);
  box-sizing: border-box;
  padding-inline: var(--space-8);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}

@media (pointer: coarse), (max-width: 767px) {
  .app-pagination-position--numeric .app-pagination-position__text--static {
    min-block-size: max(var(--control-size-m), var(--action-touch-min));
  }
}

@media (max-width: 520px) {
  .app-pagination-position {
    inline-size: min(14ch, 31vw);
  }
  .app-pagination-position--numeric {
    inline-size: min(13ch, 31vw);
  }
}
</style>
