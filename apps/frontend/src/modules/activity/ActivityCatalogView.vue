<script setup lang="ts">
import { chatApi } from '@/modules/chat/chatApi';
import { onMounted, onScopeDispose, ref } from 'vue';
import { useRouter } from 'vue-router';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import { activityApi, type ActivityAnalytics, type ActivityItem } from './activityApi';
import { actT } from './activityI18n';

const router = useRouter();
const { locale } = i18n.global;
const toast = useToast();
const orgId = ref('');
const loading = ref(true);
const loadError = ref('');
const items = ref<ActivityItem[]>([]);
const offset = ref(0);
const limit = 24;
const nextOffset = ref<number | null>(null);
let activeRequest: AbortController | undefined;
const analytics = ref<ActivityAnalytics | null>(null);

async function loadAll(targetOffset = offset.value): Promise<void> {
  activeRequest?.abort();
  const request = new AbortController();
  activeRequest = request;
  loading.value = true;
  loadError.value = '';
  try {
    if (!orgId.value) {
      const ctx = await chatApi.listOrganizations();
      if (request.signal.aborted || !ctx.items[0]) return;
      orgId.value = ctx.items[0].id;
    }
    const [actRes, anaRes] = await Promise.all([
      activityApi.listActivities(orgId.value, { offset: targetOffset, limit }, request.signal),
      analytics.value ?? activityApi.analytics(orgId.value),
    ]);
    if (request.signal.aborted) return;
    items.value = actRes.items;
    offset.value = actRes.offset;
    nextOffset.value = actRes.nextOffset;
    analytics.value = anaRes;
  } catch (caught) {
    if (!request.signal.aborted) loadError.value = resolveErrorMessage(caught);
  } finally {
    if (!request.signal.aborted) loading.value = false;
  }
}

async function launchActivity(id: string): Promise<void> {
  void router.push(`/activities/${id}/run`);
}

async function duplicate(id: string): Promise<void> {
  try {
    await activityApi.duplicateActivity(orgId.value, id);
    await loadAll(0);
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

onMounted(() => void loadAll());
onScopeDispose(() => activeRequest?.abort());
</script>

<template>
  <AppCollectionPage
    class="uact-cat"
    :title="actT('catalogTitle')"
    :loading="loading"
    :error="loadError || null"
    :empty="offset === 0 && items.length === 0 ? actT('catalogEmpty') : null"
    :offset="offset"
    :limit="limit"
    :next-offset="nextOffset"
    :show-pagination="offset > 0 || nextOffset !== null"
    width="wide"
    @retry="loadAll"
    @update:offset="loadAll"
  >
    <template #header-actions>
      <AppButton
        variant="primary"
        @click="router.push('/activities/studio')"
      >
        {{ actT('newActivity') }}
      </AppButton>
    </template>

    <div
      v-if="analytics"
      class="uact-cat__stats"
    >
      <div class="uact-stat">
        <small>{{ actT('totalAttempts') }}</small>
        <strong>{{ formatNumber(analytics.summary.totalAttempts, locale) }}</strong>
      </div>
      <div class="uact-stat">
        <small>{{ actT('completedAttempts') }}</small>
        <strong>{{ formatNumber(analytics.summary.completedAttempts, locale) }}</strong>
      </div>
      <div class="uact-stat">
        <small>{{ actT('averagePct') }}</small>
        <strong>{{ formatPercent(analytics.summary.averagePercentage, locale) }}</strong>
      </div>
      <div class="uact-stat">
        <small>{{ actT('bestPct') }}</small>
        <strong>{{ formatPercent(analytics.summary.bestPercentage, locale) }}</strong>
      </div>
    </div>

    <div class="uact-cat__grid">
      <article
        v-for="item in items"
        :key="item.id"
        class="uact-cat__card"
      >
        <div class="uact-cat__top">
          <strong>{{ item.title }}</strong>
          <AppBadge variant="primary">{{ item.pluginTitle }}</AppBadge>
        </div>
        <p>{{ item.description }}</p>
        <div class="uact-cat__actions">
          <AppButton
            v-if="item.status === 'PUBLISHED'"
            size="s"
            variant="primary"
            @click="launchActivity(item.id)"
          >
            {{ actT('runNow') }}
          </AppButton>
          <AppButton
            size="s"
            variant="secondary"
            @click="router.push(`/activities/studio/${item.id}`)"
          >
            {{ actT('openStudio') }}
          </AppButton>
          <AppButton
            size="s"
            variant="ghost"
            @click="duplicate(item.id)"
          >
            {{ actT('duplicate') }}
          </AppButton>
        </div>
      </article>
    </div>
  </AppCollectionPage>
</template>

<style scoped>
.uact-cat__top,
.uact-cat__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
}
.uact-cat__stats {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: var(--space-10);
}
.uact-stat,
.uact-cat__card {
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--card);
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}
.uact-cat__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
  gap: var(--space-12);
}
</style>
