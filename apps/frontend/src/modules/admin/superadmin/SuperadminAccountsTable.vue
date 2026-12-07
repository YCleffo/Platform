<script setup lang="ts">
import type { PlatformAccountSummary } from '@/shared/api/core/platformAdmin';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';
import type { ModerationAction } from './types';

defineProps<{ accounts: PlatformAccountSummary[] }>();
defineEmits<{ moderate: [account: PlatformAccountSummary, action: ModerationAction] }>();

function statusVariant(
  status: PlatformAccountSummary['moderationStatus'],
): 'success' | 'warning' | 'danger' {
  return status === 'active' ? 'success' : status === 'pending' ? 'warning' : 'danger';
}
</script>

<template>
  <AppTable
    framed
    class="superadmin__table-wrapper superadmin__table"
    :label="$t('platformAdmin.moderation')"
  >
    <thead>
      <tr>
        <th>{{ $t('platformAdmin.accountEmail') }}</th>
        <th>{{ $t('platformAdmin.organization') }}</th>
        <th>{{ $t('developer.status') }}</th>
        <th>{{ $t('platformAdmin.reason') }}</th>
        <th class="superadmin__align-right">
          {{ $t('admin.actions') }}
        </th>
      </tr>
    </thead>
    <tbody>
      <tr
        v-for="acc in accounts"
        :key="acc.id"
      >
        <td>
          <div class="superadmin__account-meta">
            <strong>{{ acc.displayName }}</strong>
            <span class="superadmin__muted-cell">{{ acc.email }}</span>
          </div>
        </td>
        <td>{{ acc.organizationName }}</td>
        <td>
          <AppBadge
            :variant="statusVariant(acc.moderationStatus)"
            size="s"
          >
            {{ acc.moderationStatus }}
          </AppBadge>
        </td>
        <td class="superadmin__muted-cell">
          {{ acc.moderationReason || '—' }}
        </td>
        <td class="superadmin__align-right">
          <div class="superadmin__btn-group">
            <AppButton
              v-if="acc.moderationStatus !== 'active'"
              variant="secondary"
              size="s"
              @click="$emit('moderate', acc, 'approve')"
            >
              {{ $t('platformAdmin.approve') }}
            </AppButton>
            <AppButton
              v-if="acc.moderationStatus === 'active'"
              variant="danger"
              size="s"
              @click="$emit('moderate', acc, 'disable')"
            >
              {{ $t('platformAdmin.disable') }}
            </AppButton>
          </div>
        </td>
      </tr>
    </tbody>
  </AppTable>
</template>
