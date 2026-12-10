<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ServiceCredentialSummary } from '@/shared/api/core/serviceCredentials';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import type { AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';

const props = defineProps<{
  credentials: ServiceCredentialSummary[];
  loading: boolean;
  error: string;
}>();

const emit = defineEmits<{
  retry: [];
  rotate: [credential: ServiceCredentialSummary];
  revoke: [credential: ServiceCredentialSummary];
}>();

const { t, locale } = useI18n();

const columns = computed<AppDataTableColumn<ServiceCredentialSummary>[]>(() => [
  { key: 'name', label: t('developer.keyName'), mobile: 'primary' },
  { key: 'prefix', label: t('developer.prefix'), mobile: 'hidden' },
  { key: 'scopes', label: t('developer.scopes') },
  { key: 'status', label: t('developer.status') },
  { key: 'expiresAt', label: t('developer.expiresAt') },
]);

function statusVariant(status: string): 'success' | 'warning' | 'danger' {
  return status === 'active' ? 'success' : status === 'rotated' ? 'warning' : 'danger';
}
</script>

<template>
  <AppDataTable
    :columns="columns"
    :rows="props.credentials"
    row-key="id"
    :label="t('developer.credentials')"
    :loading="props.loading"
    :error="props.error"
    :empty="t('developer.noCredentials')"
    mobile-layout="list"
    compact
    framed
    @retry="emit('retry')"
  >
    <template #cell-name="{ row }">
      <div class="dev-settings__name-cell">
        <strong>{{ row.name }}</strong>
        <span
          v-if="row.rotationGraceUntil"
          class="dev-settings__grace-note"
        >
          {{
            t('developer.rotationGraceUntil', {
              date: formatDateTime(row.rotationGraceUntil, locale),
            })
          }}
        </span>
      </div>
    </template>
    <template #cell-prefix="{ row }">
      <code class="dev-settings__code">{{ row.prefix }}••••••••</code>
    </template>
    <template #cell-scopes="{ row }">
      <div class="dev-settings__scopes">
        <AppBadge
          v-for="scope in row.scopes"
          :key="scope"
          variant="neutral"
          size="s"
        >
          {{ scope }}
        </AppBadge>
      </div>
    </template>
    <template #cell-status="{ row }">
      <AppBadge
        :variant="statusVariant(row.status)"
        size="s"
      >
        {{ row.status }}
      </AppBadge>
    </template>
    <template #cell-expiresAt="{ row }">
      <span class="dev-settings__muted-cell">
        {{ row.expiresAt ? formatDateTime(row.expiresAt, locale) : t('developer.never') }}
      </span>
    </template>
    <template #actions="{ row }">
      <AppButton
        v-if="row.status === 'active'"
        variant="secondary"
        size="s"
        @click="emit('rotate', row)"
      >
        {{ t('developer.rotateKey') }}
      </AppButton>
      <AppButton
        v-if="row.status !== 'revoked'"
        variant="danger"
        size="s"
        @click="emit('revoke', row)"
      >
        {{ t('developer.revokeKey') }}
      </AppButton>
    </template>
  </AppDataTable>
</template>

<style scoped>
.dev-settings__name-cell {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.dev-settings__grace-note {
  font-size: var(--type-body-caption-size);
  letter-spacing: var(--type-body-caption-tracking);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--warning-text);
}

.dev-settings__code {
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  background: var(--surface-2);
  padding: var(--space-2) var(--space-6);
  border-radius: var(--radius-control-s);
  transition: var(--theme-transition);
}

.dev-settings__scopes {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.dev-settings__muted-cell {
  color: var(--text-2);
}
</style>
