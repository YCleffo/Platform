<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title: string;
  description?: string;
  width?: AppPageWidth;
  backTo?: RouteLocationRaw;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  error?: string | null;
  actionError?: string | null;
  submitting?: boolean;
  unsaved?: boolean;
  submitLabel?: string;
  cancelLabel?: string;
  cancelTo?: RouteLocationRaw;
  showActions?: boolean;
  showCancel?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  description: undefined,
  width: 'narrow',
  backTo: undefined,
  breadcrumbs: undefined,
  loading: false,
  error: null,
  actionError: null,
  submitting: false,
  unsaved: false,
  submitLabel: undefined,
  cancelLabel: undefined,
  cancelTo: undefined,
  showActions: true,
  showCancel: true,
});

const emit = defineEmits<{ submit: []; cancel: []; retry: [] }>();
const { t } = useI18n();
</script>

<template>
  <AppPage
    class="app-form-page"
    :width="props.width"
  >
    <template #header>
      <AppPageHeader
        :title="props.title"
        :description="props.description"
        :back-to="props.backTo"
        :breadcrumbs="props.breadcrumbs"
      >
        <template
          v-if="$slots.status"
          #status
        >
          <slot name="status" />
        </template>
        <template
          v-if="$slots.meta"
          #meta
        >
          <slot name="meta" />
        </template>
        <template
          v-if="$slots['header-actions']"
          #actions
        >
          <slot name="header-actions" />
        </template>
      </AppPageHeader>
    </template>

    <div
      v-if="props.loading"
      class="app-form-page__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <slot name="loading">
        <AppSkeleton
          variant="card"
          :lines="5"
        />
      </slot>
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
    <form
      v-else
      class="app-form-page__form"
      @submit.prevent="emit('submit')"
    >
      <p
        v-if="props.unsaved"
        class="app-form-page__unsaved"
        role="status"
      >
        {{ t('common.unsavedChanges') }}
      </p>
      <p
        v-if="props.actionError"
        class="app-form-page__error"
        role="alert"
      >
        {{ props.actionError }}
      </p>
      <div class="app-form-page__content">
        <slot />
      </div>
      <footer
        v-if="props.showActions"
        class="app-form-page__actions"
      >
        <slot name="actions">
          <AppButton
            v-if="props.showCancel && props.cancelTo"
            variant="secondary"
            :to="props.cancelTo"
          >
            {{ props.cancelLabel ?? t('common.cancel') }}
          </AppButton>
          <AppButton
            v-else-if="props.showCancel"
            variant="secondary"
            :disabled="props.submitting"
            @click="emit('cancel')"
          >
            {{ props.cancelLabel ?? t('common.cancel') }}
          </AppButton>
          <AppButton
            type="submit"
            :loading="props.submitting"
            :disabled="props.submitting"
          >
            {{ props.submitLabel ?? t('common.save') }}
          </AppButton>
        </slot>
      </footer>
    </form>
  </AppPage>
</template>

<style scoped>
.app-form-page__state,
.app-form-page__form,
.app-form-page__content {
  min-width: 0;
}

.app-form-page__form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-20);
}

.app-form-page__content {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-20);
}

.app-form-page__unsaved,
.app-form-page__error {
  margin: 0;
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-form-page__unsaved {
  color: var(--warning-text);
}

.app-form-page__error {
  color: var(--danger-text);
}

.app-form-page__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  align-items: center;
  gap: var(--space-8);
  padding-top: var(--space-16);
  border-top: 1px solid var(--border);
  transition: var(--theme-transition);
}

@media (max-width: 767px) {
  .app-form-page__actions {
    justify-content: stretch;
  }

  .app-form-page__actions :slotted(.app-button) {
    flex: 1 1 160px;
  }
}
</style>
