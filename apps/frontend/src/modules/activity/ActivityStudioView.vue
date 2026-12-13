<script setup lang="ts">
import { chatApi } from '@/modules/chat/chatApi';
import { onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { activityApi, type ActivityItem, type ActivityPluginDescriptor } from './activityApi';
import { actT, activityCategoryLabel, activityStatusLabel } from './activityI18n';
import AssessmentConstructor from './AssessmentConstructor.vue';

const props = defineProps<{ activityId?: string }>();
const router = useRouter();
const { t } = useI18n();

const orgId = ref('');
const plugins = ref<ActivityPluginDescriptor[]>([]);
const selectedPlugin = ref('platform-assessment');
const title = ref('');
const description = ref('');
const instructions = ref('');
const timeLimitSeconds = ref('');
const passingScore = ref('60');
const savedActivity = ref<Pick<ActivityItem, 'title' | 'status'>>();
const statusError = ref('');
let expectedUpdatedAt: string | undefined;

async function ensureOrgContext(): Promise<string> {
  if (orgId.value) return orgId.value;
  const ctx = await chatApi.listOrganizations();
  if (ctx.items[0]) {
    orgId.value = ctx.items[0].id;
  }
  return orgId.value;
}

async function loadData(): Promise<void> {
  try {
    const oid = await ensureOrgContext();
    if (!oid) return;

    const plugRes = await activityApi.listPlugins(oid);
    plugins.value = plugRes.items;

    if (props.activityId) {
      const act: ActivityItem = await activityApi.getActivity(oid, props.activityId);
      expectedUpdatedAt = act.updatedAt;
      selectedPlugin.value = act.pluginCode;
      title.value = act.title;
      description.value = act.description;
      instructions.value = act.instructions ?? '';
      timeLimitSeconds.value = act.timeLimitSeconds ? String(act.timeLimitSeconds) : '';
      passingScore.value = String(act.passingScorePercent ?? 60);
      savedActivity.value = { title: act.title, status: act.status };
    }
  } catch (caught) {
    statusError.value = resolveErrorMessage(caught);
  }
}

async function saveActivity(publish: boolean): Promise<void> {
  try {
    const oid = await ensureOrgContext();
    if (!oid || !title.value.trim()) return;
    const payload = {
      pluginCode: selectedPlugin.value,
      title: title.value.trim(),
      description: description.value.trim(),
      instructions: instructions.value.trim(),
      timeLimitSeconds: timeLimitSeconds.value ? Number(timeLimitSeconds.value) : null,
      passingScorePercent: Number(passingScore.value || 60),
      content: {},
      publish,
    };
    const saved = props.activityId
      ? await activityApi.updateActivity(oid, props.activityId, { ...payload, expectedUpdatedAt })
      : await activityApi.createActivity(oid, payload);

    expectedUpdatedAt = saved.updatedAt;
    savedActivity.value = { title: saved.title, status: saved.status };
    statusError.value = '';
    if (!props.activityId) {
      void router.replace(`/activities/studio/${saved.id}`);
    }
  } catch (caught) {
    statusError.value = resolveErrorMessage(caught);
  }
}

function onAssessmentSaved(item: { id: string }): void {
  if (!props.activityId && item?.id) {
    void router.replace(`/activities/studio/${item.id}`);
  }
}

onMounted(() => void loadData());
</script>

<template>
  <AppPage
    class="uact-studio"
    width="wide"
  >
    <template #header>
      <AppPageHeader :title="actT('studioTitle')">
        <template #actions>
          <div
            v-if="selectedPlugin !== 'platform-assessment'"
            class="uact-studio__actions"
          >
            <AppButton
              variant="secondary"
              @click="saveActivity(false)"
            >
              {{ actT('saveDraft') }}
            </AppButton>
            <AppButton
              variant="primary"
              @click="saveActivity(true)"
            >
              {{ actT('publish') }}
            </AppButton>
          </div>
        </template>
      </AppPageHeader>
    </template>

    <div class="uact-studio__plugin-bar">
      <AppDropdown
        v-model="selectedPlugin"
        :label="actT('pluginLabel')"
        :options="
          plugins.map((p) => ({
            value: p.code,
            label: `${p.title} (${activityCategoryLabel(p.category)})`,
          }))
        "
      />
    </div>

    <AssessmentConstructor
      v-if="selectedPlugin === 'platform-assessment' && orgId"
      :assessment-id="props.activityId"
      :organization-id="orgId"
      :heading-level="2"
      :show-back-button="false"
      @saved="onAssessmentSaved"
      @published="onAssessmentSaved"
      @duplicated="(newId) => router.replace(`/activities/studio/${newId}`)"
    />

    <div
      v-else-if="selectedPlugin === 'platform-assessment' && !orgId"
      class="uact-studio__loading"
    >
      {{ actT('loadingText') }}
    </div>

    <template v-else>
      <p
        v-if="statusError"
        role="alert"
      >
        {{ statusError }}
      </p>
      <p
        v-else-if="savedActivity"
        role="status"
      >
        {{ savedActivity.title }} ({{ activityStatusLabel(savedActivity.status) }})
      </p>

      <div class="uact-studio__form">
        <AppInput
          id="uact-title"
          v-model="title"
          :label="actT('titleLabel')"
        />
        <AppInput
          id="uact-desc"
          v-model="description"
          :label="t('common.description')"
        />
        <AppInput
          id="uact-tl"
          v-model="timeLimitSeconds"
          :label="actT('timeLimitSec')"
        />
        <AppInput
          id="uact-pass"
          v-model="passingScore"
          :label="actT('passingScorePct')"
        />
      </div>
    </template>
  </AppPage>
</template>

<style scoped>
.uact-studio__actions {
  display: flex;
  gap: var(--space-8);
}

.uact-studio__plugin-bar {
  max-width: 360px;
}

.uact-studio__form {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: var(--space-12);
}
</style>
