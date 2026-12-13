<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon, RotateCw } from '@/shared/ui/icons';
import { useOperationsCenter } from './useOperationsCenter';
import WorkspaceNavigation from './WorkspaceNavigation.vue';

const { t } = useI18n();
const router = useRouter();
const auth = useAdminAuthStore();
const operations = useOperationsCenter();
const busy = ref(true);
const error = ref('');

const entries = [
  { key: 'education', flag: 'education', route: 'education-contexts', icon: 'calendar' },
  { key: 'storage', flag: 'storage', route: 'drive', icon: 'inbox' },
  { key: 'chat', flag: 'chat', route: 'universal-chat', icon: 'message', permission: 'chat.use' },
  { key: 'activity', flag: 'activity', route: 'universal-activities', icon: 'grid' },
  { key: 'devices', flag: 'device_management', route: 'education-devices', icon: 'settings' },
  {
    key: 'notifications',
    flag: 'notifications',
    route: 'universal-notifications',
    icon: 'bell',
    permission: 'notifications.use',
  },
  {
    key: 'workspace',
    flag: 'workspace',
    route: 'workspace',
    icon: 'layers',
    permission: 'workspace.use',
  },
  { key: 'core', route: 'admin-dashboard', icon: 'shield-check' },
  { key: 'commercial', route: 'cabinet', icon: 'building' },
  { key: 'operator', route: 'operator-console', icon: 'shield-check' },
  { key: 'realtime', flag: 'realtime', route: null, icon: 'clock' },
  { key: 'media', flag: 'media', route: null, icon: 'play' },
] as const;

const cards = computed(() =>
  entries.map((entry) => {
    const enabled = !('flag' in entry) || operations.availableModules.includes(entry.flag);
    const routeAvailable = entry.route !== null && router.hasRoute(entry.route);
    const allowed = !('permission' in entry) || auth.can(entry.permission);
    const status = !enabled
      ? 'disabled'
      : !entry.route
        ? 'service'
        : !routeAvailable
          ? 'notInBuild'
          : !allowed
            ? 'noAccess'
            : null;
    return { ...entry, status };
  }),
);

async function load(refresh = false): Promise<void> {
  busy.value = true;
  error.value = '';
  try {
    await operations.ensureOrganization(refresh);
  } catch (caught) {
    error.value = resolveErrorMessage(caught);
  } finally {
    busy.value = false;
  }
}
onMounted(() => void load(true));
</script>

<template>
  <AppPage width="wide">
    <template #header>
      <AppPageHeader
        :title="t('workspace.moduleDirectory')"
        title-visually-hidden
      />
    </template>
    <WorkspaceNavigation>
      <template #actions>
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
    </WorkspaceNavigation>
    <AppSkeleton
      v-if="busy"
      variant="card"
      :lines="4"
    />
    <AppErrorState
      v-else-if="error"
      :message="error"
      retry
      @retry="load(true)"
    />
    <div
      v-else
      class="ws-directory"
      data-testid="workspace-modules"
    >
      <AppCard
        v-for="entry in cards"
        :key="entry.key"
        class="ws-directory__card"
      >
        <h2 class="ws-directory__name">
          <AppIcon
            :name="entry.icon"
            size="var(--icon-m)"
            aria-hidden="true"
          />
          {{ t(`workspace.directory.${entry.key}.name`) }}
        </h2>
        <p>{{ t(`workspace.directory.${entry.key}.description`) }}</p>
        <div class="ws-directory__action">
          <AppBadge
            v-if="entry.status"
            variant="neutral"
          >
            {{ t(`workspace.directory.${entry.status}`) }}
          </AppBadge>
          <AppButton
            v-else-if="entry.route"
            :to="{ name: entry.route }"
            size="s"
            variant="secondary"
            block
          >
            {{
              t('workspace.directory.open', { module: t(`workspace.directory.${entry.key}.name`) })
            }}
          </AppButton>
        </div>
      </AppCard>
    </div>
  </AppPage>
</template>

<style scoped>
.ws-directory {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  gap: var(--gap-blocks);
}
.ws-directory__card {
  display: flex;
  flex-direction: column;
  gap: var(--gap-s);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
.ws-directory__name {
  display: flex;
  align-items: center;
  gap: var(--gap-s);
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
}
.ws-directory__action {
  margin-block-start: auto;
}
</style>
