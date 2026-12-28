import { computed, ref } from 'vue';
import { ApiError } from '@/shared/api/errors';
import {
  notificationsApi,
  type NotificationDeliverySettings,
  type NotificationPreference,
} from '@/shared/api/notificationsApi';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useNotifications } from './useNotifications';

interface PreferencesOptions {
  organizationId: () => string;
  personId: () => string;
}

export type PreferenceChannel = Exclude<keyof NotificationPreference, 'category'>;

export function useNotificationPreferences(options: PreferencesOptions) {
  const notifications = useNotifications();
  const toast = useToast();

  const preferences = ref<NotificationPreference[]>([]);
  const deliveryDraft = ref<NotificationDeliverySettings | null>(null);
  const savedDelivery = ref<NotificationDeliverySettings | null>(null);
  const deliveryRejected = ref(false);
  const deliveryDirty = computed(() => {
    const draft = deliveryDraft.value;
    const saved = savedDelivery.value;
    return !!(
      draft &&
      saved &&
      ((draft.quietStart || null) !== saved.quietStart ||
        (draft.quietEnd || null) !== saved.quietEnd ||
        draft.displayToasts !== saved.displayToasts ||
        draft.vibrate !== saved.vibrate)
    );
  });
  const deliveryIssue = computed(() => {
    if (!deliveryDraft.value) return null;
    const { quietStart, quietEnd } = deliveryDraft.value;
    if (quietStart || quietEnd) {
      if (!quietStart) return 'quietStartMissing';
      if (!quietEnd) return 'quietEndMissing';
      const valid = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
      if (!valid.test(quietStart)) return 'quietStartInvalid';
      if (!valid.test(quietEnd)) return 'quietEndInvalid';
      if (quietStart === quietEnd) return 'quietEqual';
    }
    return deliveryRejected.value ? 'invalidDelivery' : null;
  });
  function acceptDelivery(delivery: NotificationDeliverySettings) {
    savedDelivery.value = { ...delivery };
    deliveryDraft.value = { ...delivery };
    deliveryRejected.value = false;
  }
  const showPreferences = ref(false);
  const savingPreferences = ref(false);
  const loadingPreferences = ref(false);
  const preferencesError = ref('');

  let scopeRevision = 0;
  let scopeController = new AbortController();

  async function loadPreferences(): Promise<void> {
    if (loadingPreferences.value || savingPreferences.value) return;
    const scope = scopeRevision;
    const org = options.organizationId();
    loadingPreferences.value = true;
    preferencesError.value = '';
    try {
      const { preferences: saved, delivery } = await notifications.readSettings(
        org,
        options.personId(),
        scopeController.signal,
      );
      if (scope === scopeRevision) {
        preferences.value = saved.map((pref) => ({ ...pref }));
        acceptDelivery(delivery);
      }
    } catch (caught) {
      if (scope === scopeRevision) {
        preferencesError.value = resolveErrorMessage(caught);
        toast.error(preferencesError.value);
      }
    } finally {
      if (scope === scopeRevision) {
        loadingPreferences.value = false;
      }
    }
  }

  async function togglePrefs(): Promise<void> {
    showPreferences.value = !showPreferences.value;
    if (showPreferences.value && (!deliveryDraft.value || preferencesError.value)) {
      await loadPreferences();
    }
  }

  async function savePref(
    pref: NotificationPreference,
    channel: PreferenceChannel,
    value: boolean,
  ): Promise<void> {
    if (savingPreferences.value) return;
    const previous = pref[channel];
    pref[channel] = value;
    const scope = scopeRevision;
    const org = options.organizationId();
    const person = options.personId();
    savingPreferences.value = true;
    try {
      const res = await notificationsApi.updatePreference(org, {
        category: pref.category,
        [channel]: pref[channel],
      });
      if (scope === scopeRevision) {
        notifications.acceptSettings(org, person, { preferences: res.items });
        preferences.value = res.items.map((item) => ({ ...item }));
      }
    } catch (caught) {
      if (scope === scopeRevision) {
        pref[channel] = previous;
        toast.error(resolveErrorMessage(caught));
      }
    } finally {
      if (scope === scopeRevision) savingPreferences.value = false;
    }
  }

  function updateDelivery(patch: Partial<NotificationDeliverySettings>): void {
    if (!deliveryDraft.value || savingPreferences.value) return;
    deliveryRejected.value = false;
    deliveryDraft.value = { ...deliveryDraft.value, ...patch };
  }

  async function saveDelivery(): Promise<boolean> {
    if (!deliveryDraft.value || savingPreferences.value || deliveryIssue.value) return false;
    const scope = scopeRevision;
    const org = options.organizationId();
    const person = options.personId();
    const draft = deliveryDraft.value;
    savingPreferences.value = true;
    try {
      const saved = await notificationsApi.saveDeliverySettings(org, {
        ...draft,
        quietStart: draft.quietStart || null,
        quietEnd: draft.quietEnd || null,
      });
      if (scope === scopeRevision) {
        acceptDelivery(saved);
        notifications.acceptSettings(org, person, { delivery: saved });
        return true;
      }
    } catch (error) {
      if (scope === scopeRevision) {
        if (error instanceof ApiError && error.status === 422) deliveryRejected.value = true;
        else toast.error(resolveErrorMessage(error));
      }
    } finally {
      if (scope === scopeRevision) savingPreferences.value = false;
    }
    return false;
  }

  function reset(): void {
    scopeRevision += 1;
    scopeController.abort();
    scopeController = new AbortController();
    preferences.value = [];
    deliveryDraft.value = null;
    savedDelivery.value = null;
    deliveryRejected.value = false;
    showPreferences.value = false;
    savingPreferences.value = false;
    loadingPreferences.value = false;
    preferencesError.value = '';
  }

  function dispose(): void {
    scopeRevision += 1;
    scopeController.abort();
  }

  return {
    preferences,
    deliveryDraft,
    deliveryDirty,
    deliveryIssue,
    showPreferences,
    savingPreferences,
    loadingPreferences,
    preferencesError,
    loadPreferences,
    togglePrefs,
    savePref,
    updateDelivery,
    saveDelivery,
    reset,
    dispose,
  };
}
