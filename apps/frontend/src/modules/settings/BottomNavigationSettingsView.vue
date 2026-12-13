<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { maxBottomPages, useBottomNavigation } from '@/app/layouts/bottomNavigation';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppSortableList from '@/shared/ui/fields/AppSortableList.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import { RotateCw, X } from '@/shared/ui/icons';

const { t } = useI18n();
const list = ref<InstanceType<typeof AppSortableList>>();
const { items, names, available, customized, saved, save } = useBottomNavigation();
const options = computed(() =>
  available.value.map(({ routeName, label, icon }) => ({ value: routeName, label, icon })),
);
const label = (name: string) => items.value.find((page) => page.routeName === name)?.label ?? '';
function add(value: string | string[]) {
  if (typeof value !== 'string') return;
  save([...names.value, value]);
  list.value?.focusItem(names.value.length - 1);
}
function remove(index: number) {
  save(names.value.filter((_, position) => position !== index));
  list.value?.focusItem(Math.min(index, names.value.length - 1));
}
function reset() {
  save(null);
  list.value?.focusItem(0);
}
</script>

<template>
  <AppSettingsSection :title="t('bottomNavigation.title')">
    <template #actions>
      <AppIconButton
        :label="t('bottomNavigation.reset')"
        :disabled="!customized"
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
      <p class="app-secondary-text">{{ t('bottomNavigation.hint', { limit: maxBottomPages }) }}</p>
      <AppSortableList
        ref="list"
        :model-value="names"
        :item-label="label"
        :aria-label="t('bottomNavigation.title')"
        @update:model-value="save"
      >
        <template #leading="{ index }">
          <component
            :is="items[index]?.icon"
            size="var(--icon-m)"
            aria-hidden="true"
          />
        </template>
        <template #actions="{ item, index }">
          <AppIconButton
            :label="t('bottomNavigation.remove', { page: label(item) })"
            :disabled="names.length === 1"
            @click="remove(index)"
          >
            <X />
          </AppIconButton>
        </template>
      </AppSortableList>
      <AppDropdown
        v-if="options.length && names.length < maxBottomPages"
        id="bottom-navigation-add"
        :label="t('bottomNavigation.add')"
        :placeholder="t('bottomNavigation.add')"
        :options="options"
        model-value=""
        @update:model-value="add"
      />
      <p
        v-else-if="options.length"
        class="app-secondary-text"
      >
        {{ t('bottomNavigation.full') }}
      </p>
      <p
        class="app-secondary-text"
        role="status"
      >
        {{ t(saved ? 'appearance.savedLocally' : 'appearance.storageUnavailable') }}
      </p>
    </template>
  </AppSettingsSection>
</template>
