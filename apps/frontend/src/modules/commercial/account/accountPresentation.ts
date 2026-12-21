import type { RouteLocationRaw } from 'vue-router';
import type { AccountRole, CommercialAccountPermissions } from '@/shared/types';

import type { AppBadgeVariant } from '@/shared/ui/feedback/AppBadge.vue';

export function accountDestination(accountId: string, planPrice?: string): RouteLocationRaw {
  return planPrice
    ? { name: 'account-billing', params: { accountId }, query: { planPrice } }
    : { name: 'account-overview', params: { accountId } };
}

export interface RoleOption {
  value: AccountRole;
  label: string;
}

/** Server RBAC mirrored only for showing/hiding actions; the backend re-checks. */
export function canManageMembership(
  role: AccountRole,
  permissions: CommercialAccountPermissions,
): boolean {
  return role === 'owner' ? permissions.manage_ownership : permissions.manage_members;
}

export function assignableRoles(
  currentRole: AccountRole,
  permissions: CommercialAccountPermissions,
): AccountRole[] {
  if (!canManageMembership(currentRole, permissions)) {
    return [];
  }
  const all: AccountRole[] = ['owner', 'admin', 'billing', 'technical'];
  const allowed: AccountRole[] = permissions.manage_ownership
    ? all
    : ['admin', 'billing', 'technical'];
  return allowed.filter((role) => role !== currentRole);
}

export function roleVariant(role: string): AppBadgeVariant {
  return role === 'owner' ? 'primary' : 'neutral';
}

export function statusVariant(status: string): AppBadgeVariant {
  switch (status) {
    case 'active':
      return 'success';
    case 'suspended':
      return 'warning';
    case 'closed':
      return 'danger';
    default:
      return 'neutral';
  }
}

export function onboardingVariant(state: string): AppBadgeVariant {
  switch (state) {
    case 'ready_for_subscription':
    case 'completed':
      return 'success';
    case 'catalog_selection_pending':
      return 'warning';
    default:
      return 'neutral';
  }
}
