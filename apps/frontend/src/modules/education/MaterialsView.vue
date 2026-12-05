<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { ref } from 'vue';
import { educationApi } from './api';
import { useEducationResource } from './resources';
import { useEducationI18n } from './i18n';
import EducationState from './EducationState.vue';
import MaterialList from './MaterialList.vue';
const { t } = useEducationI18n();
const offset = ref(0);
const { data, loading, error, refresh } = useEducationResource(
  (org, signal) => educationApi.files(org, offset.value, undefined, signal),
  [offset],
);
</script>
<template>
  <section>
    <header class="edu-page-title">
      <div>
        <h1>{{ t('education.materials') }}</h1>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          to="/materials/upload"
          variant="primary"
        >
          {{ t('education.uploadMaterials') }}
        </AppButton>
      </div>
    </header>
    <EducationState
      :loading="loading"
      :error="error"
      variant="list"
      @retry="refresh"
    />
    <MaterialList
      v-if="data"
      :page="data"
      @more="(value) => (offset = value)"
      @refresh="refresh"
    />
    <AppButton
      v-if="offset"
      type="button"
      @click="offset = Math.max(0, offset - 50)"
      variant="soft"
    >
      {{ t('education.back') }}
    </AppButton>
  </section>
</template>
