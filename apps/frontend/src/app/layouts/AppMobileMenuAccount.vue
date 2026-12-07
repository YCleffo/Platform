<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { ChevronRight } from '@/shared/ui/icons';

defineProps<{
  accountId: string;
  name: string;
  initials: string;
  role: string;
  status: string;
}>();

const emit = defineEmits<{
  select: [];
}>();
</script>

<template>
  <RouterLink
    class="mobile-menu__account"
    :to="{ name: 'account-overview', params: { accountId } }"
    @click="emit('select')"
  >
    <span
      class="mobile-menu__avatar"
      aria-hidden="true"
    >
      {{ initials }}
    </span>
    <div class="mobile-menu__account-copy">
      <strong class="mobile-menu__account-name">{{ name }}</strong>
      <div class="mobile-menu__account-meta">
        <span class="mobile-menu__account-badge">{{ role }}</span>
        <span class="mobile-menu__account-status">{{ status }}</span>
      </div>
    </div>
    <ChevronRight
      class="mobile-menu__account-arrow"
      :size="18"
      aria-hidden="true"
    />
  </RouterLink>
</template>

<style scoped>
.mobile-menu__account {
  display: flex;
  align-items: center;
  gap: var(--space-12);
  margin-top: 0;
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  box-shadow: var(--shadow-soft);
  color: var(--text-1);
  text-decoration: none;
  transition:
    var(--theme-transition),
    border-color var(--motion-fast-duration) var(--motion-ease),
    background-color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__account:hover {
  border-color: var(--accent);
  box-shadow: 0 4px 16px color-mix(in srgb, var(--accent) 16%, transparent);
}

.mobile-menu__account:active {
  opacity: 0.85;
}

.mobile-menu__avatar {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: var(--radius-circle);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  box-shadow: 0 2px 10px color-mix(in srgb, var(--accent) 28%, transparent);
  flex: 0 0 auto;
}

.mobile-menu__account-copy {
  display: grid;
  gap: var(--space-2);
  flex: 1;
  min-width: 0;
}

.mobile-menu__account-name {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  color: var(--text-1);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.mobile-menu__account-meta {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  overflow: hidden;
}

.mobile-menu__account-badge {
  display: inline-flex;
  padding: var(--space-2) var(--space-8);
  border-radius: var(--radius-badge-pill);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  letter-spacing: var(--type-body-caption-tracking);
  text-transform: capitalize;
}

.mobile-menu__account-status {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  letter-spacing: var(--type-body-small-tracking);
  color: var(--text-3);
  text-transform: capitalize;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.mobile-menu__account-arrow {
  color: var(--text-3);
  flex-shrink: 0;
  transition:
    var(--theme-transition),
    color var(--motion-fast-duration) var(--motion-ease);
}

.mobile-menu__account:hover .mobile-menu__account-arrow {
  color: var(--accent);
}
</style>
