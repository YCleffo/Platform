<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ChevronRight, Search } from '@/shared/ui/icons';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useAuthStore } from '@/core/auth/authStore';
import { useTheme } from '@/app/theme';
import { globalSearchLocation } from '@/shared/navigation/headerSearch';
import { matchesShortcut, shortcutAria } from '@/shared/navigation/shortcuts';
import { setLocale } from '@/shared/i18n';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppSearchOption from '@/shared/ui/fields/AppSearchOption.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { useOperationsCenter } from './useOperationsCenter';
import { useSearchOptions } from './useSearchOptions';
import { useWorkspaceAction } from './useWorkspaceAction';
import { buildStaticCommands, filterCommands, type CommandEntry } from './commandRegistry';

const router = useRouter();
const { t, locale } = useI18n();
const adminAuth = useAdminAuthStore();
const commercialAuth = useAuthStore();
const { toggleTheme } = useTheme();
const operations = useOperationsCenter();
const { run, confirmation, confirm, dismiss } = useWorkspaceAction(closePalette);

const paletteId = useId();
const query = ref('');

const open = computed({
  get: () => operations.commandPaletteOpen,
  set: (value: boolean) => {
    operations.commandPaletteOpen = value;
  },
});

const staticCommands = computed(() =>
  buildStaticCommands({
    isAdminAuthenticated: adminAuth.isAuthenticated,
    isCommercialAuthenticated: commercialAuth.isAuthenticated,
    can: (perm) => adminAuth.can(perm),
    educationEnabled: import.meta.env.VITE_EDUCATION_ENABLED === '1',
    t: (k) => t(k),
    toggleTheme,
    toggleLocale: () => setLocale(locale.value === 'ru' ? 'en' : 'ru'),
    openOperations: () => {
      operations.drawerOpen = true;
    },
  }),
);

const combinedCommands = computed<CommandEntry[]>(() => {
  const filtered = filterCommands(staticCommands.value, query.value);
  const searchCommand = staticCommands.value.find((command) => command.id === 'nav-search');
  if (!query.value.trim() || !searchCommand) return filtered;
  return [
    ...filtered.filter((command) => command.id !== searchCommand.id),
    { ...searchCommand, route: globalSearchLocation(query.value) },
  ];
});

const {
  activeIndex: selectedIndex,
  activeId: selectedOptionId,
  highlight: highlightOption,
  onKeydown: onInputKeydown,
} = useSearchOptions(() => combinedCommands.value, optionId, runCommand);

function closePalette(): void {
  open.value = false;
}

async function runCommand(cmd: CommandEntry): Promise<void> {
  if (cmd.actionCode) {
    await run({
      payload: { actionCode: cmd.actionCode },
      title: cmd.confirmTitle,
      description: cmd.confirmDescription,
      danger: cmd.dangerous,
    });
    return;
  }

  closePalette();
  if (cmd.run) {
    await cmd.run();
    return;
  }
  if (cmd.route) {
    await router.push(cmd.route);
  }
}

function optionId(index: number): string {
  return `${paletteId}-option-${index}`;
}

function onGlobalKeydown(event: KeyboardEvent): void {
  if (!event.repeat && !confirmation.value.modelValue && matchesShortcut(event, 'spotlight')) {
    event.preventDefault();
    open.value = !open.value;
    return;
  }
}

watch(open, (isOpen) => {
  if (!isOpen) query.value = '';
});

onMounted(() => {
  document.addEventListener('keydown', onGlobalKeydown);
});

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onGlobalKeydown);
});
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('workspace.paletteTitle')"
    size="full"
    data-testid="command-palette-dialog"
  >
    <template #header-content>
      <AppSearchField
        :id="`${paletteId}-query`"
        autofocus
        :model-value="query"
        class="cmd-palette__input"
        :placeholder="$t('workspace.palettePlaceholder')"
        :label="$t('workspace.palettePlaceholder')"
        role="combobox"
        :aria-controls="`${paletteId}-options`"
        :aria-activedescendant="selectedOptionId"
        :aria-expanded="combinedCommands.length > 0"
        aria-autocomplete="list"
        data-testid="command-palette-input"
        @update:model-value="query = $event"
        @keydown="onInputKeydown"
        :aria-keyshortcuts="shortcutAria('spotlight')"
      />
    </template>

    <div class="cmd-palette__body">
      <p
        v-if="combinedCommands.length === 0"
        class="cmd-palette__empty"
        role="status"
        data-testid="command-palette-empty"
      >
        {{ $t('workspace.paletteEmpty') }}
      </p>

      <div
        v-show="combinedCommands.length"
        :id="paletteId + '-options'"
        role="listbox"
        :aria-label="$t('workspace.paletteTitle')"
        class="cmd-palette__options"
      >
        <AppSearchOption
          v-for="(cmd, index) in combinedCommands"
          :id="optionId(index)"
          :key="cmd.id"
          :title="cmd.title"
          :description="cmd.subtitle"
          :query="query"
          :selected="selectedIndex === index"
          data-testid="command-palette-item"
          @highlight="highlightOption(index)"
          @select="runCommand(cmd)"
        >
          <template #icon>
            <component
              :is="cmd.id === 'nav-search' ? Search : ChevronRight"
              size="var(--icon-s)"
            />
          </template>
          <template
            v-if="cmd.dangerous"
            #badges
          >
            <AppBadge variant="danger">{{ $t('common.confirm') }}</AppBadge>
          </template>
        </AppSearchOption>
      </div>
    </div>
  </AppDialog>

  <AppConfirmDialog
    v-bind="confirmation"
    @update:model-value="dismiss"
    @confirm="confirm"
  />
</template>

<style scoped>
.cmd-palette__input {
  flex: 1;
  min-width: 0;
  max-width: 48rem;
  margin-inline: auto;
}

.cmd-palette__body {
  width: min(100%, 48rem);
  margin-inline: auto;
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
}

.cmd-palette__options {
  display: grid;
  gap: var(--space-4);
}

.cmd-palette__empty {
  padding: var(--space-16);
  text-align: center;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
