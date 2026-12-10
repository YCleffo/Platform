<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { ref } from 'vue';
import { educationApi } from './api';
import { useEducationResource, useEducationError } from './resources';
import { useEducationI18n } from './i18n';
import MaterialList from './MaterialList.vue';
const { t } = useEducationI18n();
const issue = useEducationError();
const offset = ref(0);
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.files(org, offset.value, undefined, signal),
  [offset],
);
</script>
<template>
  <AppCollectionPage
    class="edu-page-title"
    :title="t('education.materials')"
    title-visually-hidden
    :loading="loading && !data"
    :error="error ? issue(error) : null"
    :empty="data && !data.items.length ? t('education.noMaterials') : null"
    mode="offset"
    :offset="offset"
    :limit="50"
    :has-more="data?.nextOffset !== null && data?.nextOffset !== undefined"
    :show-pagination="Boolean(data)"
    @update:offset="offset = $event"
    @prev="offset = Math.max(0, offset - 50)"
    @next="offset = data?.nextOffset ?? offset + 50"
    @retry="refresh"
  >
    <template #header-actions>
      <AppButton
        to="/materials/upload"
        variant="primary"
      >
        {{ t('education.uploadMaterials') }}
      </AppButton>
    </template>
    <MaterialList
      v-if="data"
      :page="data"
      hide-pagination
      @refresh="refresh"
    />
  </AppCollectionPage>
</template>
