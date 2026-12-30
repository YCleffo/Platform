<script setup lang="ts">
import { computed, inject, useSlots, watch } from 'vue';
import { matchedRouteKey, type RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { AppIcon, ChevronLeft } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppHelpButton from '@/shared/ui/actions/AppHelpButton.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';
import {
  registerPageHeading,
  shellPageBack,
  shellPageLabel,
  shellPageSummary,
} from './pageHeading';

interface Props {
  title: string;
  help?: string;
  icon?: string;
  backTo?: RouteLocationRaw;
  backLabel?: string;
  backAction?: boolean;
  backDisabled?: boolean;
  breadcrumbs?: readonly Breadcrumb[];
  headingLevel?: 1 | 2 | 3;
  titleClass?: string;
  titleVisuallyHidden?: boolean;
  /** A greeting or conversation name is content, not the navigation label. */
  keepTitleInPage?: boolean;
  size?: 's' | 'm' | 'l' | 'hero';
  inlineActions?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  help: undefined,
  icon: undefined,
  backTo: undefined,
  backLabel: undefined,
  backAction: false,
  backDisabled: false,
  breadcrumbs: undefined,
  headingLevel: 1,
  titleClass: undefined,
  titleVisuallyHidden: false,
  size: 'l',
  inlineActions: false,
});
const emit = defineEmits<{ back: [] }>();

const { t } = useI18n();
const slots = useSlots();
const summary = () => slots.summary?.() ?? [];
const shellSummary = inject(shellPageSummary, undefined);
const localSummary = computed(() => shellSummary?.value !== summary);
const shellLabel = inject(shellPageLabel, undefined);
const shellBack = inject(shellPageBack, undefined);
const back = computed(() =>
  props.backTo && !props.breadcrumbs?.length
    ? { to: props.backTo, label: props.backLabel, disabled: props.backDisabled }
    : undefined,
);
const localBack = computed(
  () => (props.backTo || props.backAction) && (!back.value || shellBack?.value !== back.value),
);
const register = inject(registerPageHeading, undefined);
if (register) {
  const routeRecord = inject(matchedRouteKey, undefined)?.value;
  const pageTitle = computed(() => props.title);
  watch(
    () => props.headingLevel === 1 && !props.keepTitleInPage,
    (primary, _previous, cleanup) => {
      if (primary) cleanup(register(pageTitle, routeRecord, summary, back));
    },
    { immediate: true },
  );
}
const hideTitle = computed(
  () =>
    props.titleVisuallyHidden ||
    (!props.keepTitleInPage &&
      props.headingLevel === 1 &&
      shellLabel?.value === props.title.trim()),
);
</script>

<template>
  <header
    class="app-page-header"
    :class="[
      `app-page-header--${props.size}`,
      {
        'app-page-header--inline': props.inlineActions,
        'visually-hidden':
          hideTitle &&
          !props.help &&
          !localBack &&
          !props.breadcrumbs?.length &&
          !$slots.actions &&
          !$slots.menu &&
          !$slots.status &&
          !$slots.description &&
          !($slots.summary && localSummary) &&
          !$slots.meta,
      },
    ]"
  >
    <div
      v-if="props.breadcrumbs?.length || localBack"
      class="app-page-header__navigation"
    >
      <AppBreadcrumbs
        v-if="props.breadcrumbs?.length"
        :items="[...props.breadcrumbs]"
      />
      <AppButton
        v-else
        class="app-page-header__back"
        data-page-back
        variant="ghost"
        size="s"
        :to="props.backTo"
        :disabled="props.backDisabled"
        @click="props.backAction && !props.backTo && emit('back')"
      >
        <ChevronLeft
          size="var(--icon-s)"
          aria-hidden="true"
        />
        {{ props.backLabel ?? t('common.back') }}
      </AppButton>
    </div>
    <div
      class="app-page-header__main"
      :class="{
        'visually-hidden':
          hideTitle &&
          !props.help &&
          !$slots.status &&
          !$slots.description &&
          !($slots.summary && localSummary) &&
          !$slots.meta &&
          !$slots.actions &&
          !$slots.menu,
      }"
    >
      <div
        class="app-page-header__identity"
        :class="{
          'visually-hidden':
            hideTitle &&
            !$slots.status &&
            !$slots.description &&
            !$slots.meta &&
            !($slots.summary && localSummary),
        }"
      >
        <span
          v-if="!hideTitle && (props.icon || $slots.icon)"
          class="app-page-header__icon"
        >
          <slot name="icon">
            <AppIcon
              v-if="props.icon"
              :name="props.icon"
              size="var(--icon-m)"
            />
          </slot>
        </span>
        <div class="app-page-header__copy">
          <div class="app-page-header__title-row">
            <component
              :is="`h${props.headingLevel}`"
              :class="[
                'app-page-header__title',
                props.titleClass,
                { 'visually-hidden': hideTitle },
              ]"
            >
              {{ props.title }}
            </component>
            <div
              v-if="$slots.status || ($slots.summary && localSummary)"
              class="app-page-header__status"
            >
              <slot name="status" />
              <slot
                v-if="localSummary"
                name="summary"
              />
            </div>
          </div>
          <div
            v-if="$slots.description"
            class="app-page-header__description"
          >
            <slot name="description" />
          </div>
          <div
            v-if="$slots.meta"
            class="app-page-header__meta"
          >
            <slot name="meta" />
          </div>
        </div>
      </div>
      <div
        v-if="$slots.actions || $slots.menu || props.help"
        class="app-page-header__actions"
      >
        <slot name="actions" />
        <slot name="menu" />
        <AppHelpButton
          v-if="props.help"
          :text="props.help"
          :context="props.title"
        />
      </div>
    </div>
  </header>
</template>

<style scoped>
.app-page-header {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
  min-width: 0;
}

.app-page-header__navigation {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-page-header__back {
  width: fit-content;
}

.app-page-header__main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  min-width: 0;
}

.app-page-header__identity {
  display: flex;
  align-items: flex-start;
  gap: var(--space-12);
  min-width: 0;
  flex: 1 1 280px;
}

.app-page-header--inline .app-page-header__main {
  flex-wrap: nowrap;
  gap: var(--space-8);
}

.app-page-header--inline .app-page-header__identity {
  flex-basis: 0;
}

.app-page-header--inline .app-page-header__actions {
  flex: 0 0 auto;
  width: auto;
  max-width: 50%;
  justify-content: flex-end;
}

.app-page-header__main:has(> .app-page-header__identity.visually-hidden)
  > .app-page-header__actions {
  margin-inline-start: auto;
}

.app-page-header__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: var(--control-h-s);
  height: var(--control-h-s);
  border-radius: var(--radius-control-s);
  background: var(--accent-soft);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-page-header__copy {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
  align-self: center;
}

.app-page-header__title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
}

.app-page-header__title {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--text-1);
  font-size: var(--type-h1-size);
  letter-spacing: var(--type-h1-tracking);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  transition: var(--theme-transition);
}

.app-page-header--hero .app-page-header__title {
  inline-size: min-content;
  max-inline-size: 100%;
  overflow-wrap: break-word;
  color: var(--accent-text);
  font-size: var(--type-hero-size);
  letter-spacing: var(--type-hero-tracking);
  line-height: var(--type-hero-line);
  font-weight: var(--type-hero-weight);
}

.app-page-header--hero .app-page-header__title::first-line {
  color: var(--text-1);
}

.app-page-header--m .app-page-header__title {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.app-page-header--s .app-page-header__title {
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  letter-spacing: var(--type-h3-tracking);
  font-weight: var(--type-h3-weight);
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  max-width: 100%;
}

.app-page-header__status {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
  min-width: 0;
}

.app-page-header__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-4) var(--space-16);
  min-width: 0;
}

.app-page-header__meta,
.app-page-header__description {
  color: var(--text-2);
  overflow-wrap: anywhere;
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  transition: var(--theme-transition);
}

.app-page-header__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  min-width: 0;
  max-width: 100%;
  margin-inline-start: auto;
}

@media (max-width: 767px) {
  .app-page-header__actions {
    width: 100%;
  }

  .app-page-header--inline .app-page-header__main {
    flex-wrap: wrap;
  }

  .app-page-header--inline .app-page-header__identity {
    flex-basis: min(100%, 10rem);
  }

  .app-page-header--inline .app-page-header__actions {
    flex: 0 1 auto;
    max-width: 100%;
  }
}

@media (min-width: 768px) {
  .app-page-header {
    gap: var(--space-12);
  }

  .app-page-header__main {
    gap: var(--space-16);
  }

  .app-page-header__actions {
    justify-content: flex-end;
  }
}
</style>
