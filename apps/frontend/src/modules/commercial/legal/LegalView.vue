<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { commercialLegal } from '@/core/api';
import {
  documentCodes,
  type LegalDocumentCode,
  type LegalPublication,
  type PublicationSummary,
} from '@/shared/api/commercial/legal';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDate } from '@/shared/formatting/date';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const route = useRoute();
const { t, locale } = useI18n();
const id = computed(() => String(route.params.id || ''));
const code = computed<LegalDocumentCode>(() => {
  const value = String(route.params.document || '');
  return documentCodes.find((item) => item === value) ?? 'offer';
});
const items = ref<PublicationSummary[]>([]);
const publication = ref<LegalPublication | null>(null);
const document = computed(() => publication.value?.documents[code.value]);
const loading = ref(true);
const error = ref<string | null>(null);
let request: AbortController | undefined;

async function load(): Promise<void> {
  request?.abort();
  const controller = new AbortController();
  request = controller;
  const { signal } = controller;
  loading.value = true;
  error.value = null;
  publication.value = null;
  items.value = [];
  try {
    if (id.value) {
      const result = await commercialLegal.publication(id.value, locale.value, signal);
      if (!signal.aborted) publication.value = result;
    } else {
      const result = await commercialLegal.list(signal);
      if (!signal.aborted) items.value = result.items;
    }
  } catch (reason) {
    if (!signal.aborted) error.value = resolveErrorMessage(reason);
  } finally {
    if (!signal.aborted) loading.value = false;
  }
}
watch([id, locale], load, { immediate: true });
onBeforeUnmount(() => request?.abort());
</script>

<template>
  <AppPage
    width="standard"
    :loading="loading"
    :error="error"
    :empty="!id && !items.length ? t('billing.legalEmpty') : null"
    @retry="load"
  >
    <template #header>
      <AppPageHeader
        :title="document?.title ?? t('billing.legal')"
        :back-to="id ? { name: 'legal' } : { name: 'catalog' }"
        :back-label="id ? t('billing.allDocuments') : t('catalog.title')"
      >
        <template
          v-if="publication"
          #meta
        >
          {{ publication.seller.name }} ·
          {{ t('billing.published', { date: formatDate(publication.published_at, locale) }) }}
        </template>
      </AppPageHeader>
    </template>
    <AppPageSection
      v-for="item in items"
      :key="item.id"
      :title="item.seller.name"
    >
      <p>{{ item.seller.website }} · {{ item.seller.email }}</p>
      <AppButton
        :to="{ name: 'legal', params: { id: item.id, document: 'offer' } }"
        variant="secondary"
      >
        {{ t('billing.allDocuments') }}
      </AppButton>
    </AppPageSection>
    <template v-if="publication && document">
      <nav
        :aria-label="t('billing.legal')"
        class="legal__links"
      >
        <AppButton
          v-for="item in documentCodes"
          :key="item"
          :to="{ name: 'legal', params: { id, document: item } }"
          :variant="item === code ? 'primary' : 'secondary'"
          :aria-current="item === code ? 'page' : undefined"
        >
          {{ publication.documents[item].title }}
        </AppButton>
      </nav>
      <AppPageSection
        v-for="section in document.sections"
        :key="section.title"
        :title="section.title"
      >
        <p
          v-for="paragraph in section.paragraphs"
          :key="paragraph"
          class="legal__paragraph"
        >
          {{ paragraph }}
        </p>
      </AppPageSection>
    </template>
  </AppPage>
</template>

<style scoped>
.legal__links {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
.legal__paragraph {
  margin: 0;
  overflow-wrap: anywhere;
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-weight);
}
</style>
