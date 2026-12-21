<script setup lang="ts">
import { computed } from 'vue';
import { RouterView, useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppSettingsPage, {
  type AppSettingsSaveState,
} from '@/shared/ui/settings/AppSettingsPage.vue';
import { useWorkspaceAccess } from '@/modules/workspace/workspaceNavigation';
import { canOpenWorkspacePage } from '@/modules/workspace/workspaceAccess';

defineProps<{ saveState?: AppSettingsSaveState }>();
const access = useWorkspaceAccess();

const route = useRoute();
const { t } = useI18n();

const items = computed<AppTabItem[]>(() => [
  {
    value: 'admin-profile',
    label: t('coreProfile.personal'),
    to: { name: 'admin-profile' },
  },
  {
    value: 'admin-profile-preferences',
    label: t('coreProfile.preferences'),
    to: { name: 'admin-profile-preferences' },
  },
  ...(canOpenWorkspacePage('education-profile', access.value)
    ? [
        {
          value: 'education-profile',
          label: t('workspace.directory.education.name'),
          to: { name: 'education-profile' },
        },
      ]
    : []),
  {
    value: 'admin-profile-privacy',
    label: t('corePrivacy.title'),
    to: { name: 'admin-profile-privacy' },
  },
  {
    value: 'admin-profile-consents',
    label: t('coreProfile.consents'),
    to: { name: 'admin-profile-consents' },
  },
]);

const active = computed(() => {
  const name = String(route.name ?? 'admin-profile');
  return name.startsWith('admin-profile-privacy') ? 'admin-profile-privacy' : name;
});
</script>

<template>
  <AppSettingsPage
    class="core-profile-layout"
    :title="$t('coreProfile.title')"
    :active="active"
    :save-state="saveState"
    :items="items"
    :label="$t('coreProfile.title')"
  >
    <slot>
      <RouterView />
    </slot>
  </AppSettingsPage>
</template>
