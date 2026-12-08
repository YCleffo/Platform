<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import SuperadminHealthGrid from './SuperadminHealthGrid.vue';
import SuperadminSessionsTable from './SuperadminSessionsTable.vue';
import { useSuperadminHealth } from './useSuperadminHealth';
import { useSuperadminSessions } from './useSuperadminSessions';
import './superadmin.css';

const { t } = useI18n();
const activeTab = ref<'health' | 'sessions'>('health');
const tabItems = computed<AppTabItem[]>(() => [
  { value: 'health', label: t('platformAdmin.healthStatus') },
  { value: 'sessions', label: t('platformAdmin.suspiciousSessions') },
]);

const {
  sessions,
  loading: sessionsLoading,
  error: sessionsError,
  saving: sessionsSaving,
  load: loadSessions,
  revoke: revokeSession,
} = useSuperadminSessions();
const { healthItems, refreshingHealth, load: loadHealth } = useSuperadminHealth();

function selectTab(value: string): void {
  if (value === 'health') {
    activeTab.value = value;
    void loadHealth();
  } else if (value === 'sessions') {
    activeTab.value = value;
    void loadSessions();
  }
}

onMounted(loadHealth);
</script>

<template>
  <AppPage
    class="superadmin"
    width="wide"
  >
    <template #header>
      <AppPageHeader :title="t('platformAdmin.title')">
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
            v-if="activeTab === 'health'"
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

    <AppTabs
      :model-value="activeTab"
      :items="tabItems"
      :label="t('platformAdmin.title')"
      @update:model-value="selectTab"
    >
      <template #panel="{ value }">
        <SuperadminHealthGrid
          v-if="value === 'health'"
          :items="healthItems"
        />
        <SuperadminSessionsTable
          v-else
          :sessions="sessions"
          :loading="sessionsLoading"
          :error="sessionsError"
          :saving="sessionsSaving"
          @retry="loadSessions"
          @revoke="revokeSession"
        />
      </template>
    </AppTabs>
  </AppPage>
</template>
