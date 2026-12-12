<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { TEXT_LIMITS } from '@/shared/validation/textLimits';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppHelpButton from '@/shared/ui/actions/AppHelpButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRange from '@/shared/ui/fields/AppRange.vue';
import AppSwitch from '@/shared/ui/fields/AppSwitch.vue';
import AppSortableList from '@/shared/ui/fields/AppSortableList.vue';
import AppDataTable, {
  type AppDataTableColumn,
  type AppDataTableSort,
} from '@/shared/ui/data/AppDataTable.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppMediaCarousel from '@/shared/ui/media/AppMediaCarousel.vue';
import { tableRowCommand } from '@/shared/ui/data/tableCommands';
import { useCopyTableValues } from '@/shared/ui/data/useCopyTableValues';
import { useTableRowClipboard } from '@/shared/ui/data/useTableRowClipboard';
import { shortcutLabel } from '@/shared/navigation/shortcuts';
import { useToast } from '@/shared/composables/useToast';
import { AppIcon, Copy, LayoutGrid, Pencil, Settings } from '@/shared/ui/icons';
import type { ContextMenuItem, DropdownOption, MenuItem } from '@/shared/ui/menus/types';

const { t } = useI18n();
const toast = useToast();
const copyTableValues = useCopyTableValues();
const demoGrid = useTemplateRef<HTMLDivElement>('demoGrid');
const carouselItems = [
  { id: 'icon', src: '/platform-icon-512.png', name: 'Platform', kind: 'image' },
  { id: 'maskable', src: '/platform-maskable-512.png', name: 'Platform PWA', kind: 'image' },
] as const;

watch(
  demoGrid,
  (grid, _previous, cleanup) => {
    if (!grid) return;
    const cards = Array.from(grid.children) as HTMLElement[];

    const pack = () => {
      const style = getComputedStyle(grid);
      const row = parseFloat(style.getPropertyValue('--demo-row-size'));
      const gap = parseFloat(style.columnGap);
      // Let CSS place cards in source order. Only their vertical spans need measuring.
      const spans = cards.map((card) =>
        Math.ceil((card.getBoundingClientRect().height + gap) / row),
      );
      cards.forEach((card, index) => {
        const span = `span ${spans[index]}`;
        if (card.style.gridRowEnd !== span) card.style.gridRowEnd = span;
      });
    };

    pack();
    grid.classList.add('components-view__grid--packed');
    const observer = new ResizeObserver(pack);
    cards.forEach((card) => observer.observe(card, { box: 'border-box' }));
    cleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);

const single = ref('ru');
const searchable = ref('en');
const multiple = ref<string[]>(['ru']);
const hierarchy = ref('');
const dialogValue = ref('ru');
const dialog = ref(false);
const dateExample = ref('2026-11-05');
const timeExample = ref('13:30');
const dateTimeExample = ref('2026-11-05T13:30');
const countExample = ref(1);
const decimalExample = ref(0.5);
const rangeExample = ref(50);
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
const editedFormName = ref<string>();
const formName = computed({
  get: () => editedFormName.value ?? t('controls.formExampleName'),
  set: (value: string) => (editedFormName.value = value),
});
const formUpdates = ref(true);
const editedNotes = ref<string>();
const notes = computed({
  get: () => editedNotes.value ?? t('controls.notesExample'),
  set: (value: string) => (editedNotes.value = value),
});
const sortableItems = ref(['Русский', 'English', 'Deutsch', 'Español', 'Français', '日本語']);
const languages = [
  { value: 'ru', label: 'Русский' },
  { value: 'en', label: 'English' },
  { value: 'de', label: 'Deutsch' },
  { value: 'es', label: 'Español' },
  { value: 'fr', label: 'Français' },
  { value: 'ja', label: '日本語' },
];
const tableSort = ref<AppDataTableSort | null>(null);
const tableQuery = ref('');
const tableFilter = ref('all');
const tableSelecting = ref(false);
const tableSelected = ref<Array<string | number>>([]);
const tableLanguages = ref(languages.slice(0, 3).map((row) => ({ ...row, id: row.value })));
type TableLanguage = (typeof tableLanguages.value)[number];
const tableEditOpen = ref(false);
const tableDeleteOpen = ref(false);
const tableDraft = ref<TableLanguage>({ id: '', label: '', value: '' });
const rowToDelete = ref<TableLanguage | null>(null);
let nextDemoRow = 0;
const rowClipboard = useTableRowClipboard({
  rows: tableLanguages,
  key: (row) => row.id,
  snapshot: (row) => ({ ...row }),
  clone: (row) => ({ ...row, id: `new-language-${++nextDemoRow}` }),
});
const tableFilters = computed(() => [
  { value: 'all', label: t('controls.adaptiveTableAllLanguages') },
  ...tableLanguages.value.map(({ id, label }) => ({ value: id, label })),
]);
const tableColumns = computed<AppDataTableColumn<TableLanguage>[]>(() => [
  { key: 'label', label: t('menus.language'), sortable: true, mobile: 'primary' },
  { key: 'value', label: t('configuration.code'), sortable: true, mobile: 'secondary' },
]);
const tableRows = computed(() =>
  tableLanguages.value.filter((row) => tableFilter.value === 'all' || row.id === tableFilter.value),
);
function setTableSelection(active: boolean): void {
  tableSelecting.value = active;
  tableSelected.value = [];
}

async function copyTableCodes(): Promise<void> {
  const selected = new Set(tableSelected.value);
  await copyTableValues(
    tableRows.value.filter((row) => selected.has(row.id)).map((row) => row.value),
  );
}
const canSaveTableRow = computed(() =>
  Boolean(tableDraft.value.label.trim() && tableDraft.value.value.trim()),
);

function editTableRow(row: TableLanguage): void {
  tableDraft.value = { ...row };
  tableEditOpen.value = true;
}

function createTableRow(): void {
  tableDraft.value = { id: '', label: '', value: '' };
  tableEditOpen.value = true;
}

function saveTableRow(): void {
  if (!canSaveTableRow.value) return;
  const { id, label, value } = tableDraft.value;
  const row = {
    id: id || `new-language-${++nextDemoRow}`,
    label: label.trim(),
    value: value.trim(),
  };
  if (id) {
    tableLanguages.value = tableLanguages.value.map((item) => (item.id === id ? row : item));
  } else {
    tableLanguages.value = [...tableLanguages.value, row];
    tableFilter.value = 'all';
    tableQuery.value = '';
  }
  tableEditOpen.value = false;
  toast.success(t('dataTable.rowSaved'));
}

function askToDeleteTableRow(row: TableLanguage): void {
  rowToDelete.value = row;
  tableDeleteOpen.value = true;
}

function demoTableMenu(row: TableLanguage): readonly ContextMenuItem[] {
  return [
    tableRowCommand('edit', t),
    tableRowCommand('duplicate', t),
    { id: 'clipboard-divider', kind: 'separator', label: '' },
    tableRowCommand('copy', t),
    tableRowCommand('cut', t),
    tableRowCommand('paste', t, !rowClipboard.canPaste(row)),
    { id: 'delete-divider', kind: 'separator', label: '' },
    tableRowCommand('delete', t),
  ];
}

function runDemoTableCommand(item: MenuItem, row: TableLanguage): void {
  if (item.id === 'edit') editTableRow(row);
  if (item.id === 'delete') askToDeleteTableRow(row);
  if (item.id === 'copy' || item.id === 'cut') {
    rowClipboard[item.id](row);
    toast.success(t(item.id === 'copy' ? 'dataTable.rowCopied' : 'dataTable.rowCut'));
  }
  if (
    (item.id === 'duplicate' && rowClipboard.duplicate(row)) ||
    (item.id === 'paste' && rowClipboard.paste(row))
  ) {
    tableSort.value = null;
    tableFilter.value = 'all';
    toast.success(t(item.id === 'duplicate' ? 'dataTable.rowDuplicated' : 'dataTable.rowPasted'));
  }
}

async function deleteTableRow(): Promise<void> {
  const id = rowToDelete.value?.id;
  if (!id || !tableLanguages.value.some((row) => row.id === id)) return;
  tableLanguages.value = tableLanguages.value.filter((row) => row.id !== id);
  if (tableFilter.value === id) tableFilter.value = 'all';
  tableDeleteOpen.value = false;
  await nextTick();
  toast.success(t('dataTable.rowDeleted'));
  document.getElementById('demo-table-filter')?.focus({ preventScroll: true });
}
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
const contextItems = computed<ContextMenuItem[]>(() => [
  { id: 'group', kind: 'group', label: t('menus.context') },
  { id: 'message', label: t('menus.contextAction'), icon: Pencil },
  { id: 'separator', kind: 'separator', label: '' },
  {
    id: 'nested',
    label: t('menus.tools'),
    icon: 'settings',
    children: [{ id: 'nested-message', label: t('menus.contextAction'), icon: Pencil }],
  },
  { id: 'disabled', label: t('menus.unavailable'), icon: 'lock', disabled: true },
]);
</script>

<template>
  <div class="components-view">
    <AppPageHeader
      :title="$t('menus.demoTitle')"
      title-visually-hidden
      size="m"
    />
    <AppPageSection
      :title="$t('controls.adaptiveTable')"
      :help="$t('controls.adaptiveTableHint')"
    >
      <AppDataTable
        id="demo-adaptive-list"
        v-model:query="tableQuery"
        v-model:sort="tableSort"
        :columns="tableColumns"
        :rows="tableRows"
        :label="$t('controls.adaptiveTable')"
        :empty="$t('controls.adaptiveTableEmpty')"
        :row-menu="demoTableMenu"
        local-search
        local-sort
        local-pagination
        animated-selection
        :selectable="tableSelecting"
        :selected="tableSelected"
        :row-selection-label="(row) => t('dataTable.selectRow', { row: row.label })"
        :toolbar-selection="{
          active: tableSelecting,
          count: tableSelected.length,
          options: [{ value: 'copy.codes', label: t('dataTable.copyCodes'), icon: Copy }],
        }"
        @update:selection="setTableSelection"
        @update:selected="tableSelected = $event"
        @exit-selection="setTableSelection(false)"
        @bulk-action="copyTableCodes"
        @row-command="runDemoTableCommand"
        row-key="id"
        mobile-layout="accordion"
      >
        <template #filters>
          <AppDropdown
            id="demo-table-filter"
            v-model="tableFilter"
            :options="tableFilters"
            :label="$t('menus.language')"
          />
        </template>
        <template #toolbar-actions="{ compact }">
          <AppButton
            :icon="compact ? undefined : 'plus'"
            :leading-icon="compact ? 'plus' : undefined"
            :label="compact ? undefined : $t('admin.create')"
            @click="createTableRow"
          >
            <template v-if="compact">{{ $t('admin.create') }}</template>
          </AppButton>
        </template>
      </AppDataTable>
    </AppPageSection>
    <AppDialog
      v-model="tableEditOpen"
      :title="$t(tableDraft.id ? 'controls.adaptiveTableEditTitle' : 'admin.create')"
      size="s"
    >
      <form
        id="demo-table-edit-form"
        class="components-view__dialog-fields"
        @submit.prevent="saveTableRow"
      >
        <AppInput
          id="demo-table-edit-name"
          v-model="tableDraft.label"
          :label="$t('menus.language')"
          maxlength="64"
          required
          autofocus
        />
        <AppInput
          id="demo-table-edit-code"
          v-model="tableDraft.value"
          :label="$t('configuration.code')"
          maxlength="20"
          required
        />
      </form>
      <template #footer="{ requestClose }">
        <AppButton
          variant="secondary"
          @click="requestClose"
        >
          {{ $t('common.cancel') }}
        </AppButton>
        <AppButton
          form="demo-table-edit-form"
          type="submit"
          :disabled="!canSaveTableRow"
        >
          {{ $t('common.save') }}
        </AppButton>
      </template>
    </AppDialog>
    <AppConfirmDialog
      v-model="tableDeleteOpen"
      :title="$t('controls.adaptiveTableDeleteRow', { name: rowToDelete?.label ?? '' })"
      :confirm-label="$t('controls.adaptiveTableDeleteAction')"
      danger
      @confirm="deleteTableRow"
    />
    <div
      ref="demoGrid"
      class="components-view__grid"
    >
      <AppSettingsSection
        class="components-view__temporal"
        :title="$t('picker.example')"
        :help="$t('picker.hint')"
      >
        <div class="components-view__temporal-fields">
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
              { label: $t('navigation.components'), to: { name: 'dev-components' } },
              { label: $t('picker.example') },
            ]"
          />
          <AppDisclosure :label="$t('picker.disclosure')">
            <p>{{ $t('picker.disclosureHint') }}</p>
          </AppDisclosure>
        </div>
      </AppSettingsSection>
      <AppPageSection
        :title="$t('controls.checkboxes')"
        :help="$t('controls.checkboxHint')"
      >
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
      </AppPageSection>
      <AppPageSection
        :title="$t('controls.switches')"
        :help="$t('controls.switchHint')"
      >
        <AppSwitch
          id="demo-switch"
          v-model="switchExample"
          :label="$t('controls.switchExample')"
        />
        <AppSwitch
          id="demo-switch-disabled"
          :model-value="false"
          :label="$t('controls.unavailable')"
          disabled
        />
      </AppPageSection>
      <AppPageSection
        :title="$t('controls.sortable')"
        :help="
          $t('controls.sortableHint', {
            up: shortcutLabel('sortUp'),
            down: shortcutLabel('sortDown'),
          })
        "
      >
        <AppSortableList
          id="demo-sortable"
          v-model="sortableItems"
        />
      </AppPageSection>
      <AppPageSection
        :title="$t('controls.nativeForm')"
        :help="$t('controls.nativeFormHint')"
      >
        <form
          id="demo-native-form"
          class="components-view__form"
        >
          <AppInput
            id="demo-form-name"
            v-model="formName"
            :label="$t('controls.formName')"
            :maxlength="TEXT_LIMITS.name"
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
            {{
              $t('controls.formState', {
                name: formName || '—',
                updates: $t(formUpdates ? 'common.enabled' : 'common.disabled'),
              })
            }}
          </output>
          <AppButton
            id="demo-form-reset"
            type="reset"
            variant="secondary"
            block
          >
            {{ $t('controls.resetForm') }}
          </AppButton>
        </form>
      </AppPageSection>
      <AppPageSection
        id="demo-number-controls"
        :title="$t('controls.numberControls')"
      >
        <div class="components-view__number-fields">
          <AppInput
            id="demo-counter"
            v-model="countExample"
            :label="$t('controls.counter')"
            type="number"
            min="0"
            max="10"
            stepper
          />
          <AppInput
            id="demo-decimal"
            v-model="decimalExample"
            :label="$t('controls.decimalNumber')"
            type="number"
            min="0"
            max="2"
            step="0.25"
            stepper
          />
          <AppRange
            id="demo-stepped-range"
            v-model="rangeExample"
            :label="$t('controls.steppedRange')"
            :min="0"
            :max="100"
            :step="10"
            :default-value="50"
            suffix="%"
          />
        </div>
      </AppPageSection>
      <AppPageSection
        id="demo-article-card"
        as="article"
        :title="$t('controls.actions')"
        :help="`${$t('controls.actionHint')} ${$t('controls.badgeHint')} ${$t('controls.multilineHint')}`"
      >
        <div class="components-view__actions">
          <AppButton
            id="demo-primary-button"
            class="components-view__action"
          >
            {{ $t('controls.primaryAction') }}
          </AppButton>
          <AppButton
            id="demo-soft-button"
            class="components-view__action"
            variant="soft"
          >
            {{ $t('controls.softAction') }}
          </AppButton>
          <AppButton
            id="demo-secondary-button"
            class="components-view__action"
            variant="secondary"
          >
            {{ $t('controls.secondaryAction') }}
          </AppButton>
          <AppButton
            id="demo-ghost-button"
            class="components-view__action"
            variant="ghost"
          >
            {{ $t('controls.ghostAction') }}
          </AppButton>
          <AppButton
            id="demo-danger-button"
            class="components-view__action"
            variant="danger"
          >
            {{ $t('controls.dangerAction') }}
          </AppButton>
          <AppButton
            id="demo-xs-button"
            class="components-view__action"
            variant="soft"
            size="xs"
          >
            {{ $t('controls.compactAction') }}
          </AppButton>
        </div>
        <div class="components-view__linked-actions">
          <AppButton
            id="demo-link-button"
            :to="{ name: 'settings' }"
            variant="soft"
            block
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
        <div
          class="components-view__actions"
          role="group"
          :aria-label="$t('controls.badges')"
        >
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
          :maxlength="TEXT_LIMITS.note"
          multiline
          ruled
          :rows="3"
        />
      </AppPageSection>
      <AppCard>
        <AppDropdown
          id="demo-single"
          show-label
          v-model="single"
          :label="$t('menus.simple')"
          :options="options"
        />
      </AppCard>
      <AppCard>
        <AppDropdown
          id="demo-search"
          show-label
          v-model="searchable"
          :label="$t('menus.searchable')"
          :options="options"
          searchable
          clearable
        />
      </AppCard>
      <AppCard>
        <AppDropdown
          id="demo-multiple"
          show-label
          v-model="multiple"
          :label="$t('menus.multiple')"
          :options="options"
          searchable
          multiple
          clearable
        />
      </AppCard>
      <AppCard>
        <AppDropdown
          id="demo-hierarchy"
          show-label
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
      <AppContextMenu
        id="demo-context"
        as="section"
        class="components-view__context"
        tabindex="0"
        :aria-label="$t('menus.context')"
        :items="contextItems"
        :label="$t('menus.context')"
        @select="message = $t('menus.contextDone')"
      >
        <div class="components-view__context-heading">
          <h2>{{ $t('menus.context') }}</h2>
          <AppHelpButton
            :text="$t('menus.contextHint', { shortcut: shortcutLabel('contextMenu') })"
            :context="$t('menus.context')"
          />
        </div>
        <p
          v-if="message"
          role="status"
        >
          {{ message }}
        </p>
      </AppContextMenu>
      <AppCard>
        <AppButton
          id="demo-dialog-open"
          variant="secondary"
          block
          @click="dialog = true"
        >
          {{ $t('menus.dialog') }}
        </AppButton>
      </AppCard>
    </div>
    <AppPageSection :title="$t('media.carousel')">
      <AppMediaCarousel
        :items="carouselItems"
        thumbnails
        loop
      />
    </AppPageSection>
    <AppDialog
      v-model="dialog"
      :title="$t('menus.dialogTitle')"
    >
      <div class="components-view__dialog-fields">
        <AppDropdown
          id="demo-dialog"
          v-model="dialogValue"
          :label="$t('menus.language')"
          :options="options"
          searchable
          show-label
        />
        <AppInput
          id="demo-dialog-date"
          v-model="dateTimeExample"
          type="datetime-local"
          :label="$t('picker.dateTime')"
        />
      </div>
    </AppDialog>
  </div>
</template>

<style scoped>
.components-view {
  display: grid;
  gap: var(--space-24);
  min-width: 0;
}
.components-view__dialog-fields {
  display: grid;
  gap: var(--space-12);
}
.components-view h2 {
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
}
.components-view__temporal-fields,
.components-view__number-fields {
  display: grid;
  gap: var(--space-12);
  min-width: 0;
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
  inset-block-start: calc(var(--control-size-l) / 2 + var(--space-12));
  inset-block-end: 0;
  inset-inline-start: 0;
  width: 1px;
  background: var(--border);
  pointer-events: none;
  transition: var(--theme-transition);
}
.components-view__check-children {
  display: grid;
  gap: var(--space-8);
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
  --demo-columns: 5;
  --demo-gap: var(--space-20);
  --demo-row-size: 4px;
  display: grid;
  grid-template-columns: repeat(
    auto-fill,
    minmax(
      min(
        100%,
        max(272px, calc((100% - (var(--demo-columns) - 1) * var(--demo-gap)) / var(--demo-columns)))
      ),
      1fr
    )
  );
  align-items: start;
  gap: var(--demo-gap);
  min-width: 0;
}
.components-view__grid--packed {
  grid-auto-rows: var(--demo-row-size);
  row-gap: 0;
  /* A span includes the gap after its card, except at the end of the grid. */
  margin-block-end: calc(-1 * var(--demo-gap));
}
.components-view__context {
  border: 1px dashed var(--border-strong);
  border-radius: var(--radius-card-m);
  background: var(--surface);
  padding: var(--pad-card-default);
  display: grid;
  gap: var(--space-12);
  transition: var(--theme-transition);
}
.components-view__context-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}
@media (max-width: 767px) {
  .components-view__context {
    padding: var(--pad-card-compact);
  }
}
.components-view__hint {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  padding: var(--space-8);
  color: var(--text-2);
  min-width: 0;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}
.components-view__form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}
.components-view__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}
.components-view__action {
  flex: 1 1 8em;
}
.components-view__linked-actions {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--space-8);
}
</style>
