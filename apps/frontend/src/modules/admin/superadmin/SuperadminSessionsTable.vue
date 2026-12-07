<script setup lang="ts">
import type { PlatformSuspiciousSession } from '@/shared/api/core/platformAdmin';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';

defineProps<{ sessions: PlatformSuspiciousSession[]; saving: boolean }>();
defineEmits<{ revoke: [session: PlatformSuspiciousSession] }>();

function riskVariant(
  risk: PlatformSuspiciousSession['riskScore'],
): 'danger' | 'warning' | 'neutral' {
  return risk === 'high' ? 'danger' : risk === 'medium' ? 'warning' : 'neutral';
}
</script>

<template>
  <AppTable
    framed
    class="superadmin__table-wrapper superadmin__table"
    :label="$t('platformAdmin.suspiciousSessions')"
  >
    <thead>
      <tr>
        <th>{{ $t('platformAdmin.sessionUser') }}</th>
        <th>{{ $t('platformAdmin.sessionLocation') }}</th>
        <th>{{ $t('platformAdmin.sessionAgent') }}</th>
        <th>{{ $t('platformAdmin.riskScore') }}</th>
        <th>{{ $t('platformAdmin.reason') }}</th>
        <th class="superadmin__align-right">
          {{ $t('admin.actions') }}
        </th>
      </tr>
    </thead>
    <tbody>
      <tr
        v-for="sess in sessions"
        :key="sess.id"
      >
        <td>
          <strong>{{ sess.accountEmail }}</strong>
        </td>
        <td>
          <code class="superadmin__code">{{ sess.ipAddress }}</code>
          <span class="superadmin__muted-cell">({{ sess.location }})</span>
        </td>
        <td class="superadmin__muted-cell">
          {{ sess.userAgent }}
        </td>
        <td>
          <AppBadge
            :variant="riskVariant(sess.riskScore)"
            size="s"
          >
            {{
              sess.riskScore === 'high'
                ? $t('platformAdmin.riskHigh')
                : sess.riskScore === 'medium'
                  ? $t('platformAdmin.riskMedium')
                  : $t('platformAdmin.riskLow')
            }}
          </AppBadge>
        </td>
        <td class="superadmin__muted-cell">
          {{ sess.suspiciousReason }}
        </td>
        <td class="superadmin__align-right">
          <AppButton
            variant="danger"
            size="s"
            :loading="saving"
            @click="$emit('revoke', sess)"
          >
            {{ $t('platformAdmin.revokeSession') }}
          </AppButton>
        </td>
      </tr>
    </tbody>
  </AppTable>
</template>
