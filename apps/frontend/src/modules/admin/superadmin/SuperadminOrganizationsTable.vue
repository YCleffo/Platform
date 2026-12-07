<script setup lang="ts">
import type { PlatformOrganization } from '@/shared/api/core/platformAdmin';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';

defineProps<{ organizations: PlatformOrganization[] }>();
defineEmits<{ 'change-status': [organization: PlatformOrganization] }>();

function statusVariant(status: PlatformOrganization['status']): 'success' | 'warning' | 'danger' {
  return status === 'active' ? 'success' : status === 'suspended' ? 'warning' : 'danger';
}
</script>

<template>
  <AppTable
    framed
    class="superadmin__table-wrapper superadmin__table"
    :label="$t('platformAdmin.organizations')"
  >
    <thead>
      <tr>
        <th>{{ $t('platformAdmin.orgName') }}</th>
        <th>{{ $t('platformAdmin.orgSlug') }}</th>
        <th>{{ $t('developer.status') }}</th>
        <th>{{ $t('platformAdmin.orgCountsHeading') }}</th>
        <th>{{ $t('platformAdmin.createdAt') }}</th>
        <th class="superadmin__align-right">
          {{ $t('admin.actions') }}
        </th>
      </tr>
    </thead>
    <tbody>
      <tr
        v-for="org in organizations"
        :key="org.id"
      >
        <td>
          <strong>{{ org.name }}</strong>
        </td>
        <td>
          <code class="superadmin__code">{{ org.slug }}</code>
        </td>
        <td>
          <AppBadge
            :variant="statusVariant(org.status)"
            size="s"
          >
            {{ org.status }}
          </AppBadge>
        </td>
        <td class="superadmin__muted-cell">
          {{
            $t('platformAdmin.orgCounts', {
              members: org.memberCount,
              accounts: org.accountCount,
            })
          }}
        </td>
        <td class="superadmin__muted-cell">
          {{ formatDateTime(org.createdAt) }}
        </td>
        <td class="superadmin__align-right">
          <AppButton
            variant="secondary"
            size="s"
            @click="$emit('change-status', org)"
          >
            {{ $t('platformAdmin.changeStatus') }}
          </AppButton>
        </td>
      </tr>
    </tbody>
  </AppTable>
</template>
