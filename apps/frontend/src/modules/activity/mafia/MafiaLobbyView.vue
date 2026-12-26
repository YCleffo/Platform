<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import MafiaCreateDialog from './MafiaCreateDialog.vue';
import { mafiaT } from './mafiaI18n';
import { useMafiaSession } from './useMafiaSession';

const { locale } = i18n.global;
const {
  organizationId,
  canCreate,
  canConnect,
  page,
  scope,
  offset,
  loading,
  reading,
  online,
  busy,
  uncertain,
  disabled,
  error,
  errorKind,
  commandError,
  load,
  create,
  join,
  retry,
} = useMafiaSession();
const creating = ref(false);
const empty = computed(() => {
  if (!organizationId.value) return i18n.global.t('workspace.noOrganization');
  return page.value && !page.value.items.length ? mafiaT('empty') : null;
});
const showConnection = computed(
  () =>
    canConnect.value && !online.value && page.value?.items.some((item) => item.mode === 'online'),
);
watch(
  scope,
  () => {
    creating.value = false;
  },
  { flush: 'sync' },
);
</script>

<template>
  <AppCollectionPage
    :title="mafiaT('title')"
    :back-to="{ name: 'universal-activities' }"
    :back-label="i18n.global.t('navigation.activities')"
    :loading="loading"
    :error="error"
    :error-kind="errorKind"
    :empty="empty"
    :empty-description="organizationId ? mafiaT('emptyHint') : undefined"
    :offset="offset"
    :limit="50"
    :next-offset="page?.nextOffset ?? null"
    :pagination-loading="reading || busy || uncertain"
    width="wide"
    @retry="load()"
    @update:offset="load"
  >
    <template
      v-if="organizationId"
      #header-actions
    >
      <AppButton
        variant="secondary"
        :loading="reading"
        :disabled="busy || uncertain"
        @click="load()"
      >
        {{ mafiaT('refresh') }}
      </AppButton>
      <AppButton
        v-if="canCreate && page?.canCreate"
        :disabled="disabled"
        @click="creating = true"
      >
        {{ mafiaT('create') }}
      </AppButton>
    </template>
    <template
      v-if="showConnection || (commandError && !creating)"
      #toolbar
    >
      <p
        v-if="showConnection"
        class="app-notice app-notice--warning"
        role="status"
      >
        {{ mafiaT('disconnected') }}
      </p>
      <AppErrorState
        v-if="commandError && !creating"
        :message="commandError"
        :retry="uncertain"
        :retry-label="mafiaT('retry')"
        inline
        @retry="retry"
      />
    </template>
    <div
      v-if="page"
      class="mafia-games"
    >
      <AppCard
        v-for="item in page.items"
        :key="item.id"
        as="article"
        :heading="item.title"
        heading-as="h2"
      >
        <template #status>
          <AppBadge :variant="item.phase === 'finished' ? 'neutral' : 'primary'">
            {{ item.winner ? mafiaT(`winner_${item.winner}`) : mafiaT(`phase_${item.phase}`) }}
          </AppBadge>
        </template>
        <template #meta>
          <span>{{ mafiaT(item.mode) }}</span>
          <span>{{ mafiaT('count', { count: formatNumber(item.playerCount, locale) }) }}</span>
          <AppBadge v-if="item.isHost">{{ mafiaT('host') }}</AppBadge>
          <time :datetime="item.createdAt">{{ formatDateTime(item.createdAt, locale) }}</time>
        </template>
        <template #actions>
          <AppButton
            v-if="item.joined || item.isHost"
            :to="{ name: 'activity-mafia-game', params: { gameId: item.id } }"
            :disabled="busy || uncertain"
            :label="`${mafiaT('open')} · ${item.title}`"
            variant="secondary"
          >
            {{ mafiaT('open') }}
          </AppButton>
          <AppButton
            v-else
            :disabled="disabled || !online || item.playerCount >= 25 || item.phase !== 'lobby'"
            :label="`${mafiaT(item.playerCount >= 25 ? 'full' : 'join')} · ${item.title}`"
            @click="join(item)"
          >
            {{ mafiaT(item.playerCount >= 25 ? 'full' : 'join') }}
          </AppButton>
        </template>
      </AppCard>
    </div>
    <template #overlays>
      <MafiaCreateDialog
        v-if="creating"
        v-model="creating"
        :busy="busy"
        :uncertain="uncertain"
        :error="commandError"
        :can-connect="canConnect"
        :online="online"
        @create="create"
        @retry="retry"
      />
    </template>
  </AppCollectionPage>
</template>

<style scoped>
.mafia-games {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 21rem), 1fr));
  gap: var(--gap-blocks);
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
