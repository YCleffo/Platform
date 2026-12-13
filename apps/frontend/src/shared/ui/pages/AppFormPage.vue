<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import type { AppErrorKind } from '@/shared/ui/feedback/AppErrorState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import type { AppPageWidth } from '@/shared/ui/pages/AppPage.vue';
import type { Breadcrumb } from '@/shared/navigation/breadcrumbs';

interface Props {
  title?: string;
  width?: AppPageWidth;
  backTo?: RouteLocationRaw;
  backLabel?: string;
  breadcrumbs?: readonly Breadcrumb[];
  loading?: boolean;
  error?: string | null;
  errorKind?: AppErrorKind;
  actionError?: string | null;
  submitting?: boolean;
  submitDisabled?: boolean;
  nativeValidation?: boolean;
  unsaved?: boolean;
  submitLabel?: string;
  submitIcon?: string;
  submitVariant?: 'primary' | 'danger';
  cancelLabel?: string;
  cancelTo?: RouteLocationRaw;
  showActions?: boolean;
  showCancel?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  title: undefined,
  width: 'narrow',
  backTo: undefined,
  backLabel: undefined,
  breadcrumbs: undefined,
  loading: false,
  error: null,
  errorKind: undefined,
  actionError: null,
  submitting: false,
  submitDisabled: false,
  nativeValidation: true,
  unsaved: false,
  submitLabel: undefined,
  submitIcon: 'check',
  submitVariant: 'primary',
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
    :loading="props.loading"
    :loading-lines="5"
    :error="props.error"
    :error-kind="props.errorKind"
    @retry="emit('retry')"
  >
    <template
      v-if="props.title"
      #header="{ blocked }"
    >
      <AppPageHeader
        :title="props.title"
        :back-to="props.backTo"
        :back-label="props.backLabel"
        :breadcrumbs="props.breadcrumbs"
      >
        <template
          v-if="$slots.description && !blocked"
          #description
        >
          <slot name="description" />
        </template>
        <template
          v-if="$slots.status && !blocked"
          #status
        >
          <slot name="status" />
        </template>
        <template
          v-if="$slots.meta && !blocked"
          #meta
        >
          <slot name="meta" />
        </template>
        <template
          v-if="$slots['header-actions'] && !blocked"
          #actions
        >
          <slot name="header-actions" />
        </template>
      </AppPageHeader>
    </template>

    <template
      v-if="$slots.loading"
      #loading
    >
      <slot name="loading" />
    </template>
    <form
      class="app-form-page__form"
      :novalidate="!props.nativeValidation"
      :aria-busy="props.submitting || undefined"
      @submit.prevent="!props.submitting && !props.submitDisabled && emit('submit')"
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
            :disabled="props.submitting"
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
            :leading-icon="props.submitIcon"
            :variant="props.submitVariant"
            :loading="props.submitting"
            :disabled="props.submitting || props.submitDisabled"
          >
            {{ props.submitLabel ?? t('common.save') }}
          </AppButton>
        </slot>
      </footer>
    </form>
  </AppPage>
</template>

<style scoped>
.app-form-page__form,
.app-form-page__content {
  min-width: 0;
}

.app-form-page__form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
}

.app-form-page__content {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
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
  border-top: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

@media (max-width: 767px) {
  .app-form-page__actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  }

  .app-form-page__actions > .app-button,
  .app-form-page__actions > :slotted(.app-button) {
    width: 100%;
  }
}
</style>
