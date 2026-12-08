<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';

export type AppSettingsSaveState = 'idle' | 'saving' | 'saved' | 'error';

interface Props {
  title: string;
  active: string;
  items: readonly AppTabItem[];
  label: string;
  width?: AppPageWidth;
  headingLevel?: 1 | 2;
  titleClass?: string;
  loading?: boolean;
  error?: string | null;
  errorKind?: AppErrorKind;
  saveState?: AppSettingsSaveState;
  saveMessage?: string;
}

const props = withDefaults(defineProps<Props>(), {
  width: 'standard',
  headingLevel: 1,
  titleClass: undefined,
  loading: false,
  error: null,
  errorKind: undefined,
  saveState: 'idle',
  saveMessage: undefined,
});

const emit = defineEmits<{ retry: []; 'update:active': [value: string] }>();
const { t } = useI18n();

const saveText = computed(() => {
  if (props.saveMessage) return props.saveMessage;
  if (props.saveState === 'saving') return t('common.saving');
  if (props.saveState === 'saved') return t('common.saved');
  if (props.saveState === 'error') return t('common.saveFailed');
  return '';
});
</script>

<template>
  <AppPage
    class="app-settings-page"
    :width="props.width"
    :loading="props.loading"
    :loading-lines="5"
    :error="props.error"
    :error-kind="props.errorKind"
    @retry="emit('retry')"
  >
    <template #header="{ blocked }">
      <AppPageHeader
        :title="props.title"
        :heading-level="props.headingLevel"
        :title-class="props.titleClass"
      >
        <template
          v-if="$slots.actions && !blocked"
          #actions
        >
          <slot name="actions" />
        </template>
        <template
          v-if="$slots.status && !blocked"
          #status
        >
          <slot name="status" />
        </template>
      </AppPageHeader>
    </template>
    <template
      v-if="props.items.length || props.saveState !== 'idle'"
      #navigation
    >
      <AppTabs
        v-if="props.items.length > 0"
        :model-value="props.active"
        :items="props.items"
        :label="props.label"
        @update:model-value="emit('update:active', $event)"
      />
      <p
        v-if="props.saveState !== 'idle'"
        class="app-settings-page__save"
        :class="`app-settings-page__save--${props.saveState}`"
        :role="props.saveState === 'error' ? 'alert' : 'status'"
      >
        {{ saveText }}
      </p>
    </template>
    <slot />
  </AppPage>
</template>

<style scoped>
.app-settings-page__save {
  margin: 0;
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-settings-page__save--saved {
  color: var(--success-text);
}

.app-settings-page__save--error {
  color: var(--danger-text);
}
</style>
