<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { OwnPrivacyRequest } from '@/shared/api/core/privacy';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import PrivacyRequestStatus from './PrivacyRequestStatus.vue';
import { usePrivacyRequestLabel } from './usePrivacyRequestLabel';

defineProps<{ request: OwnPrivacyRequest; to: RouteLocationRaw }>();
const { t, locale } = useI18n();
const label = usePrivacyRequestLabel();
</script>

<template>
  <AppCard
    as="article"
    class="privacy-request-card"
  >
    <header class="privacy-request-card__header">
      <h3 class="privacy-request-card__title">
        <RouterLink :to="to">
          {{ label('type', request.requestType) }} · {{ request.id.slice(-8) }}
        </RouterLink>
      </h3>
      <PrivacyRequestStatus :status="request.status" />
    </header>
    <slot />
    <p>{{ t('corePrivacy.submittedAt') }}: {{ formatDateTime(request.submittedAt, locale) }}</p>
    <AppBadge
      v-if="request.deadlines.some((deadline) => deadline.overdue)"
      variant="danger"
    >
      {{ t('corePrivacy.overdue') }}
    </AppBadge>
    <RouterLink :to="to">{{ t('corePrivacy.openRequest') }}</RouterLink>
  </AppCard>
</template>

<style scoped>
.privacy-request-card {
  display: grid;
  gap: var(--space-12);
  justify-items: start;
  min-width: 0;
}

.privacy-request-card__header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8) var(--space-16);
  width: 100%;
}

.privacy-request-card__title {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
