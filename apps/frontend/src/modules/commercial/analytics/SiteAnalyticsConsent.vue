<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { publicAnalytics } from '@/core/api';
import type { PublicCounter } from '@/shared/api/commercial/siteAnalytics';
import { isRecord, isUuid } from '@/shared/api/guards';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';

const props = defineProps<{ page: string }>();
const { t, te } = useI18n();
const counters = ref<PublicCounter[]>([]);
const selected = ref<Record<string, boolean>>({});
const open = ref(false);
const saving = ref(false);
const failed = ref(false);
const frames = new Map<string, HTMLIFrameElement>();
const controller = new AbortController();
const storageKey = 'platform.site-analytics.consent.v1';
const choices = ref<
  Record<
    string,
    { revision: number; publication: string; id: string | null; expires: number; revoke?: string }
  >
>({});
let catalogRequest: AbortController | undefined;
let reviewedPage = '';
let expiry: ReturnType<typeof setTimeout> | undefined;
const active = computed(() =>
  counters.value.filter((counter) => {
    const choice = choices.value[counter.provider];
    return (
      choice?.revision === counter.revision &&
      choice.publication === counter.publication_id &&
      choice.expires > Date.now() &&
      choice.id !== null
    );
  }),
);
const showPrompt = computed(() =>
  counters.value.some((counter) => {
    const choice = choices.value[counter.provider];
    return (
      !choice ||
      choice.revoke !== undefined ||
      choice.revision !== counter.revision ||
      choice.publication !== counter.publication_id ||
      choice.expires <= Date.now()
    );
  }),
);

function providerName(code: string): string {
  return te(`analytics.site.providers.${code}`) ? t(`analytics.site.providers.${code}`) : code;
}

function restore() {
  const restored: typeof choices.value = {};
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(storageKey) ?? '{}');
    if (isRecord(stored)) {
      for (const [code, choice] of Object.entries(stored)) {
        if (
          isRecord(choice) &&
          Number.isSafeInteger(choice.revision) &&
          typeof choice.revision === 'number' &&
          isUuid(choice.publication) &&
          (choice.id === null || isUuid(choice.id)) &&
          typeof choice.expires === 'number' &&
          choice.expires > Date.now()
        ) {
          restored[code] = {
            revision: choice.revision,
            publication: choice.publication,
            id: choice.id,
            expires: choice.expires,
            ...(isUuid(choice.revoke) ? { revoke: choice.revoke } : {}),
          };
        }
      }
    }
  } catch {
    // Storage may be disabled. An unavailable choice never activates a counter.
  }
  choices.value = restored;
  selected.value = Object.fromEntries(active.value.map((counter) => [counter.provider, true]));
  clearTimeout(expiry);
  const next = Math.min(...Object.values(restored).map((choice) => choice.expires));
  if (Number.isFinite(next))
    expiry = setTimeout(restore, Math.min(2147483647, next - Date.now() + 1));
}

function storageChange(event: StorageEvent) {
  if (event.key === null || event.key === storageKey) restore();
}

function send(counter: PublicCounter) {
  if (reviewedPage !== props.page) return;
  frames.get(counter.provider)?.contentWindow?.postMessage(
    {
      provider: counter.provider,
      counter: counter.counter_id,
      page: props.page,
    },
    '*',
  );
}

function setFrame(provider: string, value: unknown) {
  if (value instanceof HTMLIFrameElement) frames.set(provider, value);
  else frames.delete(provider);
}
async function loadCounters() {
  catalogRequest?.abort();
  catalogRequest = new AbortController();
  const { signal } = catalogRequest;
  const page = props.page;
  reviewedPage = '';
  try {
    const { items } = await publicAnalytics.counters(signal);
    if (signal.aborted) return;
    counters.value = items.filter((counter) => counter.website === window.location.origin);
    reviewedPage = page;
    restore();
    active.value.forEach(send);
  } catch {
    if (!signal.aborted) counters.value = [];
  }
}
watch(() => props.page, loadCounters);

async function save(allow: boolean) {
  if (saving.value) return;
  saving.value = true;
  failed.value = false;
  const next = { ...choices.value };
  const { signal } = controller;
  const awaitingGrant: PublicCounter[] = [];
  try {
    for (const counter of counters.value) {
      const code = counter.provider;
      const previous = next[code];
      const enabled = allow && selected.value[code];
      if (enabled && active.value.includes(counter)) continue;
      const common = { revision: counter.revision, publication: counter.publication_id };
      const revoke = previous?.id ?? previous?.revoke;
      next[code] = {
        ...common,
        id: null,
        expires: Date.now() + 365 * 86400000,
        ...(revoke ? { revoke } : {}),
      };
      if (enabled) awaitingGrant.push(counter);
    }
    // Stop all affected frames before contacting the server, including in other tabs.
    choices.value = { ...next };
    localStorage.setItem(storageKey, JSON.stringify(next));
    for (const choice of Object.values(next)) {
      if (!choice.revoke) continue;
      await publicAnalytics.withdraw(choice.revoke);
      if (signal.aborted) return;
      delete choice.revoke;
      localStorage.setItem(storageKey, JSON.stringify(next));
    }
    for (const counter of awaitingGrant) {
      const id = crypto.randomUUID();
      const result = await publicAnalytics.grant(counter, id, signal);
      if (signal.aborted) return;
      next[counter.provider] = {
        ...next[counter.provider]!,
        id,
        expires: Date.parse(result.expires_at),
      };
    }
    if (signal.aborted) return;
    localStorage.setItem(storageKey, JSON.stringify(next));
    restore();
    open.value = false;
  } catch {
    if (!signal.aborted) failed.value = true;
  } finally {
    saving.value = false;
  }
}

onMounted(() => {
  window.addEventListener('storage', storageChange);
  void loadCounters();
});
onBeforeUnmount(() => {
  controller.abort();
  catalogRequest?.abort();
  clearTimeout(expiry);
  window.removeEventListener('storage', storageChange);
  frames.clear();
});
</script>

<template>
  <template v-if="counters.length">
    <iframe
      v-for="counter in active"
      :key="`${counter.provider}-${counter.revision}`"
      :ref="(value) => setFrame(counter.provider, value)"
      src="/metrics-frame.html"
      sandbox="allow-scripts"
      referrerpolicy="no-referrer"
      hidden
      :title="providerName(counter.provider)"
      @load="send(counter)"
    />
    <div class="site-analytics">
      <AppCard
        v-if="showPrompt"
        padding="compact"
      >
        <div class="site-analytics__notice">
          <p>{{ t('analytics.site.notice') }}</p>
          <div class="site-analytics__actions">
            <AppButton
              variant="secondary"
              :disabled="saving"
              @click="save(false)"
            >
              {{ t('analytics.site.decline') }}
            </AppButton>
            <AppButton
              :disabled="saving"
              @click="open = true"
            >
              {{ t('analytics.site.settings') }}
            </AppButton>
          </div>
          <AppErrorState
            v-if="failed"
            :message="t('analytics.site.saveFailed')"
            inline
          />
        </div>
      </AppCard>
      <AppButton
        v-else
        variant="secondary"
        size="s"
        @click="open = true"
      >
        {{ t('analytics.site.settings') }}
      </AppButton>
    </div>
    <AppDialog
      v-model="open"
      :title="t('analytics.site.settings')"
      :persistent="saving"
    >
      <div class="site-analytics__notice">
        <p>{{ t('analytics.site.consent') }}</p>
        <div
          v-for="counter in counters"
          :key="counter.provider"
          class="site-analytics__notice"
        >
          <AppCheckbox
            :id="`consent-${counter.provider}`"
            v-model="selected[counter.provider]"
            :disabled="saving"
            :label="providerName(counter.provider)"
          />
          <div class="site-analytics__actions">
            <AppButton
              v-for="document in ['consent', 'cookies']"
              :key="document"
              variant="text"
              :to="{ name: 'legal', params: { id: counter.publication_id, document } }"
              target="_blank"
              rel="noopener noreferrer"
            >
              {{ t(`analytics.site.${document}Link`) }}
            </AppButton>
          </div>
        </div>
        <AppErrorState
          v-if="failed"
          :message="t('analytics.site.saveFailed')"
          inline
        />
      </div>
      <template #footer>
        <AppButton
          :disabled="saving"
          variant="secondary"
          @click="save(false)"
        >
          {{ t('analytics.site.decline') }}
        </AppButton>
        <AppButton
          :loading="saving"
          @click="save(true)"
        >
          {{ t('analytics.site.confirm') }}
        </AppButton>
      </template>
    </AppDialog>
  </template>
</template>

<style scoped>
.site-analytics {
  position: fixed;
  inset-inline-end: var(--space-16);
  inset-block-end: calc(var(--space-16) + env(safe-area-inset-bottom));
  max-inline-size: min(28rem, calc(100vw - var(--space-32)));
  z-index: var(--z-sticky-header);
}
.site-analytics__notice {
  display: grid;
  gap: var(--space-12);
}
.site-analytics__notice p {
  margin: 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
}
.site-analytics__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
