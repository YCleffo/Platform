<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { ServiceCredentialSummary } from '@/shared/api/core/serviceCredentials';
import { formatDateTime } from '@/shared/formatting/date';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';

defineProps<{
  credentials: ServiceCredentialSummary[];
  loading: boolean;
  error: string;
}>();

const emit = defineEmits<{
  retry: [];
  rotate: [credential: ServiceCredentialSummary];
  revoke: [credential: ServiceCredentialSummary];
}>();

const { t } = useI18n();

function statusVariant(status: string): 'success' | 'warning' | 'danger' {
  return status === 'active' ? 'success' : status === 'rotated' ? 'warning' : 'danger';
}
</script>

<template>
  <AppErrorState
    v-if="error"
    :message="error"
    :action-label="t('common.retry')"
    @action="emit('retry')"
  />

  <AppCard
    v-else-if="loading"
    class="dev-settings__card"
  >
    <AppSkeleton
      variant="table"
      :rows="4"
      :columns="6"
    />
  </AppCard>

  <AppTable
    v-else-if="credentials.length > 0"
    framed
    class="dev-settings__table"
    :label="t('developer.credentials')"
  >
    <thead>
      <tr>
        <th>{{ t('developer.keyName') }}</th>
        <th>{{ t('developer.prefix') }}</th>
        <th>{{ t('developer.scopes') }}</th>
        <th>{{ t('developer.status') }}</th>
        <th>{{ t('developer.expiresAt') }}</th>
        <th class="dev-settings__align-right">
          {{ t('admin.actions') }}
        </th>
      </tr>
    </thead>
    <tbody>
      <tr
        v-for="item in credentials"
        :key="item.id"
      >
        <td class="dev-settings__name-cell">
          <strong>{{ item.name }}</strong>
          <span
            v-if="item.rotationGraceUntil"
            class="dev-settings__grace-note"
          >
            {{
              t('developer.rotationGraceUntil', { date: formatDateTime(item.rotationGraceUntil) })
            }}
          </span>
        </td>
        <td>
          <code class="dev-settings__code">{{ item.prefix }}••••••••</code>
        </td>
        <td>
          <div class="dev-settings__scopes">
            <AppBadge
              v-for="scope in item.scopes"
              :key="scope"
              variant="neutral"
              size="s"
            >
              {{ scope }}
            </AppBadge>
          </div>
        </td>
        <td>
          <AppBadge
            :variant="statusVariant(item.status)"
            size="s"
          >
            {{ item.status }}
          </AppBadge>
        </td>
        <td class="dev-settings__muted-cell">
          {{ item.expiresAt ? formatDateTime(item.expiresAt) : 'Never' }}
        </td>
        <td class="dev-settings__align-right">
          <div class="dev-settings__btn-group">
            <AppButton
              v-if="item.status === 'active'"
              variant="secondary"
              size="s"
              @click="emit('rotate', item)"
            >
              {{ t('developer.rotateKey') }}
            </AppButton>
            <AppButton
              v-if="item.status !== 'revoked'"
              variant="danger"
              size="s"
              @click="emit('revoke', item)"
            >
              {{ t('developer.revokeKey') }}
            </AppButton>
          </div>
        </td>
      </tr>
    </tbody>
  </AppTable>

  <AppEmptyState
    v-else
    :title="t('developer.noCredentials')"
    :subtitle="t('developer.subtitle')"
  />
</template>

<style scoped>
.dev-settings__name-cell {
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.dev-settings__grace-note {
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
  color: var(--warning);
}

.dev-settings__code {
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  background: var(--surface-2);
  padding: var(--space-2) var(--space-6);
  border-radius: var(--radius-control-s);
}

.dev-settings__scopes {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-4);
}

.dev-settings__muted-cell {
  color: var(--text-2);
}

.dev-settings__align-right {
  text-align: right;
}

.dev-settings__btn-group {
  display: inline-flex;
  gap: var(--space-8);
  justify-content: flex-end;
}
</style>
