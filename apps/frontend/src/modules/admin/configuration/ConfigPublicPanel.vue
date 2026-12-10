<script setup lang="ts">
import { computed, ref } from 'vue';
import { coreConfiguration } from '@/shared/api/core/configuration';
import { useConfigCollection } from './useConfigCollection';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import ConfigValueView from './ConfigValueView.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
const search = ref('');
const collection = useConfigCollection(async () =>
  Object.entries(await coreConfiguration.publicSettings()).map(([key, value]) => ({ key, value })),
);
const { items, loading, ready, error } = collection;
const filtered = computed(() =>
  items.value.filter((row) =>
    row.key.toLocaleLowerCase().includes(search.value.toLocaleLowerCase()),
  ),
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
    <AppInput
      id="config-public-search"
      v-model="search"
      class="config-search"
      :label="$t('configuration.searchSettings')"
      type="search"
    />
    <p
      v-if="loading && !items.length"
      role="status"
    >
      {{ $t('common.loading') }}
    </p>
    <p
      v-else-if="!filtered.length && ready"
      class="config-note"
    >
      {{ $t('configuration.emptyPublic') }}
    </p>
    <div class="config-grid">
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
