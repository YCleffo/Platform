<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import QrCode from '@/shared/ui/media/QrCode.vue';

defineProps<{
  uri: string;
  secret: string;
  expiresAt?: string | null;
}>();

const { t, locale } = useI18n();
</script>

<template>
  <div class="app-authenticator-setup">
    <p class="app-authenticator-setup__intro">{{ t('security.mfaSetupIntro') }}</p>
    <QrCode
      class="app-authenticator-setup__qr"
      :value="uri"
      :margin="4"
      :label="t('security.qrLabel')"
    />
    <dl class="app-authenticator-setup__details">
      <div>
        <dt>{{ t('security.manualSecret') }}</dt>
        <dd>
          <code data-testid="authenticator-setup-secret">{{ secret }}</code>
        </dd>
      </div>
      <div v-if="expiresAt">
        <dt>{{ t('security.expiresAt') }}</dt>
        <dd>
          <time :datetime="expiresAt">{{ formatDateTime(expiresAt, locale) }}</time>
        </dd>
      </div>
    </dl>
  </div>
</template>

<style scoped>
.app-authenticator-setup {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
  min-width: 0;
}

.app-authenticator-setup__intro {
  margin: 0;
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-authenticator-setup__qr {
  justify-self: center;
  max-inline-size: 100%;
  block-size: auto;
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-s);
}

.app-authenticator-setup__details {
  display: grid;
  gap: var(--space-8);
  margin: 0;
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-authenticator-setup__details dt {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-authenticator-setup__details dd {
  margin: 0;
  color: var(--text-1);
}

.app-authenticator-setup__details code {
  font-family: var(--font-mono);
  user-select: all;
}
</style>
