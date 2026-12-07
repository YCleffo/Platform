<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminResourceConfigs } from './adminConfigs';
import AdminResourceView from './AdminResourceView.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';

type RegistryKind = 'representation' | 'erasure' | 'incident' | 'distribution';

const { t } = useI18n();
const configs = useAdminResourceConfigs();
const kinds: Array<{ key: RegistryKind; config: string }> = [
  { key: 'representation', config: 'representations' },
  { key: 'erasure', config: 'erasureCases' },
  { key: 'incident', config: 'privacyIncidents' },
  { key: 'distribution', config: 'distributionConsents' },
];
const tab = ref<RegistryKind>('representation');
const tabs = computed(() =>
  kinds.map((item) => ({
    ...item,
    label: t('workbench.groups.' + item.key),
    hint: t('workbench.hints.' + item.key),
    resource: configs.value[item.config],
  })),
);
const active = computed(() => tabs.value.find((item) => item.key === tab.value) ?? tabs.value[0]);
const tabItems = computed<AppTabItem[]>(() =>
  tabs.value.map((item) => ({ value: item.key, label: item.label })),
);
function selectTab(value: string): void {
  tab.value = value as RegistryKind;
}
</script>

<template>
  <section class="privacy-registry">
    <header class="privacy-registry__head">
      <h2>{{ $t('admin.privacyRegistry') }}</h2>
      <p>{{ $t('admin.privacyRegistrySubtitle') }}</p>
    </header>
    <AppTabs
      :model-value="tab"
      :items="tabItems"
      :label="t('admin.privacyRegistry')"
      @update:model-value="selectTab"
    />
    <p
      v-if="active"
      class="privacy-registry__hint"
    >
      {{ active.hint }}
    </p>
    <AdminResourceView
      v-if="active?.resource"
      :key="active.key"
      :config="active.resource"
    />
  </section>
</template>

<style scoped>
.privacy-registry {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}
.privacy-registry__head h2 {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--text-1);
  transition: var(--theme-transition);
}
.privacy-registry__head p {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.privacy-registry__hint {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
</style>
