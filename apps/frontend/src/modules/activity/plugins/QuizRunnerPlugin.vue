<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber } from '@/shared/formatting/number';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppRadioGroup from '@/shared/ui/fields/AppRadioGroup.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import MediaPlayer from '@/shared/ui/media/MediaPlayer.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { actT } from '../activityI18n';
import type { ActivityAttempt, QuizChoice, QuizProgress } from '../activityApi';
import { assessmentMedia } from '../assessmentMedia';
import type { AssessmentQuestionView } from '../assessmentTypes';
import AssessmentAnswerField from '../components/AssessmentAnswerField.vue';

const props = defineProps<{
  exercise: Record<string, unknown>;
  progress?: QuizProgress;
  readonly?: boolean;
  preview?: boolean;
  submitting?: boolean;
  isOnline?: boolean;
  saveState?: 'idle' | 'saving' | 'saved' | 'offline' | 'conflict' | 'error';
  evaluation?: ActivityAttempt['evaluation'];
}>();
const emit = defineEmits<{
  'update:submission': [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  'retry-sync': [];
  submit: [];
}>();

const { locale } = useI18n();
const mode = ref('solo');
const names = ref(['', '']);
const showTeamError = ref(false);
const selectedId = ref('');
const optionId = ref<string | null>(null);
const team = ref('');
const saving = computed(() => props.saveState === 'saving');
const failed = computed(() => props.saveState === 'error');
const offline = computed(() => props.isOnline === false);
const blocked = computed(
  () =>
    !props.preview &&
    (saving.value || failed.value || offline.value || props.submitting || props.readonly),
);
const progress = computed(() => props.progress);
const teams = computed(() => progress.value?.teams ?? []);
const played = computed(() => new Map(progress.value?.played.map((q) => [q.questionId, q])));
const questions = computed(() =>
  Array.isArray(props.exercise.questions)
    ? (props.exercise.questions as AssessmentQuestionView[])
    : [],
);
const board = computed(
  () => (props.exercise.board ?? {}) as Record<string, { topic: string; final: boolean }>,
);
const groups = computed(() => {
  const topics = new Map<string, AssessmentQuestionView[]>();
  for (const q of questions.value) {
    if (board.value[q.id]?.final) continue;
    const topic = board.value[q.id]?.topic || actT('quizGeneral');
    const group = topics.get(topic) ?? [];
    group.push(q);
    topics.set(topic, group);
  }
  for (const group of topics.values()) group.sort((a, b) => a.points - b.points);
  return topics;
});
const final = computed(() => questions.value.find((q) => board.value[q.id]?.final));
const locked = computed(
  () => !props.preview && !!final.value && played.value.size < questions.value.length - 1,
);
const complete = computed(
  () => questions.value.length > 0 && played.value.size === questions.value.length,
);
const active = computed(() => questions.value.find((q) => q.id === selectedId.value));
const result = computed(() => played.value.get(selectedId.value));
const media = computed(() => assessmentMedia(active.value?.content.media));
const feedback = computed(() =>
  props.evaluation?.breakdown?.find((item) => item.questionId === selectedId.value),
);
const solution = computed(() => {
  const expected = feedback.value?.expected;
  if (typeof expected !== 'string') return '';
  const item = active.value?.content.options?.find((opt) =>
    typeof opt === 'string' ? opt === expected : (opt.id ?? opt.value) === expected,
  );
  return typeof item === 'string' ? item : (item?.label ?? '');
});
const scoreLabel = computed(() =>
  actT('quizProgress', { count: played.value.size, total: questions.value.length }),
);
const winners = computed(() => {
  const scores = progress.value?.scores ?? [];
  const best = Math.max(...scores);
  return teams.value.filter((_, index) => scores[index] === best);
});
const canAnswer = computed(() => !blocked.value && (!teams.value.length || team.value !== ''));

function points(value: number) {
  return actT('quizPoints', { points: formatNumber(value, locale.value) });
}

function status(id: string) {
  const choice = played.value.get(id);
  if (!choice) return '';
  if (choice.optionId === null) return actT('skippedLabel');
  return actT(choice.correct ? 'correctLabel' : 'incorrectLabel');
}

function start() {
  if (blocked.value || progress.value?.started) return;
  const players = mode.value === 'solo' ? [] : names.value.map((name) => name.trim());
  showTeamError.value =
    players.some((name) => !name || name.length > 40) ||
    new Set(players.map((name) => name.toLowerCase())).size !== players.length;
  if (!showTeamError.value)
    emit('update:submission', { answers: { teams: players, choices: {} } }, {});
}

function openQuestion(id: string) {
  const choice = played.value.get(id);
  selectedId.value = id;
  optionId.value = choice?.optionId ?? null;
  team.value = choice?.team == null ? '' : String(choice.team);
}

function answer(choice: string | null) {
  if (!active.value || !canAnswer.value || props.preview || result.value) return;
  const choices: Record<string, QuizChoice> = Object.fromEntries(
    [...played.value.values()].map(({ questionId, team, optionId }) => [
      questionId,
      { team, optionId },
    ]),
  );
  choices[active.value.id] = {
    team: teams.value.length ? Number(team.value) : null,
    optionId: choice,
  };
  emit('update:submission', { answers: { teams: teams.value, choices } }, {});
}

function finish() {
  if (!complete.value || blocked.value || props.preview) return;
  selectedId.value = '';
  emit('submit');
}

watch(
  () => props.exercise,
  () => {
    selectedId.value = '';
    names.value = ['', ''];
    mode.value = 'solo';
    showTeamError.value = false;
  },
);
</script>

<template>
  <div class="quiz">
    <AppContentState
      v-if="!questions.length || (!preview && !progress)"
      :empty="actT('resultNotAvailable')"
      compact
    />
    <template v-else>
      <div
        v-if="!preview && !readonly && (offline || failed)"
        class="app-inline-actions"
        role="status"
      >
        <span>{{ actT(offline ? 'quizOffline' : 'saveError') }}</span>
        <AppButton
          v-if="failed && !offline"
          size="s"
          variant="secondary"
          @click="emit('retry-sync')"
        >
          {{ actT('retrySync') }}
        </AppButton>
      </div>
      <AppCard
        v-if="!preview && !progress?.started && !readonly"
        stacked
      >
        <AppRadioGroup
          v-model="mode"
          name="quiz-mode"
          :label="actT('quizMode')"
          :options="[
            { value: 'solo', label: actT('quizSolo') },
            { value: 'teams', label: actT('quizTeams') },
          ]"
          :disabled="saving || failed"
          variant="segmented"
        />
        <template v-if="mode === 'teams'">
          <div class="quiz__names">
            <div
              v-for="(_, index) in names"
              :key="index"
              class="quiz__name"
            >
              <AppInput
                :id="`quiz-team-${index}`"
                v-model="names[index]"
                :label="actT('quizTeamName', { num: index + 1 })"
                :disabled="saving || failed"
                :maxlength="40"
                required
              />
              <AppButton
                v-if="names.length > 2"
                icon="trash"
                variant="secondary"
                :disabled="saving || failed"
                :label="actT('quizRemoveTeam', { num: index + 1 })"
                @click="names.splice(index, 1)"
              />
            </div>
          </div>
          <AppButton
            v-if="names.length < 8"
            variant="secondary"
            leading-icon="plus"
            :disabled="saving || failed"
            @click="names.push('')"
          >
            {{ actT('quizAddTeam') }}
          </AppButton>
          <p
            v-if="showTeamError"
            class="quiz__error"
            role="alert"
          >
            {{ actT('quizTeamError') }}
          </p>
        </template>
        <AppButton
          :loading="saving"
          :disabled="blocked"
          @click="start"
        >
          {{ actT('quizStart') }}
        </AppButton>
      </AppCard>
      <template v-else>
        <template v-if="!preview">
          <AppMetricGrid density="compact">
            <AppMetricCard
              v-for="(score, index) in progress?.scores"
              :key="index"
              :label="teams[index] ?? actT('scoreSummary')"
              :value="formatNumber(score, locale)"
              :highlight="complete && winners.includes(teams[index] ?? '')"
            />
          </AppMetricGrid>
          <AppToolbar>
            <template #start>
              <span role="status">{{ scoreLabel }}</span>
            </template>
            <template
              v-if="complete && !readonly"
              #actions
            >
              <AppButton
                :disabled="blocked"
                :loading="submitting"
                @click="finish"
              >
                {{ actT('quizFinish') }}
              </AppButton>
            </template>
          </AppToolbar>
          <AppProgress
            :label="scoreLabel"
            :value="played.size"
            :max="questions.length"
          />
          <strong
            v-if="complete && teams.length"
            role="status"
          >
            {{
              winners.length === 1
                ? actT('quizWinner', { team: winners[0]! })
                : actT('quizDraw', { teams: winners.join(', ') })
            }}
          </strong>
        </template>
        <div class="quiz__board">
          <AppCard
            v-for="[topic, items] in groups"
            :key="topic"
            as="section"
            :heading="topic"
            heading-as="h2"
            padding="compact"
            stacked
          >
            <AppButton
              v-for="q in items"
              :key="q.id"
              :variant="played.has(q.id) ? 'soft' : 'secondary'"
              :disabled="!played.has(q.id) && blocked"
              :label="`${topic} · ${points(q.points)} ${status(q.id)}`"
              block
              @click="openQuestion(q.id)"
            >
              {{ points(q.points) }}
              <span v-if="played.has(q.id)">{{ status(q.id) }}</span>
            </AppButton>
          </AppCard>
        </div>
        <AppCard
          v-if="final"
          padding="compact"
          stacked
        >
          <AppButton
            :disabled="locked || (!played.has(final.id) && blocked)"
            :variant="played.has(final.id) ? 'soft' : 'primary'"
            @click="openQuestion(final.id)"
          >
            {{ actT('quizFinal') }} · {{ points(final.points) }} {{ status(final.id) }}
          </AppButton>
          <span
            v-if="locked && !readonly"
            class="app-secondary-text"
          >
            {{ actT('quizFinalLocked') }}
          </span>
        </AppCard>
      </template>
    </template>

    <AppDialog
      v-if="active"
      :model-value="true"
      :title="`${board[active.id]?.final ? actT('quizFinal') : board[active.id]?.topic || actT('quizGeneral')} · ${points(active.points)}`"
      :persistent="saving"
      @update:model-value="selectedId = ''"
    >
      <div class="quiz__question">
        <p>{{ active.content.prompt }}</p>
        <MediaPlayer
          v-if="media"
          :kind="media.kind"
          :src="media.url"
          :name="active.content.prompt"
          expandable
        />
        <AppDropdown
          v-if="teams.length && !result"
          :model-value="team"
          :options="teams.map((name, index) => ({ value: String(index), label: name }))"
          :label="actT('quizTeam')"
          :placeholder="actT('quizChooseTeam')"
          :disabled="blocked"
          show-label
          @update:model-value="team = String($event)"
        />
        <AssessmentAnswerField
          :question="active"
          :model-value="result ? result.optionId : optionId"
          :readonly="!!result || blocked"
          @update:model-value="optionId = String($event)"
        />
        <div
          v-if="result"
          class="quiz__feedback"
          role="status"
        >
          <strong>
            {{ result.team !== null ? teams[result.team] + ' · ' : '' }}{{ status(active.id) }} ·
            {{ points(result.points) }}
          </strong>
          <p v-if="solution">{{ actT('quizSolution', { answer: solution }) }}</p>
          <p v-if="feedback?.explanation">{{ feedback.explanation }}</p>
        </div>
        <p
          v-else-if="saving"
          role="status"
        >
          {{ actT('quizSaving') }}
        </p>
        <p
          v-else-if="failed || offline"
          role="alert"
        >
          {{ actT(offline ? 'quizOffline' : 'saveError') }}
        </p>
      </div>
      <template #footer>
        <div class="app-inline-actions">
          <AppButton
            v-if="!saving"
            variant="secondary"
            @click="selectedId = ''"
          >
            {{ actT('quizBack') }}
          </AppButton>
          <AppButton
            v-if="failed && !offline && !result"
            @click="emit('retry-sync')"
          >
            {{ actT('retrySync') }}
          </AppButton>
          <template v-else-if="!preview && !result && !readonly">
            <AppButton
              variant="secondary"
              :disabled="!canAnswer"
              @click="answer(null)"
            >
              {{ actT('quizSkip') }}
            </AppButton>
            <AppButton
              :disabled="!canAnswer || !optionId"
              :loading="saving"
              @click="answer(optionId)"
            >
              {{ actT('quizAnswer') }}
            </AppButton>
          </template>
          <AppButton
            v-else-if="!preview && !readonly && complete"
            :disabled="blocked"
            @click="finish"
          >
            {{ actT('quizFinish') }}
          </AppButton>
        </div>
      </template>
    </AppDialog>
  </div>
</template>

<style scoped>
.quiz,
.quiz__question,
.quiz__feedback {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
  overflow-wrap: anywhere;
}
.quiz__board,
.quiz__names {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--space-12);
  align-items: start;
}
.quiz__names {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr));
}
.quiz__name {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: end;
  gap: var(--space-8);
}
.quiz__question p,
.quiz__error {
  margin: 0;
  white-space: pre-wrap;
}
.quiz__error {
  color: var(--danger);
}
</style>
