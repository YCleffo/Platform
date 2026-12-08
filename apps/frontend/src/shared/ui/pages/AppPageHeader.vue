<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { AppIcon, ChevronLeft } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBreadcrumbs from '@/shared/ui/navigation/AppBreadcrumbs.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title: string;
  description?: string;
  icon?: string;
  backTo?: RouteLocationRaw;
  backLabel?: string;
  breadcrumbs?: readonly Breadcrumb[];
  headingLevel?: 1 | 2;
  titleClass?: string;
  size?: 'm' | 'l';
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  icon: undefined,
  backTo: undefined,
  backLabel: undefined,
  breadcrumbs: undefined,
  headingLevel: 1,
  titleClass: undefined,
  size: 'l',
});

const { t } = useI18n();
</script>

<template>
  <header
    class="app-page-header"
    :class="`app-page-header--${props.size}`"
  >
    <div
      v-if="props.breadcrumbs?.length || props.backTo"
      class="app-page-header__navigation"
    >
      <AppBreadcrumbs
        v-if="props.breadcrumbs?.length"
        :items="[...props.breadcrumbs]"
      />
      <AppButton
        v-else-if="props.backTo"
        class="app-page-header__back"
        variant="ghost"
        size="s"
        :to="props.backTo"
      >
        <ChevronLeft
          :size="16"
          aria-hidden="true"
        />
        {{ props.backLabel ?? t('common.back') }}
      </AppButton>
    </div>
    <div class="app-page-header__main">
      <div class="app-page-header__identity">
        <span
          v-if="props.icon || $slots.icon"
          class="app-page-header__icon"
        >
          <slot name="icon">
            <AppIcon
              v-if="props.icon"
              :name="props.icon"
              :size="20"
            />
          </slot>
        </span>
        <div class="app-page-header__copy">
          <div class="app-page-header__title-row">
            <component
              :is="`h${props.headingLevel}`"
              :class="['app-page-header__title', props.titleClass]"
            >
              {{ props.title }}
            </component>
            <div
              v-if="$slots.status"
              class="app-page-header__status"
            >
              <slot name="status" />
            </div>
          </div>
          <p
            v-if="props.description"
            class="app-page-header__description"
          >
            {{ props.description }}
          </p>
          <div
            v-if="$slots.meta"
            class="app-page-header__meta"
          >
            <slot name="meta" />
          </div>
        </div>
      </div>
      <div
        v-if="$slots.actions || $slots.menu"
        class="app-page-header__actions"
      >
        <slot name="actions" />
        <slot name="menu" />
      </div>
    </div>
  </header>
</template>

<style scoped>
.app-page-header {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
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
  align-items: flex-start;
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

.app-page-header__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex: 0 0 auto;
  width: var(--control-h-l);
  height: var(--control-h-l);
  border-radius: var(--radius-control-m);
  background: var(--accent-soft);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.app-page-header__copy {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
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

.app-page-header--m .app-page-header__title {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
}

.app-page-header__status {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
  min-width: 0;
}

.app-page-header__description {
  max-width: 72ch;
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-page-header__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-4) var(--space-16);
  min-width: 0;
  color: var(--text-2);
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
}

@media (max-width: 767px) {
  .app-page-header__actions {
    width: 100%;
  }
}

@media (min-width: 768px) {
  .app-page-header {
    gap: var(--space-16);
  }

  .app-page-header__main {
    align-items: flex-start;
    gap: var(--space-20);
  }

  .app-page-header__actions {
    justify-content: flex-end;
  }
}
</style>
