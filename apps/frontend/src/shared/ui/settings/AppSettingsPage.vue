<script setup lang="ts">
import { computed, provide, ref, useId, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { appScrollContainer } from '@/shared/navigation/appScroll';
import AppScrollRail from '@/shared/ui/surfaces/AppScrollRail.vue';
import { flatCardElevation } from '@/shared/ui/surfaces/cardElevation';
import AppSettingsDirectory from './AppSettingsDirectory.vue';

export type AppSettingsSaveState = 'idle' | 'saving' | 'saved' | 'error';

interface Props {
  title: string;
  active: string;
  items: readonly AppTabItem[];
  label: string;
  /** Route for the directory. Its outlet exposes the first section on desktop. */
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
const desktop = useMediaQuery('(min-width: 768px)');
const split = computed(() => Boolean(props.indexTo && desktop.value && directory.value.length));
provide(flatCardElevation, split);
const panelId = useId();
const viewport = ref<HTMLElement | null>(null);
const page = ref<InstanceType<typeof AppPage> | null>(null);
const pageContent = computed<HTMLElement | null>(() => page.value?.$el ?? null);
const isIndex = computed(
  () => !!props.indexTo && !props.items.some((item) => item.value === props.active),
);
const directoryOnly = computed(() => isIndex.value && !split.value);
const activeSection = computed(() =>
  split.value && isIndex.value ? directory.value[0]?.value : props.active,
);
const pageTitle = computed(() =>
  split.value && isIndex.value ? (directory.value[0]?.label ?? props.title) : props.title,
);
const direction = ref('page-slide-left');
const transitioning = ref(false);
const transitionKey = ref(0);
let previousSection: string | undefined;

watch(
  () => props.active,
  (next, previous) => {
    if (!props.indexTo) return;
    if (split.value) {
      const position = (value: string) =>
        Math.max(
          0,
          directory.value.findIndex((item) => item.value === value),
        );
      const from = position(previous);
      const to = position(next);
      if (from === to) return;
      direction.value = to > from ? 'page-slide-up' : 'page-slide-down';
    } else {
      direction.value = isIndex.value ? 'page-slide-right' : 'page-slide-left';
      previousSection = isIndex.value ? previous : undefined;
    }
    transitioning.value = true;
    transitionKey.value += 1;
  },
);

function startTransition() {
  if (transitioning.value) appScrollContainer()?.scrollTo({ top: 0, behavior: 'instant' });
}

function finishTransition(element: Element) {
  transitioning.value = false;
  if (split.value) return;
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
    :class="{ 'app-settings-page-frame--split': split }"
    :data-app-page-transition="transitioning ? '' : undefined"
  >
    <AppSettingsDirectory
      v-if="split"
      class="app-settings-page-frame__sidebar"
      :items="directory"
      :label="props.label"
      :active="activeSection"
      persistent
    />
    <div class="app-settings-page-frame__workspace">
      <div
        :id="split ? panelId : undefined"
        ref="viewport"
        class="app-settings-page-frame__content"
        :data-app-scroll-panel="split ? '' : undefined"
        :tabindex="split ? -1 : undefined"
        :role="split ? 'region' : undefined"
        :aria-label="split ? pageTitle : undefined"
      >
        <Transition
          :name="direction"
          mode="out-in"
          @before-enter="startTransition"
          @after-enter="finishTransition"
        >
          <AppPage
            :key="transitionKey"
            ref="page"
            class="app-settings-page"
            :width="split ? 'full' : props.width"
            :header-visually-hidden="
              (split || isIndex) && props.titleVisuallyHidden && !$slots.actions && !$slots.status
            "
            :loading="props.loading"
            :loading-lines="5"
            :error="props.error"
            :error-kind="props.errorKind"
            @retry="emit('retry')"
          >
            <template #header="{ blocked }">
              <AppPageHeader
                :title="pageTitle"
                :heading-level="props.headingLevel"
                :title-class="props.titleClass"
                :title-visually-hidden="props.titleVisuallyHidden"
                :back-to="split || isIndex ? undefined : props.indexTo"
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
            <AppSettingsDirectory
              v-if="directoryOnly"
              :items="directory"
              :label="props.label"
            />
            <slot v-else />
          </AppPage>
        </Transition>
      </div>
      <AppScrollRail
        v-if="split"
        :viewport="viewport"
        :content="pageContent"
        :controls="panelId"
        :label="pageTitle"
      />
    </div>
  </div>
</template>

<style scoped>
.app-settings-page-frame {
  display: contents;
}

.app-settings-page-frame__workspace,
.app-settings-page-frame__content {
  display: contents;
}

.app-settings-page-frame:not(.app-settings-page-frame--split)[data-app-page-transition] {
  display: block;
  overflow-x: clip;
}

.app-settings-page-frame--split {
  display: grid;
  grid-template-columns: clamp(11rem, 20%, 20rem) minmax(0, 1fr);
  grid-template-rows: minmax(0, 1fr);
  column-gap: var(--gap-blocks);
  block-size: max(0px, var(--app-layout-content-block-size));
}

.app-settings-page-frame__sidebar {
  align-self: start;
  max-block-size: 100%;
  min-inline-size: 0;
  overflow-y: auto;
}

.app-settings-page-frame--split .app-settings-page-frame__workspace {
  display: grid;
  grid-template-columns: minmax(0, 1fr) var(--space-16);
  gap: var(--space-8);
  min-inline-size: 0;
  min-block-size: 0;
}

.app-settings-page-frame--split .app-settings-page-frame__content {
  display: block;
  min-inline-size: 0;
  min-block-size: 0;
  scrollbar-width: none;
  outline: none;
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
