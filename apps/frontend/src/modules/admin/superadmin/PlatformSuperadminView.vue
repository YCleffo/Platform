<script setup lang="ts">
import { onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import SuperadminHealthGrid from './SuperadminHealthGrid.vue';
import { useSuperadminHealth } from './useSuperadminHealth';
import './superadmin.css';

const { t } = useI18n();
const { healthItems, refreshingHealth, load: loadHealth } = useSuperadminHealth();

onMounted(loadHealth);
</script>

<template>
  <AppPage
    class="superadmin"
    width="wide"
  >
    <template #header>
      <AppPageHeader
        :title="t('platformAdmin.title')"
        title-visually-hidden
        inline-actions
      >
        <template #actions>
          <AppButton
            variant="secondary"
            leading-icon="building"
            :to="{ name: 'admin-organizations' }"
          >
            {{ t('admin.organizations') }}
          </AppButton>
          <AppButton
            variant="secondary"
            leading-icon="tag"
            :to="{ name: 'admin-accounts' }"
          >
            {{ t('admin.accounts') }}
          </AppButton>
          <AppButton
            variant="secondary"
            leading-icon="restart"
            :loading="refreshingHealth"
            @click="loadHealth"
          >
            {{ t('platformAdmin.refreshHealth') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>

    <AppPageSection
      :title="t('platformAdmin.healthStatus')"
      :aria-busy="refreshingHealth"
    >
      <SuperadminHealthGrid :items="healthItems" />
    </AppPageSection>
  </AppPage>
</template>
