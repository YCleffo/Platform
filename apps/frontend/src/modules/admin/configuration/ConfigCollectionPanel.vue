<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ConfigValue } from '@/shared/api/core/configuration';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import ConfigEntryCard from './ConfigEntryCard.vue';
import ConfigValueView from './ConfigValueView.vue';
import './configuration.css';

export interface ConfigCollectionEntry {
  key: string;
  title: string;
  description?: string | null;
  value?: ConfigValue;
  badge?: { label: string; variant?: 'neutral' | 'success' | 'info' };
  metadata?: string;
  action?: 'edit' | 'details';
  removable?: boolean;
}

const props = withDefaults(
  defineProps<{
    title: string;
    description: string;
    searchId: string;
    searchLabel: string;
    emptyLabel: string;
    entries: readonly ConfigCollectionEntry[];
    canRead?: boolean;
    addLabel?: string;
    loading: boolean;
    ready: boolean;
    busy?: boolean;
    error?: unknown;
    uncertain?: boolean;
    saved?: boolean;
  }>(),
  { canRead: true },
);
const emit = defineEmits<{ add: []; refresh: []; details: [key: string]; remove: [key: string] }>();
const { t, locale } = useI18n();
const search = ref('');
const terms = computed(() => tableSearchTerms(search.value, locale.value));
const shown = computed(() =>
  props.entries.filter(({ key, title, description }) =>
    matchesTableSearch(terms.value, [key, title, description ?? ''], locale.value),
  ),
);
const empty = computed(() => props.ready && !shown.value.length);
const actionsDisabled = computed(() => !props.ready || props.busy || props.uncertain);
</script>

<template>
  <AppSettingsSection
    :title="title"
    :loading="canRead && loading && !entries.length"
    loading-variant="list"
    :empty="!canRead ? t('configuration.noRead') : empty && !terms.length ? emptyLabel : null"
    :search-empty="canRead && empty && terms.length ? t('workbench.noMatches') : null"
    @clear-search="search = ''"
  >
    <template
      v-if="canRead"
      #description
    >
      {{ description }}
    </template>
    <template
      v-if="canRead"
      #feedback
    >
      <AppToolbar
        :label="t('admin.actions')"
        inline-filters
        equal-filters
      >
        <template #filters>
          <AppSearchField
            :id="searchId"
            v-model="search"
            :label="searchLabel"
            header-search="local"
          />
        </template>
        <template #actions>
          <AppButton
            icon="restart"
            :label="t('configuration.refresh')"
            variant="secondary"
            :loading="loading"
            :disabled="busy"
            @click="emit('refresh')"
          />
          <AppButton
            v-if="addLabel"
            icon="plus"
            :label="addLabel"
            :disabled="actionsDisabled"
            @click="emit('add')"
          />
        </template>
      </AppToolbar>
      <p
        v-if="saved"
        role="status"
        class="app-notice app-notice--success"
      >
        {{ t('configuration.saved') }}
      </p>
      <p
        v-if="uncertain"
        role="alert"
        class="app-notice app-notice--warning"
      >
        {{ t('configuration.uncertain') }}
      </p>
      <AppErrorState
        v-if="error"
        :message="resolveErrorMessage(error)"
        compact
        retry
        @retry="emit('refresh')"
      />
    </template>
    <div
      v-if="shown.length"
      class="app-card-grid app-card-grid--wide"
    >
      <ConfigEntryCard
        v-for="entry in shown"
        :key="entry.key"
        :title="entry.title"
        :action="entry.action"
        :removable="entry.removable"
        :disabled="actionsDisabled"
        @details="emit('details', entry.key)"
        @remove="emit('remove', entry.key)"
      >
        <p
          v-if="entry.description"
          class="config-note"
        >
          {{ entry.description }}
        </p>
        <div
          v-if="entry.badge || entry.metadata"
          class="app-inline-actions"
        >
          <AppBadge
            v-if="entry.badge"
            :variant="entry.badge.variant"
            size="s"
          >
            {{ entry.badge.label }}
          </AppBadge>
          <p
            v-if="entry.metadata"
            class="config-note"
          >
            {{ entry.metadata }}
          </p>
        </div>
        <ConfigValueView
          v-if="entry.value !== undefined"
          :value="entry.value"
        />
      </ConfigEntryCard>
    </div>
  </AppSettingsSection>
</template>
