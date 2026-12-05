<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppSortableList from '@/shared/ui/fields/AppSortableList.vue';
import { AppIcon, LayoutGrid, Pencil, Settings } from '@/shared/ui/icons';
import type { DropdownOption, MenuItem } from '@/shared/ui/menus/types';

const { t } = useI18n();
const single = ref('ru');
const searchable = ref('en');
const multiple = ref<string[]>(['ru']);
const hierarchy = ref('');
const dialogValue = ref('ru');
const dialog = ref(false);
const dateExample = ref('2026-11-05');
const timeExample = ref('13:30');
const dateTimeExample = ref('2026-11-05T13:30');
const message = ref('');
const selectedExamples = ref([true, false]);
const allExamples = computed({
  get: () => selectedExamples.value.every(Boolean),
  set: (value: boolean) => {
    selectedExamples.value = [value, value];
  },
});
const someExamples = computed(() => selectedExamples.value.some(Boolean) && !allExamples.value);
const switchExample = ref(true);
const formName = ref('Changed');
const formUpdates = ref(true);
const notes = ref('Notes stay in the shared field shell.');
const sortableItems = ref(['Русский', 'English', 'Deutsch', 'Español', 'Français', '日本語']);
const languages = [
  { value: 'ru', label: 'Русский' },
  { value: 'en', label: 'English' },
  { value: 'de', label: 'Deutsch' },
  { value: 'es', label: 'Español' },
  { value: 'fr', label: 'Français' },
  { value: 'ja', label: '日本語' },
];
const options = computed<DropdownOption[]>(() => [
  ...languages,
  { value: 'disabled', label: t('menus.unavailable'), disabled: true },
]);
const tree = computed<DropdownOption[]>(() => [
  {
    value: 'tools',
    label: t('menus.tools'),
    icon: Settings,
    children: [
      {
        value: 'design',
        label: t('menus.design'),
        icon: Pencil,
        children: [
          { value: 'colors', label: t('menus.colors'), description: 'RGB · HEX' },
          { value: 'typography', label: t('menus.typography') },
        ],
      },
      {
        value: 'development',
        label: t('menus.development'),
        children: [
          { value: 'frontend', label: t('menus.frontend') },
          { value: 'backend', label: t('menus.backend') },
        ],
      },
    ],
  },
  { value: 'languages', label: t('menus.language'), icon: LayoutGrid, children: languages },
]);
const contextItems = computed<MenuItem[]>(() => [
  { id: 'group', kind: 'group', label: t('menus.context') },
  { id: 'message', label: t('menus.contextAction'), icon: Pencil },
  { id: 'separator', kind: 'separator', label: '' },
  {
    id: 'nested',
    label: t('menus.tools'),
    children: [{ id: 'nested-message', label: t('menus.contextAction') }],
  },
  { id: 'disabled', label: t('menus.unavailable'), disabled: true },
]);
</script>

<template>
  <div class="components-view">
    <header>
      <h2>{{ $t('menus.demoTitle') }}</h2>
      <p>{{ $t('menus.demoDescription') }}</p>
    </header>
    <div class="components-view__grid">
      <AppCard class="components-view__temporal">
        <h3>{{ $t('picker.example') }}</h3>
        <p>{{ $t('picker.hint') }}</p>
        <AppInput
          id="demo-date"
          v-model="dateExample"
          type="date"
          :label="$t('picker.date')"
          min="1900-01-01"
          max="2126-12-31"
        />
        <AppInput
          id="demo-time"
          v-model="timeExample"
          type="time"
          :label="$t('picker.time')"
        />
        <AppInput
          id="demo-datetime"
          v-model="dateTimeExample"
          type="datetime-local"
          :label="$t('picker.dateTime')"
        />
        <AppInput
          id="demo-disabled-date"
          model-value="2026-11-05"
          type="date"
          :label="$t('picker.disabled')"
          disabled
        />
        <AppInput
          id="demo-bounded-date"
          model-value="2026-11-05"
          type="date"
          :label="$t('picker.date')"
          min="2026-11-03"
          max="2026-11-06"
        />
        <AppInput
          id="demo-readonly-date"
          model-value="2026-11-05"
          type="date"
          :label="$t('picker.date')"
          readonly
        />
        <AppBreadcrumbs
          id="demo-breadcrumbs"
          :items="[
            { label: $t('nav.settings'), to: { name: 'settings' } },
            { label: $t('navigation.components'), to: { name: 'settings-components' } },
            { label: $t('picker.example') },
          ]"
        />
        <AppDisclosure :label="$t('picker.disclosure')">
          <p>{{ $t('picker.disclosureHint') }}</p>
        </AppDisclosure>
      </AppCard>
      <AppCard>
        <h3>{{ $t('controls.checkboxes') }}</h3>
        <p>{{ $t('controls.checkboxHint') }}</p>
        <div class="components-view__check-group">
          <AppCheckbox
            id="demo-check-all"
            v-model="allExamples"
            :indeterminate="someExamples"
            :label="$t('controls.selectAll')"
          />
          <div class="components-view__check-children">
            <AppCheckbox
              id="demo-check-first"
              v-model="selectedExamples[0]"
              :label="$t('controls.firstOption')"
            />
            <AppCheckbox
              id="demo-check-second"
              v-model="selectedExamples[1]"
              :label="$t('controls.secondOption')"
            />
          </div>
        </div>
        <AppCheckbox
          id="demo-check-disabled"
          :model-value="true"
          :label="$t('controls.unavailable')"
          disabled
        />
      </AppCard>
      <AppCard>
        <h3>{{ $t('controls.switches') }}</h3>
        <p>{{ $t('controls.switchHint') }}</p>
        <AppSwitch
          id="demo-switch"
          v-model="switchExample"
          :label="$t('controls.switchExample')"
          :description="$t('controls.switchDescription')"
        />
        <AppSwitch
          id="demo-switch-disabled"
          :model-value="false"
          :label="$t('controls.unavailable')"
          disabled
        />
      </AppCard>
      <AppCard>
        <h3>{{ $t('controls.sortable') }}</h3>
        <p>{{ $t('controls.sortableHint') }}</p>
        <AppSortableList
          id="demo-sortable"
          v-model="sortableItems"
        />
      </AppCard>
      <AppCard>
        <h3>{{ $t('controls.nativeForm') }}</h3>
        <p>{{ $t('controls.nativeFormHint') }}</p>
        <form
          id="demo-native-form"
          class="components-view__form"
        >
          <AppInput
            id="demo-form-name"
            v-model="formName"
            :label="$t('controls.formName')"
            name="username"
          />
          <AppSwitch
            id="demo-form-updates"
            v-model="formUpdates"
            :label="$t('controls.formUpdates')"
            name="updates"
          />
          <output
            id="demo-form-model"
            class="components-view__hint"
            for="demo-form-name demo-form-updates"
          >
            {{ $t('controls.formState') }}: {{ formName || '—' }} · {{ formUpdates ? 'on' : 'off' }}
          </output>
          <div class="components-view__form-actions">
            <AppButton
              id="demo-form-reset"
              type="reset"
              variant="secondary"
            >
              {{ $t('controls.resetForm') }}
            </AppButton>
          </div>
        </form>
      </AppCard>
      <AppCard
        id="demo-article-card"
        as="article"
      >
        <h3>{{ $t('controls.actions') }}</h3>
        <p>{{ $t('controls.actionHint') }}</p>
        <div class="components-view__actions">
          <AppButton id="demo-primary-button">{{ $t('controls.primaryAction') }}</AppButton>
          <AppButton
            id="demo-soft-button"
            variant="soft"
          >
            {{ $t('controls.softAction') }}
          </AppButton>
          <AppButton
            id="demo-secondary-button"
            variant="secondary"
          >
            {{ $t('controls.secondaryAction') }}
          </AppButton>
          <AppButton
            id="demo-ghost-button"
            variant="ghost"
          >
            {{ $t('controls.ghostAction') }}
          </AppButton>
          <AppButton
            id="demo-danger-button"
            variant="danger"
          >
            {{ $t('controls.dangerAction') }}
          </AppButton>
          <AppButton
            id="demo-xs-button"
            variant="soft"
            size="xs"
          >
            {{ $t('controls.compactAction') }}
          </AppButton>
          <AppButton
            id="demo-link-button"
            :to="{ name: 'settings' }"
            variant="soft"
          >
            {{ $t('controls.linkAction') }}
          </AppButton>
          <AppIconButton
            id="demo-icon-link"
            :to="{ name: 'settings' }"
            :label="$t('controls.iconActionLabel')"
            variant="secondary"
          >
            <AppIcon
              name="settings"
              :size="18"
            />
          </AppIconButton>
        </div>
        <h3>{{ $t('controls.badges') }}</h3>
        <p>{{ $t('controls.badgeHint') }}</p>
        <div class="components-view__actions">
          <AppBadge variant="primary">{{ $t('controls.primaryAction') }}</AppBadge>
          <AppBadge variant="neutral">{{ $t('controls.ghostAction') }}</AppBadge>
          <AppBadge variant="success">{{ $t('controls.secondaryAction') }}</AppBadge>
          <AppBadge variant="warning">{{ $t('controls.softAction') }}</AppBadge>
          <AppBadge variant="danger">{{ $t('controls.dangerAction') }}</AppBadge>
          <AppBadge variant="info">{{ $t('controls.compactAction') }}</AppBadge>
        </div>
        <AppInput
          id="demo-multiline"
          v-model="notes"
          :label="$t('controls.multiline')"
          :hint="$t('controls.multilineHint')"
          multiline
          :rows="3"
        />
      </AppCard>
    </div>
    <div class="components-view__grid">
      <AppCard>
        <label for="demo-single">{{ $t('menus.simple') }}</label>
        <AppDropdown
          id="demo-single"
          v-model="single"
          :label="$t('menus.simple')"
          :options="options"
        />
      </AppCard>
      <AppCard>
        <label for="demo-search">{{ $t('menus.searchable') }}</label>
        <AppDropdown
          id="demo-search"
          v-model="searchable"
          :label="$t('menus.searchable')"
          :options="options"
          searchable
          clearable
        />
      </AppCard>
      <AppCard>
        <label for="demo-multiple">{{ $t('menus.multiple') }}</label>
        <AppDropdown
          id="demo-multiple"
          v-model="multiple"
          :label="$t('menus.multiple')"
          :options="options"
          searchable
          multiple
          clearable
        />
      </AppCard>
      <AppCard>
        <label for="demo-hierarchy">{{ $t('menus.hierarchy') }}</label>
        <AppDropdown
          id="demo-hierarchy"
          v-model="hierarchy"
          :label="$t('menus.hierarchy')"
          :options="tree"
          searchable
          clearable
        >
          <template #footer>
            <p class="components-view__hint">{{ $t('menus.footer') }}</p>
          </template>
        </AppDropdown>
      </AppCard>
    </div>
    <AppContextMenu
      :items="contextItems"
      :label="$t('menus.context')"
      @select="message = $t('menus.contextDone')"
    >
      <div
        id="demo-context"
        class="components-view__context"
        tabindex="0"
        role="region"
        :aria-label="$t('menus.context')"
      >
        <h3>{{ $t('menus.context') }}</h3>
        <p>{{ $t('menus.contextHint') }}</p>
        <p role="status">{{ message }}</p>
      </div>
    </AppContextMenu>
    <AppButton
      id="demo-dialog-open"
      variant="secondary"
      @click="dialog = true"
    >
      {{ $t('menus.dialog') }}
    </AppButton>
    <AppDialog
      v-model="dialog"
      :title="$t('menus.dialogTitle')"
    >
      <AppDropdown
        id="demo-dialog"
        v-model="dialogValue"
        :label="$t('menus.language')"
        :options="options"
        searchable
      />
      <AppInput
        id="demo-dialog-date"
        v-model="dateTimeExample"
        type="datetime-local"
        :label="$t('picker.dateTime')"
      />
      <template #footer>
        <AppButton @click="dialog = false">{{ $t('common.close') }}</AppButton>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped>
.components-view {
  display: grid;
  gap: var(--space-24);
  min-width: 0;
}
.components-view h2 {
  font-size: var(--type-h2-size);
  font-weight: var(--type-h2-weight);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
}
.components-view h3 {
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
}
.components-view__check-group {
  position: relative;
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}
.components-view__check-group::before {
  content: '';
  position: absolute;
  inset-block-start: calc(var(--control-h-l) / 2 + 14px * var(--ui-density-scale, 1));
  inset-block-end: 0;
  inset-inline-start: 0;
  width: 1px;
  background: var(--border);
  pointer-events: none;
  transition: var(--theme-transition);
}
.components-view__check-children {
  padding-inline-start: var(--space-24);
}
.components-view p {
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
.components-view__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
  gap: var(--space-20);
  min-width: 0;
}
.components-view__grid .app-card {
  display: grid;
  align-content: start;
  gap: var(--space-12);
  min-width: 0;
}
.components-view__grid label {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
.components-view__context {
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  padding: var(--space-24);
  display: grid;
  gap: var(--space-12);
  transition: var(--theme-transition);
}
.components-view__hint {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  padding: var(--space-8);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.components-view__form {
  display: grid;
  gap: var(--space-16);
  min-width: 0;
}
.components-view__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}
.components-view__form-actions {
  display: flex;
  justify-content: flex-end;
}
</style>
