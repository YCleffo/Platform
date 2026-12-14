<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { AppIcon } from '@/shared/ui/icons';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import SuperadminHealthGrid from './SuperadminHealthGrid.vue';
import { useSuperadminHealth } from './useSuperadminHealth';

const { canViewHealth, healthItems, diskCapacity, refreshingHealth, healthError, load } =
  useSuperadminHealth();
const auth = useAdminAuthStore();
const { locale } = useI18n();
const checkedAt = computed(() =>
  healthItems.value
    .map((item) => item.lastCheckedAt)
    .sort()
    .at(-1),
);
</script>

<template>
  <AppPageSection
    v-if="canViewHealth"
    class="platform-health"
    :title="$t('platformAdmin.healthStatus')"
    :aria-busy="refreshingHealth"
    data-testid="platform-health"
  >
    <template #actions>
      <AppButton
        :icon="refreshingHealth ? 'spinner' : 'restart'"
        variant="soft"
        size="s"
        :label="$t('platformAdmin.refreshHealth')"
        :aria-disabled="refreshingHealth || undefined"
        tooltip
        @click="load"
      />
    </template>
    <AppContentState
      :loading="refreshingHealth && !healthItems.length"
      loading-variant="list"
      :error="healthError"
      :empty="!healthItems.length ? $t('platformAdmin.healthEmpty') : undefined"
      compact
    >
      <SuperadminHealthGrid
        :items="healthItems"
        :disk-capacity="diskCapacity"
      />
    </AppContentState>
    <template
      v-if="checkedAt && !healthError"
      #footer
    >
      <time
        class="app-caption platform-health__time"
        :datetime="checkedAt"
      >
        <AppIcon
          name="clock"
          size="var(--icon-s)"
        />
        {{
          $t('platformAdmin.checkedAt', {
            date: formatDateTime(checkedAt, locale, auth.identity?.timezone ?? undefined),
          })
        }}
      </time>
    </template>
  </AppPageSection>
</template>

<style scoped>
.platform-health {
  container: platform-health / inline-size;
}

.platform-health__time {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.platform-health__time svg {
  flex: none;
}
</style>
