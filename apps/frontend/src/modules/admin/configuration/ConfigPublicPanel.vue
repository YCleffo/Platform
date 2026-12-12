<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { coreConfiguration } from '@/shared/api/core/configuration';
import { useConfigCollection } from './useConfigCollection';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import ConfigValueView from './ConfigValueView.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
const { locale } = useI18n();
const search = ref('');
const terms = computed(() => tableSearchTerms(search.value, locale.value));
const collection = useConfigCollection(async () =>
  Object.entries(await coreConfiguration.publicSettings()).map(([key, value]) => ({ key, value })),
);
const { items, loading, ready, error } = collection;
const filtered = computed(() =>
  items.value.filter((row) => matchesTableSearch(terms.value, [row.key], locale.value)),
);
void collection.load();
</script>
<template>
  <section class="config-page">
    <AppPageHeader
      class="config-head"
      :title="$t('configuration.publicConfig')"
      :help="$t('configuration.publicHint')"
      title-visually-hidden
      :heading-level="2"
      size="m"
    >
      <template #actions>
        <AppButton
          icon="restart"
          :label="$t('configuration.refresh')"
          variant="secondary"
          :loading="loading"
          @click="collection.load"
        />
      </template>
    </AppPageHeader>
    <AppErrorState
      v-if="error"
      :message="resolveErrorMessage(error)"
    />
    <AppSearchField
      id="config-public-search"
      v-model="search"
      :label="$t('configuration.searchSettings')"
      header-search="local"
    />
    <AppContentState
      v-if="(loading && !items.length) || (!filtered.length && ready)"
      :loading="loading"
      loading-variant="list"
      :empty="terms.length ? null : $t('configuration.emptyPublic')"
      :search-empty="terms.length ? $t('workbench.noMatches') : null"
      allow-global-search
      @clear-search="search = ''"
    />
    <div
      v-else
      class="config-grid"
    >
      <AppCard
        v-for="row in filtered"
        :key="row.key"
        class="config-card"
        as="article"
        padding="compact"
      >
        <h3>{{ row.key }}</h3>
        <ConfigValueView :value="row.value" />
      </AppCard>
    </div>
  </section>
</template>
