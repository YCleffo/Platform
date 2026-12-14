<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';

const props = defineProps<{
  text: string;
  description?: string;
  numeric?: boolean;
  page: number;
  /** Omitted for read-only positions, such as an unknown total. */
  pageCount?: number;
  loading?: boolean;
}>();

const emit = defineEmits<{ jump: [page: number] }>();
const { t, n } = useI18n();
const fieldId = `pagination-jump-${useId()}`;
const field = ref<InstanceType<typeof AppInput> | null>(null);
const anchor = shallowRef<HTMLElement | null>(null);
const open = ref(false);
const draft = ref<string | number>('');
const invalid = ref(false);
const target = computed(() => {
  const raw = String(draft.value).trim();
  const page = Number(raw);
  return /^\d+$/.test(raw) &&
    Number.isSafeInteger(page) &&
    page >= 1 &&
    page <= (props.pageCount ?? 0)
    ? page
    : null;
});

watch(
  () => props.pageCount,
  (count) => {
    if (!count) open.value = false;
  },
);

function showJump(event: MouseEvent): void {
  if (props.loading || !props.pageCount || !(event.currentTarget instanceof HTMLElement)) return;
  anchor.value = event.currentTarget;
  draft.value = String(Math.min(props.page, props.pageCount));
  invalid.value = false;
  open.value = true;
}

function step(direction: -1 | 1): void {
  if (props.loading || !props.pageCount || target.value == null) return;
  const next = target.value + direction;
  if (next < 1 || next > props.pageCount) return;
  draft.value = String(next);
  if (next === 1 || next === props.pageCount) field.value?.focus();
}

async function submit(page: number | null): Promise<void> {
  if (!open.value || props.loading || !props.pageCount) return;
  if (page === null) {
    invalid.value = true;
    await nextTick();
    field.value?.focus();
    return;
  }
  open.value = false;
  await nextTick();
  emit('jump', page);
}
</script>

<template>
  <div
    class="app-pagination-position"
    :class="{ 'app-pagination-position--numeric': numeric }"
  >
    <AppButton
      v-if="pageCount"
      :variant="numeric ? 'secondary' : 'ghost'"
      :size="numeric ? 'm' : 's'"
      block
      tooltip
      :label="t('common.paginationJump')"
      :aria-description="description ?? text"
      :aria-disabled="loading || undefined"
      :aria-expanded="open"
      aria-haspopup="dialog"
      @click="showJump"
    >
      <span
        class="app-pagination-position__text"
        aria-live="polite"
      >
        {{ text }}
      </span>
    </AppButton>
    <span
      v-else
      class="app-pagination-position__text app-pagination-position__text--static"
      aria-live="polite"
    >
      {{ text }}
    </span>
    <AppDialog
      v-if="pageCount"
      v-model="open"
      :anchor="anchor"
      :title="t('common.paginationJump')"
      size="s"
      centered
    >
      <form
        class="app-pagination-position__form"
        novalidate
        @submit.prevent="submit(target)"
      >
        <div class="app-pagination-position__field">
          <div class="app-pagination-position__caption">
            <label :for="fieldId">{{ t('common.paginationJumpLabel') }}</label>
            <span :id="`${fieldId}-range`">
              {{ t('common.paginationJumpHint', { pages: n(pageCount) }) }}
            </span>
          </div>
          <div class="app-pagination-position__stepper">
            <AppButton
              icon="chevron-left"
              variant="secondary"
              :label="t('common.previous')"
              :disabled="loading || target === null || target <= 1"
              @click="step(-1)"
            />
            <AppInput
              :id="fieldId"
              ref="field"
              v-model="draft"
              :aria-describedby="`${fieldId}-range`"
              :error="
                invalid && target === null
                  ? t('common.paginationJumpInvalid', { pages: n(pageCount) })
                  : undefined
              "
              align="center"
              inputmode="numeric"
              autocomplete="off"
              :maxlength="16"
              :disabled="loading"
              autofocus
              aria-keyshortcuts="ArrowUp ArrowDown"
              @focus="($event.target as HTMLInputElement).select()"
              @update:model-value="invalid = false"
              @keydown.up.exact.prevent="step(1)"
              @keydown.down.exact.prevent="step(-1)"
            />
            <AppButton
              icon="chevron-right"
              variant="secondary"
              :label="t('common.next')"
              :disabled="loading || target === null || target >= pageCount"
              @click="step(1)"
            />
          </div>
        </div>
        <div class="app-pagination-position__actions">
          <template v-if="pageCount > 2">
            <AppButton
              variant="secondary"
              :disabled="loading || page === 1"
              @click="submit(1)"
            >
              {{ t('common.paginationFirst') }}
            </AppButton>
            <AppButton
              variant="secondary"
              :disabled="loading || page === pageCount"
              @click="submit(pageCount)"
            >
              {{ t('common.paginationLast') }}
            </AppButton>
          </template>
          <AppButton
            type="submit"
            :disabled="loading"
          >
            {{ t('common.paginationJumpSubmit') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>
  </div>
</template>

<style scoped>
.app-pagination-position__form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-12);
}

.app-pagination-position__field {
  display: grid;
  gap: var(--space-4);
}

.app-pagination-position__caption {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-4) var(--space-8);
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.app-pagination-position__caption > span {
  color: var(--text-3);
}

.app-pagination-position__stepper {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: start;
  gap: var(--space-8);
}

.app-pagination-position__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.app-pagination-position__actions > * {
  flex: 1 1 auto;
}

.app-pagination-position {
  display: grid;
  inline-size: 21ch;
  max-inline-size: 100%;
  min-inline-size: 0;
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  font-variant-numeric: tabular-nums;
}

.app-pagination-position__text {
  color: var(--text-2);
  overflow-wrap: anywhere;
  text-align: center;
  white-space: normal;
  transition: var(--theme-transition);
}

.app-pagination-position--numeric {
  inline-size: 13ch;
}

.app-pagination-position--numeric .app-pagination-position__text {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.app-pagination-position__text--static {
  align-content: center;
  min-block-size: var(--control-size-s);
}

.app-pagination-position--numeric .app-pagination-position__text--static {
  min-block-size: var(--control-size-m);
  box-sizing: border-box;
  padding-inline: var(--space-8);
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}

@media (pointer: coarse), (max-width: 767px) {
  .app-pagination-position--numeric .app-pagination-position__text--static {
    min-block-size: max(var(--control-size-m), var(--action-touch-min));
  }
}

@media (max-width: 520px) {
  .app-pagination-position {
    inline-size: min(14ch, 31vw);
  }
  .app-pagination-position--numeric {
    inline-size: min(13ch, 31vw);
  }
}
</style>
