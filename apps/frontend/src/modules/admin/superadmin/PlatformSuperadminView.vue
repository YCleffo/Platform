<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import PlatformHealthSection from './PlatformHealthSection.vue';
import { usePlatformHealthAccess } from './useSuperadminHealth';

const { t } = useI18n();
const canViewHealth = usePlatformHealthAccess();
</script>

<template>
  <AppPage
    class="superadmin"
    width="wide"
    :error-kind="canViewHealth ? undefined : 'access-denied'"
  >
    <template #header="{ blocked }">
      <AppPageHeader
        :title="t('platformAdmin.title')"
        title-visually-hidden
        inline-actions
      >
        <template
          v-if="!blocked"
          #actions
        >
          <AppButton
            icon="building"
            variant="secondary"
            :label="t('admin.organizations')"
            :to="{ name: 'admin-organizations' }"
            tooltip
          />
          <AppButton
            icon="tag"
            variant="secondary"
            :label="t('admin.accounts')"
            :to="{ name: 'admin-accounts' }"
            tooltip
          />
        </template>
      </AppPageHeader>
    </template>

    <PlatformHealthSection />
  </AppPage>
</template>
