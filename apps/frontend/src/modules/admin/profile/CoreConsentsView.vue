<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  coreAccount,
  type CoreConsents,
  type CoreConsent,
  type CoreConsentDefinition,
} from '@/shared/api/core/account';
import { ApiError } from '@/shared/api/errors';
import { useAdminOperation } from '../useAdminOperation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';

const { t, locale } = useI18n();
const reads = useAdminOperation();
const actions = useAdminOperation();
const data = ref<CoreConsents | null>(null);
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const actionError = ref('');
const success = ref('');
const selected = ref<CoreConsentDefinition | null>(null);
const withdrawal = ref<CoreConsentDefinition | null>(null);
const accepted = ref(false);
const records = computed(() => {
  const definitions = new Map(data.value?.definitions.map((item) => [item.code, item]));
  const latest = new Map<string, CoreConsent>();
  const history: CoreConsent[] = [];
  for (const item of data.value?.consents ?? []) {
    const code = item.consent_code;
    if (definitions.get(code)?.purpose_code === item.purpose_code && !latest.has(code)) {
      latest.set(code, item);
    } else {
      history.push(item);
    }
  }
  return { latest, history };
});
const cards = computed(
  () =>
    data.value?.definitions.map((definition) => ({
      definition,
      consent: records.value.latest.get(definition.code),
    })) ?? [],
);
const reviewOpen = computed({
  get: () => selected.value?.document != null,
  set: (value) => {
    if (!value) {
      selected.value = null;
      accepted.value = false;
    }
  },
});
function title(definition: CoreConsentDefinition): string {
  return definition.document?.title ?? definition.code;
}
function canWithdraw(definition: CoreConsentDefinition): boolean {
  return (
    definition.withdrawable && records.value.latest.get(definition.code)?.withdrawn_at === null
  );
}
async function load(): Promise<void> {
  const request = reads.begin();
  loading.value = true;
  error.value = '';
  try {
    const result = await coreAccount.consents();
    if (reads.current(request)) data.value = result;
  } catch (caught) {
    if (reads.current(request)) error.value = resolveErrorMessage(caught);
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
function review(definition: CoreConsentDefinition): void {
  if (busy.value || !definition.document) return;
  selected.value = definition;
  accepted.value = false;
  actionError.value = '';
}
async function grant(): Promise<void> {
  if (
    busy.value ||
    !accepted.value ||
    !selected.value?.document ||
    records.value.latest.get(selected.value.code)?.current
  )
    return;
  const request = actions.begin();
  busy.value = true;
  actionError.value = '';
  success.value = '';
  try {
    await coreAccount.grant(selected.value);
    if (!actions.current(request)) return;
    reviewOpen.value = false;
    success.value = 'coreProfile.granted';
    await load();
  } catch (caught) {
    if (!actions.current(request)) return;
    if (caught instanceof ApiError && caught.status === 409) {
      reviewOpen.value = false;
      actionError.value = t('coreProfile.documentChanged');
      await load();
    } else actionError.value = resolveErrorMessage(caught);
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
async function withdraw(): Promise<void> {
  if (busy.value || !withdrawal.value || !canWithdraw(withdrawal.value)) return;
  const request = actions.begin();
  busy.value = true;
  actionError.value = '';
  success.value = '';
  try {
    await coreAccount.withdraw(withdrawal.value.code);
    if (!actions.current(request)) return;
    withdrawal.value = null;
    success.value = 'coreProfile.withdrawn';
    await load();
  } catch (caught) {
    if (actions.current(request)) {
      actionError.value = resolveErrorMessage(caught);
      if (caught instanceof ApiError && caught.status === 404) {
        withdrawal.value = null;
        actionError.value = t('coreProfile.changedElsewhere');
        await load();
      }
    }
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
onMounted(load);
</script>
<template>
  <AppSettingsSection
    class="core-consents"
    :title="$t('coreProfile.consents')"
    :surface="false"
    :loading="loading"
    loading-variant="card"
    :loading-lines="5"
    :error="error"
    :empty="
      data && !cards.length && !records.history.length
        ? t('coreProfile.noPublishedConsents')
        : undefined
    "
    retry
    @retry="load"
  >
    <template #feedback>
      <p
        v-if="success"
        role="status"
      >
        {{ $t(success) }}
      </p>
      <p
        v-if="actionError && !reviewOpen && !withdrawal"
        role="alert"
      >
        {{ actionError }}
      </p>
    </template>
    <template v-if="data">
      <div
        v-if="cards.length"
        class="core-consents__grid app-card-grid app-card-grid--wide"
      >
        <AppCard
          v-for="{ definition, consent } in cards"
          :key="definition.code"
          :heading="title(definition)"
        >
          <template #status>
            <AppBadge :variant="consent?.current ? 'success' : 'neutral'">
              {{
                $t(
                  consent?.current
                    ? 'coreProfile.activeConsent'
                    : consent?.withdrawn_at
                      ? 'coreProfile.withdrawnConsent'
                      : consent
                        ? 'coreProfile.previousDocument'
                        : 'coreProfile.notGranted',
                )
              }}
            </AppBadge>
          </template>
          <p>{{ $t('coreProfile.version') }} {{ definition.current_document_version }}</p>
          <p v-if="consent">
            {{ $t('coreProfile.grantedAt') }}:
            {{ formatDateTime(consent.granted_at, locale) }}
            <template v-if="consent.document_version !== definition.current_document_version">
              · {{ $t('coreProfile.version') }} {{ consent.document_version }}
            </template>
          </p>
          <p v-if="!definition.document">{{ $t('coreProfile.documentNotPublished') }}</p>
          <template
            v-if="definition.document || canWithdraw(definition)"
            #actions
          >
            <AppButton
              v-if="definition.document"
              variant="secondary"
              :disabled="busy"
              @click="review(definition)"
            >
              {{ $t('coreProfile.readDocument') }}
            </AppButton>
            <AppButton
              v-if="canWithdraw(definition)"
              variant="danger"
              :disabled="busy"
              @click="
                withdrawal = definition;
                actionError = '';
              "
            >
              {{ $t('coreProfile.withdrawConsent') }}
            </AppButton>
          </template>
          <p v-if="consent?.withdrawn_at">
            {{ $t('coreProfile.withdrawnAt') }}:
            {{ formatDateTime(consent.withdrawn_at, locale) }}
          </p>
          <p v-if="consent && !definition.withdrawable">
            {{ $t('coreProfile.notWithdrawable') }}
          </p>
        </AppCard>
      </div>
      <AppCard
        v-if="records.history.length"
        :heading="$t('coreProfile.history')"
      >
        <ul>
          <li
            v-for="item in records.history"
            :key="item.id"
          >
            <strong>{{ item.consent_code }}</strong>
            · {{ item.document_version }} · {{ formatDateTime(item.granted_at, locale) }}
            <p v-if="item.withdrawn_at">
              {{ $t('coreProfile.withdrawnAt') }}: {{ formatDateTime(item.withdrawn_at, locale) }}
            </p>
            <p v-else>{{ $t('coreProfile.previousDocument') }}</p>
          </li>
        </ul>
      </AppCard>
    </template>
  </AppSettingsSection>
  <AppDialog
    v-model="reviewOpen"
    :title="selected?.document?.title ?? $t('coreProfile.consents')"
    :persistent="busy"
    size="l"
  >
    <div
      v-if="selected?.document"
      class="core-consents__review"
    >
      <p>{{ $t('coreProfile.version') }} {{ selected.current_document_version }}</p>
      <div class="core-consents__document">{{ selected.document.text }}</div>
      <template v-if="!records.latest.get(selected.code)?.current">
        <AppCheckbox
          id="core-consent-accepted"
          v-model="accepted"
          :label="$t('coreProfile.acknowledge')"
          :disabled="busy"
        />
        <AppButton
          :disabled="!accepted"
          :loading="busy"
          @click="grant"
        >
          {{ $t('coreProfile.grantConsent') }}
        </AppButton>
      </template>
      <p
        v-if="actionError"
        role="alert"
      >
        {{ actionError }}
      </p>
      <AppButton
        v-if="records.latest.get(selected.code)?.current"
        variant="secondary"
        @click="reviewOpen = false"
      >
        {{ $t('coreProfile.closeDocument') }}
      </AppButton>
    </div>
  </AppDialog>
  <AppConfirmDialog
    :model-value="withdrawal !== null"
    :title="$t('coreProfile.withdrawConsent')"
    :description="$t('coreProfile.withdrawHint', { title: withdrawal ? title(withdrawal) : '' })"
    :confirm-label="$t('coreProfile.withdrawConsent')"
    :busy="busy"
    danger
    @update:model-value="
      (value) => {
        if (!value) withdrawal = null;
      }
    "
    @confirm="withdraw"
  >
    <p
      v-if="actionError"
      role="alert"
    >
      {{ actionError }}
    </p>
  </AppConfirmDialog>
</template>
<style scoped>
.core-consents__review {
  display: grid;
  gap: var(--space-16);
}
.core-consents__document {
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-size: var(--type-body-large-size);
  font-weight: var(--type-body-large-weight);
  letter-spacing: var(--type-body-large-tracking);
  line-height: var(--type-body-large-line);
}
</style>
