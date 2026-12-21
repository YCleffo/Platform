import { useRouter, type RouteLocationRaw } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import type { Plan } from '@/shared/types';

/** The cabinet resolves billing permissions before choosing a destination. */
export function usePlanTarget() {
  const router = useRouter();
  const auth = useAuthStore();

  return function target(plan: Plan): RouteLocationRaw {
    const price = plan.prices[0];
    const planQuery = price === undefined ? {} : { planPrice: price.id };
    if (!auth.isAuthenticated) {
      const planRoute = router.resolve({
        name: 'plan-detail',
        params: { code: plan.code },
        query: planQuery,
      });
      return { name: 'login', query: { redirect: planRoute.fullPath } };
    }
    return { name: 'cabinet', query: planQuery };
  };
}
