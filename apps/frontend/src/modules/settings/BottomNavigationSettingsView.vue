<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { maxBottomPages, useBottomNavigation } from '@/app/layouts/bottomNavigation';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSortableList from '@/shared/ui/fields/AppSortableList.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { RotateCw } from '@/shared/ui/icons';

const { t } = useI18n();
const list = ref<InstanceType<typeof AppSortableList>>();
const { items, names, available, customized, saved, save } = useBottomNavigation();
const options = computed(() =>
  available.value.map(({ routeName, label, icon }) => ({
    value: routeName,
    label,
    icon,
    disabled: names.value.includes(routeName)
      ? names.value.length === 1
      : names.value.length >= maxBottomPages,
  })),
);
const label = (name: string) => items.value.find((page) => page.routeName === name)?.label ?? '';
function updatePages(next: string | string[]) {
  if (Array.isArray(next)) save(next);
}
function reset() {
  save(null);
  list.value?.focusItem(0);
}
</script>

<template>
  <AppSettingsSection
    padding="tight"
    :title="t('bottomNavigation.title')"
    title-visually-hidden
  >
    <template #actions>
      <AppDropdown
        v-if="options.length"
        id="bottom-navigation-edit"
        :label="t('bottomNavigation.limit', { limit: maxBottomPages })"
        :options="options"
        :model-value="names"
        size="s"
        multiple
        @update:model-value="updatePages"
      >
        <template #summary>
          {{ names.length === 1 ? items[0]?.label : t('bottomNavigation.edit') }}
        </template>
      </AppDropdown>
      <AppIconButton
        v-if="customized"
        :label="t('bottomNavigation.reset')"
        size="s"
        @click="reset"
      >
        <RotateCw />
      </AppIconButton>
    </template>
    <p
      v-if="!items.length && !options.length"
      class="app-secondary-text"
      role="status"
    >
      {{ t('bottomNavigation.empty') }}
    </p>
    <template v-else>
      <AppSortableList
        v-if="names.length > 1"
        ref="list"
        plain
        :model-value="names"
        :item-label="label"
        :aria-label="t('bottomNavigation.title')"
        @update:model-value="save"
      />
      <p
        v-if="!saved"
        class="app-secondary-text"
        role="status"
      >
        {{ t('appearance.storageUnavailable') }}
      </p>
    </template>
  </AppSettingsSection>
</template>
