import { createPinia, disposePinia, setActivePinia } from 'pinia';
import { onTestFinished } from 'vitest';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';

export function createActivityWorkspacePinia() {
  const pinia = setActivePinia(createPinia());
  useOperationsCenter(pinia).capabilities = {
    modules: { activity: true },
    features: { 'activity.platform-typing': true },
    limits: {},
  };
  onTestFinished(() => disposePinia(pinia));
  return pinia;
}
