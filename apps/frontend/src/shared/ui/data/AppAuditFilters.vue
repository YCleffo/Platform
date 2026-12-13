<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';

export type AuditOutcomeFilter = '' | 'success' | 'failure' | 'denied';
const props = defineProps<{
  includeDenied?: boolean;
  disabled?: boolean;
  canReset: boolean;
  error?: string;
}>();
const outcome = defineModel<AuditOutcomeFilter>('outcome', { required: true });
const emit = defineEmits<{ apply: []; reset: [] }>();
const { t } = useI18n();
const outcomes = computed(() => [
  { value: '', label: t('common.all') },
  { value: 'success', label: t('audit.success') },
  { value: 'failure', label: t('audit.failure') },
  ...(props.includeDenied ? [{ value: 'denied', label: t('audit.denied') }] : []),
]);
function choose(value: string) {
  if (
    value === '' ||
    value === 'success' ||
    value === 'failure' ||
    (props.includeDenied && value === 'denied')
  )
    outcome.value = value;
}
</script>

<template>
  <form
    :aria-label="t('audit.filters')"
    @submit.prevent="!disabled && emit('apply')"
  >
    <AppToolbar>
      <template #filters>
        <div
          v-if="$slots.actor"
          class="audit-filter__field"
        >
          <slot name="actor" />
        </div>
        <AppRadioGroup
          class="audit-filter__outcomes"
          name="audit-outcome"
          variant="cards"
          inline
          :label="t('audit.outcome')"
          :model-value="outcome"
          :options="outcomes"
          :disabled="disabled"
          @update:model-value="choose"
        />
      </template>
      <template #actions>
        <AppButton
          class="audit-filter__submit"
          type="submit"
          leading-icon="check"
          :disabled="disabled"
        >
          {{ t('audit.apply') }}
        </AppButton>
        <AppButton
          class="audit-filter__reset"
          variant="secondary"
          icon="undo"
          :label="t('audit.reset')"
          :disabled="disabled || !canReset"
          @click="emit('reset')"
        />
      </template>
      <template
        v-if="error"
        #summary
      >
        <span role="alert">{{ error }}</span>
      </template>
    </AppToolbar>
  </form>
</template>

<style scoped>
.audit-filter__field {
  flex: 1 1 min(100%, 12rem);
  min-inline-size: 0;
}
.audit-filter__outcomes {
  flex: 1 1 max-content;
}
.audit-filter__reset {
  align-self: stretch;
}

@media (max-width: 767px) {
  .audit-filter__field,
  .audit-filter__outcomes {
    flex-basis: 100%;
  }
  .audit-filter__submit {
    flex: 1;
  }
}
</style>
