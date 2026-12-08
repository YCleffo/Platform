<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';

export type AppSettingsSaveState = 'idle' | 'saving' | 'saved' | 'error';

interface Props {
  title: string;
  description?: string;
  active: string;
  items: readonly AppTabItem[];
  label: string;
  width?: AppPageWidth;
  headingLevel?: 1 | 2;
  titleClass?: string;
  loading?: boolean;
  error?: string | null;
  saveState?: AppSettingsSaveState;
  saveMessage?: string;
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  width: 'standard',
  headingLevel: 1,
  titleClass: undefined,
  loading: false,
  error: null,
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
  >
    <template #header>
      <AppPageHeader
        :title="props.title"
        :description="props.description"
        :heading-level="props.headingLevel"
        :title-class="props.titleClass"
      >
        <template
          v-if="$slots.actions"
          #actions
        >
          <slot name="actions" />
        </template>
        <template
          v-if="$slots.status"
          #status
        >
          <slot name="status" />
        </template>
      </AppPageHeader>
    </template>
    <AppTabs
      v-if="props.items.length > 0"
      :model-value="props.active"
      :items="props.items"
      :label="props.label"
      class="app-settings-page__navigation"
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
    <div
      v-if="props.loading"
      class="app-settings-page__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <AppSkeleton
        variant="card"
        :lines="5"
      />
    </div>
    <AppErrorState
      v-else-if="props.error"
      :message="props.error"
    >
      <AppButton
        variant="secondary"
        @click="emit('retry')"
      >
        {{ t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <slot v-else />
  </AppPage>
</template>

<style scoped>
.app-settings-page__navigation {
  min-width: 0;
}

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

.app-settings-page__state {
  min-width: 0;
}
</style>
