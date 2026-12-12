<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { coreConfiguration } from '@/shared/api/core/configuration';
import ConfigCollectionPanel, { type ConfigCollectionEntry } from './ConfigCollectionPanel.vue';
import { useConfigCollection } from './useConfigCollection';

const { t } = useI18n();
const collection = useConfigCollection<ConfigCollectionEntry>(async () =>
  Object.entries(await coreConfiguration.publicSettings()).map(([key, value]) => ({
    key,
    title: key,
    value,
  })),
);
const { items, loading, ready, error, load } = collection;
void load();
</script>

<template>
  <ConfigCollectionPanel
    :title="t('configuration.publicConfig')"
    :description="t('configuration.publicHint')"
    search-id="config-public-search"
    :search-label="t('configuration.searchSettings')"
    :empty-label="t('configuration.emptyPublic')"
    :entries="items"
    :loading="loading"
    :ready="ready"
    :error="error"
    @refresh="load"
  />
</template>
