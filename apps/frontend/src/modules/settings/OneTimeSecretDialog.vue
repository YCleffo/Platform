<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { IssuedServiceCredential } from '@/shared/api/core/serviceCredentials';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';

const open = defineModel<boolean>({ required: true });

defineProps<{
  secret: IssuedServiceCredential;
}>();

const emit = defineEmits<{
  copy: [token: string];
}>();

const { t } = useI18n();
</script>

<template>
  <AppDialog
    v-model="open"
    :title="t('developer.copySecret')"
  >
    <div class="dev-settings__dialog-body">
      <div class="dev-settings__secret-alert">
        <AppIcon
          name="alert-triangle"
          :size="18"
        />
        <strong>{{ t('developer.oneTimeSecretHint') }}</strong>
      </div>
      <div class="dev-settings__secret-reveal">
        <code class="dev-settings__secret-code">{{ secret.secretToken }}</code>
        <AppButton
          variant="primary"
          size="m"
          @click="emit('copy', secret.secretToken)"
        >
          {{ t('developer.copySecret') }}
        </AppButton>
      </div>
      <div class="dev-settings__form-actions">
        <AppButton
          variant="secondary"
          @click="open = false"
        >
          {{ t('common.close') }}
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

.dev-settings__secret-alert > svg {
  flex: none;
}

.dev-settings__secret-alert {
  display: flex;
  align-items: flex-start;
  gap: var(--space-8);
  background: var(--warning-soft);
  border: 1px solid var(--warning);
  padding: var(--space-12);
  border-radius: var(--radius-control-m);
  color: var(--text-1);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.dev-settings__secret-reveal {
  display: flex;
  gap: var(--space-12);
  align-items: center;
  background: var(--surface-2);
  padding: var(--space-12);
  border-radius: var(--radius-control-m);
}

.dev-settings__secret-code {
  flex: 1;
  font-family: var(--font-mono);
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  word-break: break-all;
  color: var(--accent);
}

.dev-settings__form-actions {
  display: flex;
  justify-content: flex-end;
  gap: var(--space-12);
  margin-top: var(--space-8);
}
</style>
