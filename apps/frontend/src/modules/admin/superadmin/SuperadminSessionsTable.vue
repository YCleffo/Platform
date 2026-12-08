<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { PlatformSuspiciousSession } from '@/shared/api/core/platformAdmin';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';

defineProps<{
  sessions: PlatformSuspiciousSession[];
  saving: boolean;
  loading?: boolean;
  error?: string | null;
}>();
defineEmits<{ revoke: [session: PlatformSuspiciousSession]; retry: [] }>();

const { t } = useI18n();
const columns = computed<AppDataTableColumn<PlatformSuspiciousSession>[]>(() => [
  { key: 'accountEmail', label: t('platformAdmin.sessionUser') },
  { key: 'location', label: t('platformAdmin.sessionLocation') },
  { key: 'userAgent', label: t('platformAdmin.sessionAgent'), cellClass: 'superadmin__muted-cell' },
  { key: 'riskScore', label: t('platformAdmin.riskScore') },
  {
    key: 'suspiciousReason',
    label: t('platformAdmin.reason'),
    cellClass: 'superadmin__muted-cell',
  },
]);

function riskVariant(
  risk: PlatformSuspiciousSession['riskScore'],
): 'danger' | 'warning' | 'neutral' {
  return risk === 'high' ? 'danger' : risk === 'medium' ? 'warning' : 'neutral';
}
</script>

<template>
  <AppDataTable
    framed
    row-key="id"
    :rows="sessions"
    :columns="columns"
    :label="$t('platformAdmin.suspiciousSessions')"
    :loading="loading"
    :error="error"
    :empty="$t('platformAdmin.noSuspiciousSessions')"
    @retry="$emit('retry')"
  >
    <template #cell-accountEmail="{ row }">
      <strong>{{ row.accountEmail }}</strong>
    </template>
    <template #cell-location="{ row }">
      <code class="superadmin__code">{{ row.ipAddress }}</code>
      <span class="superadmin__muted-cell">({{ row.location }})</span>
    </template>
    <template #cell-riskScore="{ row }">
      <AppBadge
        :variant="riskVariant(row.riskScore)"
        size="s"
      >
        {{
          row.riskScore === 'high'
            ? $t('platformAdmin.riskHigh')
            : row.riskScore === 'medium'
              ? $t('platformAdmin.riskMedium')
              : $t('platformAdmin.riskLow')
        }}
      </AppBadge>
    </template>
    <template #actions="{ row }">
      <AppButton
        variant="danger"
        size="s"
        :loading="saving"
        @click="$emit('revoke', row)"
      >
        {{ $t('platformAdmin.revokeSession') }}
      </AppButton>
    </template>
  </AppDataTable>
</template>
