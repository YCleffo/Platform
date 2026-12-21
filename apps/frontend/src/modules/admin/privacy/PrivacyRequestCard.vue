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
    <template #heading>
      <RouterLink :to="to">
        {{ label('type', request.requestType) }} · {{ request.id.slice(-8) }}
      </RouterLink>
    </template>
    <template #status>
      <PrivacyRequestStatus :status="request.status" />
    </template>
    <slot />
    <template #meta>
      <p>{{ t('corePrivacy.submittedAt') }}: {{ formatDateTime(request.submittedAt, locale) }}</p>
      <AppBadge
        v-if="request.deadlines.some((deadline) => deadline.overdue)"
        variant="danger"
      >
        {{ t('corePrivacy.overdue') }}
      </AppBadge>
    </template>
    <template #actions>
      <RouterLink :to="to">{{ t('corePrivacy.openRequest') }}</RouterLink>
    </template>
  </AppCard>
</template>
