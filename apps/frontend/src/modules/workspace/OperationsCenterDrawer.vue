<script setup lang="ts">
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { formatDateTime } from '@/shared/formatting/date';
import { formatPercent } from '@/shared/formatting/number';
import { Clock, RotateCw } from '@/shared/ui/icons';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { useOperationsCenter } from './useOperationsCenter';
import { operationError, operationStatusLabel, operationTitle } from './workspaceLabels';

const { t, locale } = useI18n();
const operations = useOperationsCenter();
const auth = useAdminAuthStore();
const toast = useToast();

const open = computed({
  get: () => operations.drawerOpen,
  set: (val: boolean) => {
    operations.drawerOpen = val;
  },
});

const hasAnyItems = computed(
  () =>
    operations.runningUploads.length > 0 ||
    operations.runningOperations.length > 0 ||
    operations.undoableOperations.length > 0 ||
    operations.scheduledOperations.length > 0 ||
    operations.failedOperations.length > 0 ||
    operations.failedUploads.length > 0 ||
    operations.completedOperations.length > 0 ||
    operations.finishedUploads.length > 0,
);

async function handleUndo(opId: string): Promise<void> {
  const res = await operations.undoOperation(opId);
  if (!res) return;
  if (res.ok) {
    toast.success(t('workspace.opsUndoneLabel'));
  } else if (res.message) {
    toast.error(res.message);
  }
}

async function handleCancelOp(opId: string): Promise<void> {
  try {
    const op = await operations.cancelOperation(opId);
    if (op?.status === 'cancelled') toast.info(t('workspace.opsCancelledLabel'));
  } catch (caught) {
    const message = resolveErrorMessage(caught);
    if (message) toast.error(message);
  }
}

async function handleRetryOp(opId: string): Promise<void> {
  try {
    const op = await operations.retryOperation(opId);
    if (op) toast.info(operationStatusLabel(op.status));
  } catch (caught) {
    const message = resolveErrorMessage(caught);
    if (message) toast.error(message);
  }
}

async function handleCancelUpload(uploadId: string): Promise<void> {
  if (await operations.cancelUpload(uploadId)) toast.info(t('workspace.uploadCancelled'));
}

async function saveUpload(uploadId: string): Promise<void> {
  try {
    if (await operations.saveUpload(uploadId)) toast.success(t('workspace.savedToHistory'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

watch(
  open,
  (isOpen) => {
    if (isOpen) void operations.syncOperations();
  },
  { immediate: true },
);
</script>

<template>
  <AppDialog
    v-model="open"
    placement="end"
    :title="$t('workspace.operationsTitle')"
    data-testid="operations-drawer"
  >
    <template #header-actions>
      <AppIconButton
        :label="$t('workspace.opsRefresh')"
        :disabled="operations.loading"
        @click="operations.syncOperations()"
      >
        <RotateCw
          size="var(--icon-control)"
          aria-hidden="true"
        />
      </AppIconButton>
    </template>

    <div class="ops-drawer__feed">
      <p
        v-if="operations.error"
        class="ops-drawer__error"
        role="alert"
      >
        {{ operations.error }}
      </p>

      <p
        v-if="operations.loading && !hasAnyItems"
        class="ops-drawer__loading"
        role="status"
      >
        {{ $t('common.loading') }}
      </p>

      <AppEmptyState
        v-if="!hasAnyItems && !operations.loading"
        :title="$t('workspace.operationsEmpty')"
      />

      <!-- Running uploads & active operations -->
      <section
        v-if="operations.runningUploads.length > 0 || operations.runningOperations.length > 0"
        class="ops-drawer__section"
      >
        <h3 class="ops-drawer__section-title">{{ $t('workspace.opsRunning') }}</h3>

        <article
          v-for="upload in operations.runningUploads"
          :key="upload.id"
          class="ops-drawer__card"
          data-testid="operations-upload-item"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">{{ upload.label }}</strong>
            <span class="ops-drawer__pct">
              {{
                upload.percent !== null
                  ? formatPercent(upload.percent, locale)
                  : $t('workspace.opsIndeterminate')
              }}
            </span>
          </div>
          <AppProgress
            :label="`${t('common.progress')}: ${upload.label}`"
            :value="upload.percent"
            :indeterminate="upload.indeterminate || upload.percent === null"
            size="s"
          />
          <div class="ops-drawer__card-actions">
            <AppButton
              icon="close"
              :label="$t('workspace.opsCancel')"
              size="s"
              variant="secondary"
              data-testid="upload-cancel-btn"
              @click="handleCancelUpload(upload.id)"
            />
          </div>
        </article>

        <article
          v-for="op in operations.runningOperations"
          :key="op.id"
          class="ops-drawer__card"
          data-testid="operations-running-item"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">
              {{ operationTitle(op.actionCode, op.title) }}
            </strong>
            <AppBadge variant="primary">
              {{ operationStatusLabel(op.status) }}
            </AppBadge>
          </div>
          <p
            v-if="op.description"
            class="ops-drawer__card-desc"
          >
            {{ op.description }}
          </p>
          <AppProgress
            v-if="typeof op.progress === 'number'"
            :label="`${t('common.progress')}: ${operationTitle(op.actionCode, op.title)}`"
            :value="op.progress"
            size="s"
          />
          <div
            v-if="op.canCancel !== false"
            class="ops-drawer__card-actions"
          >
            <AppButton
              icon="close"
              :label="$t('workspace.opsCancel')"
              size="s"
              variant="secondary"
              :loading="operations.isOperationBusy(op.id)"
              data-testid="operation-cancel-btn"
              @click="handleCancelOp(op.id)"
            />
          </div>
        </article>
      </section>

      <!-- Undoable -->
      <section
        v-if="operations.undoableOperations.length > 0"
        class="ops-drawer__section"
      >
        <h3 class="ops-drawer__section-title">{{ $t('workspace.opsUndoable') }}</h3>
        <article
          v-for="op in operations.undoableOperations"
          :key="op.id"
          class="ops-drawer__card ops-drawer__card--undoable"
          data-testid="operations-undoable-item"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">
              {{ operationTitle(op.actionCode, op.title) }}
            </strong>
            <AppBadge variant="warning">
              <Clock
                size="var(--icon-xxs)"
                aria-hidden="true"
              />
              {{
                $t('workspace.opsUndoRemaining', {
                  seconds: operations.undoRemainingFor(op.id, op.undoDeadline),
                })
              }}
            </AppBadge>
          </div>
          <p
            v-if="op.description"
            class="ops-drawer__card-desc"
          >
            {{ op.description }}
          </p>
          <div class="ops-drawer__card-actions">
            <AppButton
              icon="undo"
              :label="$t('workspace.opsUndo')"
              size="s"
              variant="primary"
              :loading="operations.isOperationBusy(op.id)"
              data-testid="operation-undo-btn"
              @click="handleUndo(op.id)"
            />
          </div>
        </article>
      </section>

      <!-- Scheduled / Deferred -->
      <section
        v-if="operations.scheduledOperations.length > 0"
        class="ops-drawer__section"
      >
        <h3 class="ops-drawer__section-title">{{ $t('workspace.opsScheduled') }}</h3>
        <article
          v-for="op in operations.scheduledOperations"
          :key="op.id"
          class="ops-drawer__card"
          data-testid="operations-scheduled-item"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">
              {{ operationTitle(op.actionCode, op.title) }}
            </strong>
            <AppBadge variant="neutral">
              {{ operationStatusLabel(op.status) }}
            </AppBadge>
          </div>
          <time
            v-if="op.scheduledFor"
            :datetime="op.scheduledFor"
            class="ops-drawer__card-desc"
          >
            {{ formatDateTime(op.scheduledFor, locale, auth.identity?.timezone ?? undefined) }}
          </time>
          <div
            v-if="op.canCancel !== false"
            class="ops-drawer__card-actions"
          >
            <AppButton
              icon="close"
              :label="$t('workspace.opsCancel')"
              size="s"
              variant="secondary"
              :loading="operations.isOperationBusy(op.id)"
              data-testid="operation-cancel-btn"
              @click="handleCancelOp(op.id)"
            />
          </div>
        </article>
      </section>

      <!-- Failed -->
      <section
        v-if="operations.failedOperations.length > 0 || operations.failedUploads.length > 0"
        class="ops-drawer__section"
      >
        <h3 class="ops-drawer__section-title">{{ $t('workspace.opsFailed') }}</h3>
        <article
          v-for="upload in operations.failedUploads"
          :key="upload.id"
          class="ops-drawer__card ops-drawer__card--failed"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">{{ upload.label }}</strong>
            <AppBadge variant="danger">{{ $t('workspace.opsFailedLabel') }}</AppBadge>
          </div>
          <p
            v-if="upload.error"
            class="ops-drawer__error"
          >
            {{ upload.error }}
          </p>
        </article>
        <article
          v-for="op in operations.failedOperations"
          :key="op.id"
          class="ops-drawer__card ops-drawer__card--failed"
          data-testid="operations-failed-item"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">
              {{ operationTitle(op.actionCode, op.title) }}
            </strong>
            <AppBadge variant="danger">{{ operationStatusLabel(op.status) }}</AppBadge>
          </div>
          <p
            v-if="op.errorCode || op.errorMessage"
            class="ops-drawer__error"
          >
            {{ operationError(op.errorCode) }}
          </p>
          <div
            v-if="op.canRetry !== false"
            class="ops-drawer__card-actions"
          >
            <AppButton
              icon="restart"
              :label="$t('workspace.opsRetry')"
              size="s"
              variant="secondary"
              :loading="operations.isOperationBusy(op.id)"
              data-testid="operation-retry-btn"
              @click="handleRetryOp(op.id)"
            />
          </div>
        </article>
      </section>

      <!-- Completed & History -->
      <section
        v-if="operations.completedOperations.length > 0 || operations.finishedUploads.length > 0"
        class="ops-drawer__section"
      >
        <div class="ops-drawer__section-head">
          <h3 class="ops-drawer__section-title">{{ $t('workspace.opsCompleted') }}</h3>
          <AppButton
            size="s"
            variant="ghost"
            @click="operations.clearCompleted()"
          >
            {{ $t('workspace.opsClearCompleted') }}
          </AppButton>
        </div>
        <article
          v-for="upload in operations.finishedUploads"
          :key="upload.id"
          class="ops-drawer__card"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">{{ upload.label }}</strong>
            <AppBadge :variant="upload.status === 'cancelled' ? 'neutral' : 'success'">
              {{
                upload.status === 'cancelled'
                  ? $t('workspace.opsCancelledLabel')
                  : $t('workspace.opsCompletedLabel')
              }}
            </AppBadge>
          </div>
          <AppButton
            v-if="operations.canSaveUpload(upload)"
            variant="secondary"
            size="s"
            :loading="operations.isOperationBusy(upload.id)"
            @click="saveUpload(upload.id)"
          >
            {{ $t('workspace.saveToHistory') }}
          </AppButton>
        </article>
        <article
          v-for="op in operations.completedOperations"
          :key="op.id"
          class="ops-drawer__card"
        >
          <div class="ops-drawer__card-head">
            <strong class="ops-drawer__card-title">
              {{ operationTitle(op.actionCode, op.title) }}
            </strong>
            <AppBadge :variant="op.status === 'completed' ? 'success' : 'neutral'">
              {{ operationStatusLabel(op.status) }}
            </AppBadge>
          </div>
          <span
            v-if="op.entityType === 'workspace.upload'"
            class="text-muted"
          >
            {{ formatDateTime(op.createdAt, locale, auth.identity?.timezone ?? undefined) }}
          </span>
        </article>
      </section>
    </div>
  </AppDialog>
</template>

<style scoped>
.ops-drawer__feed {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.ops-drawer__section {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.ops-drawer__section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

.ops-drawer__section-title {
  color: var(--text-3);
  font-size: var(--type-overline-label-size);
  line-height: var(--type-overline-label-line);
  font-weight: var(--type-overline-label-weight);
  text-transform: uppercase;
}

.ops-drawer__card {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
  padding: var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

.ops-drawer__card--undoable {
  border-color: var(--accent);
}

.ops-drawer__card--failed {
  border-color: var(--danger);
}

.ops-drawer__card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-8);
}

.ops-drawer__card-title {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.ops-drawer__card-desc {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.ops-drawer__pct {
  color: var(--accent-text);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
}

.ops-drawer__card-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.ops-drawer__error {
  color: var(--danger-text);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
