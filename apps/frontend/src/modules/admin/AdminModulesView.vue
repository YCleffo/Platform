<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreConfiguration, type CoreModule } from '@/shared/api/core/configuration';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { useAdminOperation } from './useAdminOperation';
import { useConfigCollection } from './configuration/useConfigCollection';
import ConfigSettingsPanel from './configuration/ConfigSettingsPanel.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import './configuration/configuration.css';
const { t, locale } = useI18n();
const auth = useAdminAuthStore();
const detailGuard = useAdminOperation();
const search = ref('');
const code = ref<string | null>(null);
const selected = ref<CoreModule | null>(null);
const metadata = computed(() => {
  const module = selected.value;
  if (!module) return [];
  return [
    { label: t('configuration.code'), value: module.code },
    { label: t('configuration.version'), value: module.version },
    { label: t('configuration.schemaVersion'), value: module.settingsSchemaVersion },
    {
      label: t('configuration.state'),
      value: t(module.enabled ? 'configuration.enabled' : 'configuration.disabled'),
    },
    {
      label: t('configuration.installedAt'),
      value: formatDateTime(module.installedAt, locale.value),
    },
  ];
});
const detailBusy = ref(false);
const detailError = ref<unknown>(null);
const confirm = ref(false);
const ack = ref(false);
const collection = useConfigCollection(
  () => coreConfiguration.modules(),
  () => {
    code.value = null;
    selected.value = null;
    confirm.value = false;
    detailGuard.begin();
    detailBusy.value = false;
    detailError.value = null;
  },
);
const { items, loading, ready, error, busy, actionError, uncertain, saved } = collection;
const canRead = computed(() => auth.can('core.modules.read'));
const canManage = computed(() => auth.can('core.modules.manage'));
const terms = computed(() => tableSearchTerms(search.value, locale.value));
const filtered = computed(() =>
  items.value.filter((m) => matchesTableSearch(terms.value, [m.code, m.name], locale.value)),
);
async function detail(value: string) {
  const op = detailGuard.begin();
  code.value = value;
  selected.value = null;
  detailError.value = null;
  detailBusy.value = true;
  try {
    const row = await coreConfiguration.module(value);
    if (detailGuard.current(op)) selected.value = row;
  } catch (e) {
    if (detailGuard.current(op)) detailError.value = e;
  } finally {
    if (detailGuard.current(op)) detailBusy.value = false;
  }
}
function back() {
  detailGuard.begin();
  code.value = null;
  selected.value = null;
  detailBusy.value = false;
  detailError.value = null;
  confirm.value = false;
}
async function refresh() {
  await collection.load();
  if (code.value && ready.value) await detail(code.value);
}
async function toggle() {
  if (!canManage.value || !selected.value || !ack.value) return;
  const row = selected.value;
  await collection.mutate(
    () => coreConfiguration.setModule(row.code, !row.enabled),
    (changed) => {
      selected.value = changed;
      confirm.value = false;
    },
  );
}
watch(
  canRead,
  (value) => {
    if (value) void collection.load();
    else {
      back();
      items.value = [];
      ready.value = false;
    }
  },
  { immediate: true },
);
</script>
<template>
  <section class="config-page">
    <AppPageHeader
      class="config-head"
      :title="selected?.name || $t('admin.modules')"
      size="m"
    >
      <template #actions>
        <div class="config-actions">
          <AppButton
            v-if="code"
            variant="secondary"
            :disabled="busy"
            @click="back"
          >
            {{ $t('configuration.backModules') }}
          </AppButton>
          <AppButton
            icon="restart"
            :label="$t('configuration.refresh')"
            v-if="canRead"
            variant="secondary"
            :loading="loading || detailBusy"
            :disabled="busy"
            @click="refresh"
          />
        </div>
      </template>
    </AppPageHeader>
    <p
      v-if="!canRead"
      class="config-note"
    >
      {{ $t('configuration.noRead') }}
    </p>
    <template v-else>
      <p
        v-if="saved"
        role="status"
        class="config-success"
      >
        {{ $t('configuration.saved') }}
      </p>
      <p
        v-if="uncertain"
        role="alert"
        class="config-error"
      >
        {{ $t('configuration.uncertain') }}
      </p>
      <AppErrorState
        v-if="error || detailError"
        :message="resolveErrorMessage(error || detailError)"
      />
      <template v-if="code">
        <p
          v-if="detailBusy"
          role="status"
        >
          {{ $t('common.loading') }}
        </p>
        <template v-if="selected">
          <article class="config-card">
            <p
              v-if="selected.description"
              class="config-note"
            >
              {{ selected.description }}
            </p>
            <AppMetadataList
              :items="metadata"
              :columns="3"
            />
            <AppButton
              v-if="canManage"
              :variant="selected.enabled ? 'danger' : 'primary'"
              :disabled="!ready || busy || uncertain"
              @click="
                ack = false;
                actionError = null;
                confirm = true;
              "
            >
              {{
                $t(selected.enabled ? 'configuration.disableModule' : 'configuration.enableModule')
              }}
            </AppButton>
          </article>
          <ConfigSettingsPanel
            :key="selected.code"
            :module-code="selected.code"
          />
        </template>
      </template>
      <template v-else>
        <AppSearchField
          id="config-module-search"
          v-model="search"
          :label="$t('configuration.searchModules')"
          header-search="local"
        />
        <AppContentState
          v-if="(loading && !items.length) || (!filtered.length && ready)"
          :loading="loading"
          loading-variant="list"
          :empty="terms.length ? null : $t('configuration.emptyModules')"
          :search-empty="terms.length ? $t('workbench.noMatches') : null"
          allow-global-search
          @clear-search="search = ''"
        />
        <div
          v-else
          class="config-grid"
        >
          <article
            v-for="row in filtered"
            :key="row.code"
            class="config-card"
          >
            <h3>{{ row.name }}</h3>
            <p class="config-note">{{ row.code }} · {{ row.version }}</p>
            <p>{{ $t(row.enabled ? 'configuration.enabled' : 'configuration.disabled') }}</p>
            <AppButton
              icon="external-link"
              :label="$t('configuration.openModule')"
              variant="secondary"
              :disabled="!ready || busy"
              @click="detail(row.code)"
            />
          </article>
        </div>
      </template>
    </template>
    <AppDialog
      v-model="confirm"
      :title="$t(selected?.enabled ? 'configuration.disableModule' : 'configuration.enableModule')"
      :persistent="busy"
    >
      <form
        class="config-form"
        @submit.prevent="toggle"
      >
        <p>{{ $t('configuration.moduleChangeHint', { name: selected?.name }) }}</p>
        <AppCheckbox
          id="config-module-ack"
          v-model="ack"
          :label="$t('configuration.changeAck')"
          :disabled="busy || uncertain"
        />
        <p
          v-if="actionError"
          role="alert"
          class="config-error"
        >
          {{ resolveErrorMessage(actionError) }}
        </p>
        <p
          v-if="uncertain"
          role="alert"
          class="config-error"
        >
          {{ $t('configuration.uncertain') }}
        </p>
        <div class="config-actions">
          <AppButton
            variant="secondary"
            :disabled="busy"
            @click="confirm = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            leading-icon="check"
            type="submit"
            :variant="selected?.enabled ? 'danger' : 'primary'"
            :loading="busy"
            :disabled="!ack || !ready || uncertain"
          >
            {{ $t('configuration.confirm') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>
  </section>
</template>
