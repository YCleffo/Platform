<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { canOpenWorkspacePage } from './workspaceAccess';
import { useWorkspaceAccess } from './workspaceNavigation';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import { formatNumber } from '@/shared/formatting/number';
import { formatFileSize } from '@/shared/formatting/fileSize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon, RotateCw } from '@/shared/ui/icons';
import { useOperationsCenter } from './useOperationsCenter';

const { t, locale } = useI18n();
const router = useRouter();
const access = useWorkspaceAccess();
const operations = useOperationsCenter();
const busy = ref(true);
const error = ref('');

const entries = [
  { key: 'education', route: 'education-contexts', icon: 'calendar' },
  { key: 'storage', route: 'drive', icon: 'inbox' },
  { key: 'chat', route: 'universal-chat', icon: 'message' },
  { key: 'activity', route: 'universal-activities', icon: 'grid' },
  { key: 'devices', route: 'education-devices', icon: 'settings' },
  { key: 'notifications', route: 'universal-notifications', icon: 'bell' },
  { key: 'workspace', route: 'workspace', icon: 'layers' },
  { key: 'core', route: 'admin-dashboard', icon: 'shield-check' },
  { key: 'commercial', route: 'cabinet', icon: 'building' },
  { key: 'operator', route: 'operator-console', icon: 'shield-check' },
] as const;

const cards = computed(() =>
  entries.filter(
    ({ route }) => router.hasRoute(route) && canOpenWorkspacePage(route, access.value),
  ),
);
const limits = computed(() => {
  const values = operations.capabilities?.limits;
  if (!values) return [];
  const labels = {
    users: t('workspace.limitUsers'),
    organizations: t('workspace.limitOrganizations'),
    devices: t('workspace.limitDevices'),
    storage_bytes: t('workspace.limitStorage'),
  };
  return Object.entries(labels).flatMap(([key, label]) => {
    const limit = values[key];
    if (limit === undefined) return [];
    const display = key === 'storage_bytes' ? formatFileSize : formatNumber;
    return [{ key, label, value: display(limit, locale.value) }];
  });
});

async function load(refresh = false): Promise<void> {
  busy.value = true;
  error.value = '';
  try {
    if (refresh) await operations.refreshWorkspaceAccess();
    else await operations.ensureOrganization();
  } catch (caught) {
    error.value = resolveErrorMessage(caught);
  } finally {
    busy.value = false;
  }
}
onMounted(() => void load());
</script>

<template>
  <AppCollectionPage
    :title="t('workspace.moduleDirectory')"
    width="wide"
    :loading="busy"
    loading-variant="card"
    :loading-lines="4"
    :error="error"
    :empty="cards.length || limits.length ? undefined : t('workspace.noModules')"
    :show-pagination="false"
    @retry="load(true)"
  >
    <template #header-actions>
      <AppIconButton
        :label="t('common.refresh')"
        :disabled="busy"
        @click="load(true)"
      >
        <RotateCw
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>
    <AppPageSection
      v-if="limits.length"
      :title="t('workspace.installationLimits')"
      data-testid="workspace-limits"
    >
      <AppMetricGrid density="compact">
        <AppMetricCard
          v-for="limit in limits"
          :key="limit.key"
          :label="limit.label"
          :value="limit.value"
        />
      </AppMetricGrid>
    </AppPageSection>
    <div
      class="app-card-grid"
      data-testid="workspace-modules"
    >
      <AppCard
        v-for="entry in cards"
        :key="entry.key"
        :heading="t(`workspace.directory.${entry.key}.name`)"
        heading-as="h2"
      >
        <template #leading>
          <AppIcon
            :name="entry.icon"
            size="var(--icon-m)"
            aria-hidden="true"
          />
        </template>
        <p>{{ t(`workspace.directory.${entry.key}.description`) }}</p>
        <template #actions>
          <AppButton
            :to="{ name: entry.route }"
            size="s"
            variant="secondary"
            block
          >
            {{
              t('workspace.directory.open', { module: t(`workspace.directory.${entry.key}.name`) })
            }}
          </AppButton>
        </template>
      </AppCard>
    </div>
  </AppCollectionPage>
</template>
