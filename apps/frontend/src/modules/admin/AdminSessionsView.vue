<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreSecurity, type CoreOwnSession } from '@/shared/api/core/security';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from './useAdminOperation';
import type { AppSessionItem } from '@/shared/ui/settings/AppSessionList.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppSessionSettingsSection from '@/shared/ui/settings/AppSessionSettingsSection.vue';

const { t } = useI18n();
const reads = useAdminOperation();
const actions = useAdminOperation();
const sessions = ref<CoreOwnSession[]>([]);
const loading = ref(true);
const error = ref('');
const actionError = ref('');
const success = ref('');
const busy = ref(false);
const target = ref<CoreOwnSession | 'others' | null>(null);
const others = computed(() => sessions.value.filter((item) => !item.current));
const sessionItems = computed<AppSessionItem[]>(() =>
  sessions.value.map((item) => ({
    id: item.id,
    device: device(item),
    current: item.current,
    canRevoke: !item.current,
    issuedAt: item.createdAt,
    lastUsedAt: item.lastSeenAt,
    expiresAt: item.expiresAt,
    details: [
      { key: 'ip', label: t('coreSecurity.ipAddress'), value: item.ipAddress },
      { key: 'location', label: t('coreSecurity.approximateLocation'), value: location(item) },
    ],
  })),
);
function device(item: CoreOwnSession): string {
  return (
    item.deviceName?.trim() ||
    [item.browser.name, item.os.name].filter(Boolean).join(' · ') ||
    t('security.unknownDevice')
  );
}
function location(item: CoreOwnSession): string {
  return (
    [
      item.approximateLocation.city,
      item.approximateLocation.region,
      item.approximateLocation.countryCode,
    ]
      .filter(Boolean)
      .join(', ') || '—'
  );
}
async function load(): Promise<void> {
  const request = reads.begin();
  loading.value = true;
  error.value = '';
  try {
    const result = await coreSecurity.sessions();
    if (reads.current(request)) sessions.value = result;
  } catch (caught) {
    if (reads.current(request)) error.value = resolveErrorMessage(caught);
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
function confirm(item: CoreOwnSession | 'others'): void {
  target.value = item;
  actionError.value = '';
}
function confirmSession(id: string): void {
  const item = sessions.value.find((session) => session.id === id && !session.current);
  if (item) confirm(item);
}
async function revoke(): Promise<void> {
  if (busy.value || target.value === null || (target.value !== 'others' && target.value.current))
    return;
  const request = actions.begin();
  const item = target.value;
  busy.value = true;
  actionError.value = '';
  try {
    if (item === 'others') await coreSecurity.revokeOthers();
    else await coreSecurity.revoke(item.id);
    if (!actions.current(request)) return;
    target.value = null;
    success.value = t(item === 'others' ? 'security.sessionsRevoked' : 'security.sessionRevoked');
    await load();
  } catch (caught) {
    if (actions.current(request)) actionError.value = resolveErrorMessage(caught);
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
onMounted(load);
</script>

<template>
  <AppSessionSettingsSection
    :title="$t('coreSecurity.sessionsTitle')"
    title-visually-hidden
    :sessions="sessionItems"
    :loading="loading"
    :error="error || null"
    :busy="busy"
    :can-revoke-others="others.length > 0"
    @refresh="load"
    @revoke="confirmSession"
    @revoke-others="confirm('others')"
  >
    <template
      v-if="success"
      #status
    >
      <p role="status">{{ success }}</p>
    </template>
    <template #overlays>
      <AppConfirmDialog
        :model-value="target !== null"
        :title="
          $t(target === 'others' ? 'security.revokeOthersTitle' : 'security.revokeSessionTitle')
        "
        :description="
          target === 'others'
            ? $t('security.revokeOthersText')
            : $t('security.revokeSessionText', { device: target ? device(target) : '' })
        "
        :confirm-label="$t('security.revokeSession')"
        :busy="busy"
        danger
        @update:model-value="
          (value) => {
            if (!value) target = null;
          }
        "
        @confirm="revoke"
      >
        <p
          v-if="actionError"
          role="alert"
        >
          {{ actionError }}
        </p>
      </AppConfirmDialog>
    </template>
  </AppSessionSettingsSection>
</template>
