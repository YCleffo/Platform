<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ServiceCredentialSummary } from '@/shared/api/core/serviceCredentials';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';

const open = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    busy?: boolean;
    credential?: ServiceCredentialSummary | null;
  }>(),
  { busy: false, credential: null },
);

const emit = defineEmits<{
  submit: [gracePeriodHours: number];
}>();

const { t } = useI18n();

const rotationGraceHours = ref(24);

const graceOptions = computed(() => [
  { value: '1', label: t('developer.gracePeriodHours', { count: 1 }) },
  { value: '12', label: t('developer.gracePeriodHours', { count: 12 }) },
  {
    value: '24',
    label: t('developer.recommendedGracePeriod', {
      duration: t('developer.gracePeriodHours', { count: 24 }),
    }),
  },
  { value: '48', label: t('developer.gracePeriodHours', { count: 48 }) },
]);

watch(open, (value) => {
  if (value) rotationGraceHours.value = 24;
});
</script>

<template>
  <AppDialog
    v-model="open"
    :title="t('developer.rotateKey')"
  >
    <div class="dev-settings__dialog-body">
      <p class="dev-settings__warning-text">
        {{ t('developer.rotateConfirmation') }}
      </p>
      <AppDropdown
        id="developer-grace-period"
        :model-value="String(rotationGraceHours)"
        class="dev-settings__select"
        :label="t('developer.gracePeriod')"
        :options="graceOptions"
        show-label
        @update:model-value="rotationGraceHours = Number($event)"
      />
      <p
        v-if="props.credential"
        class="dev-settings__muted-text"
      >
        {{ props.credential.name }} ({{ props.credential.prefix }}••••)
      </p>
      <div class="dev-settings__form-actions">
        <AppButton
          variant="secondary"
          @click="open = false"
        >
          {{ t('common.cancel') }}
        </AppButton>
        <AppButton
          variant="secondary"
          :loading="busy"
          @click="emit('submit', rotationGraceHours)"
        >
          {{ t('developer.rotateKey') }}
        </AppButton>
      </div>
    </div>
  </AppDialog>
</template>

<style scoped>
.dev-settings__dialog-body {
  display: grid;
  gap: var(--space-16);
  padding: var(--space-16) 0;
}

.dev-settings__warning-text {
  color: var(--warning);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  margin: 0;
}

.dev-settings__muted-text {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  margin: 0;
}

.dev-settings__form-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-12);
  margin-top: var(--space-8);
}
</style>
