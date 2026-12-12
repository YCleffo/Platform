<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import SuperadminHealthGrid from './SuperadminHealthGrid.vue';
import { useSuperadminHealth } from './useSuperadminHealth';

const { canViewHealth, healthItems, diskCapacity, refreshingHealth, healthError, load } =
  useSuperadminHealth();
</script>

<template>
  <AppPageSection
    v-if="canViewHealth"
    :title="$t('platformAdmin.healthStatus')"
    :aria-busy="refreshingHealth"
    data-testid="platform-health"
  >
    <template #actions>
      <AppButton
        icon="restart"
        variant="secondary"
        :label="$t('platformAdmin.refreshHealth')"
        :loading="refreshingHealth"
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
  </AppPageSection>
</template>
