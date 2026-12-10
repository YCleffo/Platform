<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { ChevronRight } from '@/shared/ui/icons';

export type AppSettingsSaveState = 'idle' | 'saving' | 'saved' | 'error';

interface Props {
  title: string;
  active: string;
  items: readonly AppTabItem[];
  label: string;
  /** Route for a section directory. Without it, render in-page tabs. */
  indexTo?: RouteLocationRaw;
  width?: AppPageWidth;
  headingLevel?: 1 | 2;
  titleClass?: string;
  titleVisuallyHidden?: boolean;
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
  titleVisuallyHidden: false,
  loading: false,
  error: null,
  errorKind: undefined,
  saveState: 'idle',
  saveMessage: undefined,
});

const emit = defineEmits<{ retry: []; 'update:active': [value: string] }>();
const { t } = useI18n();
const directory = computed(() => props.items.filter((item) => item.to && !item.disabled));
const isIndex = computed(
  () => !!props.indexTo && !props.items.some((item) => item.value === props.active),
);
const direction = ref('page-slide-left');
const transitioning = ref(false);
let previousSection: string | undefined;

watch(
  () => props.active,
  (_, previous) => {
    if (!props.indexTo) return;
    direction.value = isIndex.value ? 'page-slide-right' : 'page-slide-left';
    previousSection = isIndex.value ? previous : undefined;
    transitioning.value = true;
  },
);

function finishTransition(element: Element) {
  transitioning.value = false;
  const focused = document.activeElement;
  if (focused && focused !== document.body && !focused.hasAttribute('data-route-focus')) return;
  const target = isIndex.value
    ? ([...element.querySelectorAll<HTMLElement>('[data-settings-section-link]')].find(
        (link) => link.dataset.settingsSectionLink === previousSection,
      ) ?? element.querySelector<HTMLElement>('[data-settings-section-link]'))
    : element.querySelector<HTMLElement>('[data-page-back]');
  target?.focus({ preventScroll: true });
}

const showTabs = computed(() => {
  if (props.indexTo) return false;
  const [only] = props.items;
  return (
    only !== undefined &&
    (props.items.length > 1 ||
      only.disabled ||
      only.value !== props.active ||
      only.label !== props.title)
  );
});

const saveText = computed(() => {
  if (props.saveMessage) return props.saveMessage;
  if (props.saveState === 'saving') return t('common.saving');
  if (props.saveState === 'saved') return t('common.saved');
  if (props.saveState === 'error') return t('common.saveFailed');
  return '';
});
</script>

<template>
  <div
    class="app-settings-page-frame"
    :data-app-page-transition="transitioning ? '' : undefined"
  >
    <Transition
      :name="direction"
      :css="Boolean(props.indexTo)"
      mode="out-in"
      @after-enter="finishTransition"
    >
      <AppPage
        :key="props.indexTo ? props.active : undefined"
        class="app-settings-page"
        :width="props.width"
        :header-visually-hidden="isIndex && props.titleVisuallyHidden"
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
            :title-visually-hidden="props.titleVisuallyHidden"
            :back-to="isIndex ? undefined : props.indexTo"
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
          v-if="showTabs || props.saveState !== 'idle'"
          #navigation
        >
          <AppTabs
            v-if="showTabs"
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
        <AppCard
          v-if="isIndex"
          padding="tight"
        >
          <nav
            class="app-settings-page__directory"
            :aria-label="props.label"
          >
            <ul class="app-settings-page__sections">
              <li
                v-for="item in directory"
                :key="item.value"
                class="app-settings-page__section"
              >
                <RouterLink
                  :to="item.to!"
                  :data-settings-section-link="item.value"
                  class="app-settings-page__section-link"
                >
                  <span>{{ item.label }}</span>
                  <ChevronRight
                    :size="16"
                    aria-hidden="true"
                  />
                </RouterLink>
              </li>
            </ul>
          </nav>
        </AppCard>
        <slot v-else />
      </AppPage>
    </Transition>
  </div>
</template>

<style scoped>
.app-settings-page-frame {
  display: contents;
}

.app-settings-page-frame[data-app-page-transition] {
  display: block;
  overflow-x: clip;
}

.app-settings-page__sections {
  display: grid;
  margin: 0;
  padding: 0;
  list-style: none;
}

.app-settings-page__section + .app-settings-page__section {
  border-block-start: var(--control-stroke) solid var(--border);
}

.app-settings-page__section-link {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  min-block-size: max(var(--control-size-l), var(--action-touch-min));
  padding: var(--space-8) var(--space-12);
  color: var(--text-1);
  text-decoration: none;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-settings-page__section:first-child .app-settings-page__section-link {
  border-start-start-radius: var(--radius-control-m);
  border-start-end-radius: var(--radius-control-m);
}

.app-settings-page__section:last-child .app-settings-page__section-link {
  border-end-start-radius: var(--radius-control-m);
  border-end-end-radius: var(--radius-control-m);
}

.app-settings-page__section-link:hover,
.app-settings-page__section-link:focus-visible {
  background: var(--surface-hover);
}

.app-settings-page__section-link > svg {
  flex: none;
  color: var(--text-2);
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
</style>
