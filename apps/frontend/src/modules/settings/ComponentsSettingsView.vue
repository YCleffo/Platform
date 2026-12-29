<script setup lang="ts">
import { LOCALE_NATIVE_NAMES } from '@/shared/i18n/locales';
import AppForm from '@/shared/ui/surfaces/AppForm.vue';
import { computed, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { TEXT_LIMITS } from '@/shared/validation/textLimits';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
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
import ComponentsTableExample from './ComponentsTableExample.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppMediaCarousel from '@/shared/ui/media/AppMediaCarousel.vue';
import { shortcutLabel } from '@/shared/navigation/shortcuts';
import { AppIcon, LayoutGrid, Pencil, Settings } from '@/shared/ui/icons';
import type { ContextMenuItem, DropdownOption } from '@/shared/ui/menus/types';

const { t } = useI18n();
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
const languages = [
  { value: 'ru', label: LOCALE_NATIVE_NAMES.ru },
  { value: 'en', label: LOCALE_NATIVE_NAMES.en },
  { value: 'de', label: 'Deutsch' },
  { value: 'es', label: 'Español' },
  { value: 'fr', label: 'Français' },
  { value: 'ja', label: '日本語' },
];
const sortableItems = ref(languages.map((row) => row.label));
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
  <AppPage
    embedded
    class="components-view"
  >
    <template #header>
      <AppPageHeader
        :title="$t('menus.demoTitle')"
        title-visually-hidden
        size="m"
      />
    </template>
    <ComponentsTableExample :languages="languages" />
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
        <AppForm
          id="demo-native-form"
          compact
          :show-actions="false"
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
        </AppForm>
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
              size="var(--icon-control)"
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
      <div class="app-field-stack">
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
  </AppPage>
</template>

<style scoped>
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
  width: var(--control-stroke);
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
  border: var(--control-stroke) dashed var(--border-strong);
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
