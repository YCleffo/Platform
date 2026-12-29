<script setup lang="ts">
import { labelWithCode } from '@/shared/i18n/codeLabel';
import { useActionAcknowledgement } from '@/shared/composables/useActionAcknowledgement';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { isRolePermissions } from '@/shared/api/core/rbac';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { loadOrganizationPage } from '@/shared/api/core/organizationPages';
import { isMutationOutcomeUnknown, ApiError, ApiResponseError } from '@/shared/api/errors';
import { writeClipboardText } from '@/shared/browser/clipboard';
import { coreAdminSession } from '@/core/admin/session';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPagination from '@/shared/ui/navigation/AppPagination.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import TypedFields from './TypedFields.vue';
import RecordDetailsDialog from './RecordDetailsDialog.vue';
import {
  initialData,
  serialize,
  operationFields,
  operationPath,
  FormValidationError,
  type Operation,
  type FormData,
} from './form';
const props = defineProps<{
  operation: Operation | null;
  row: Record<string, unknown>;
  sessionKey?: number | string;
  run?: (
    op: Operation,
    path: string,
    body: Record<string, unknown>,
    signal: AbortSignal,
  ) => Promise<unknown>;
}>();
const emit = defineEmits<{ done: []; refresh: [] }>();
const open = defineModel<boolean>({ required: true });
const { t, te } = useI18n();
const toast = useToast();
const data = ref<FormData>({});
const initial = ref('{}');
const error = ref('');
const fieldError = ref('');
const busy = ref(false);
const preparing = ref(false);
const ack = useActionAcknowledgement(
  data,
  () => props.row,
  () => props.operation,
);
const result = ref<unknown>(null);
const page = ref<{ total: number; offset: number; limit: number } | null>(null);
const resultOpen = ref(false);
const unavailable = ref(false);
const stepUp = ref(false);
let originalPermissions: string[] | undefined;
let generation = 0;
let controller: AbortController | undefined;
const uncertain = ref(false);
const reviewed = ref(false);
const mutation = computed(() => props.operation?.method !== 'GET');
const fields = computed(() => (props.operation ? operationFields(props.operation, props.row) : []));
const resultSecret = computed(() =>
  result.value &&
  typeof result.value === 'object' &&
  'secret' in result.value &&
  typeof result.value.secret === 'string'
    ? result.value.secret
    : null,
);

async function copySecret(): Promise<void> {
  const secret = resultSecret.value;
  if (!secret) return;
  const copied = await writeClipboardText(secret);
  if (resultSecret.value !== secret) return;
  if (copied) toast.success(t('developer.secretCopied'));
  else toast.error(t('menus.clipboardUnavailable'));
}

async function closeResult(isOpen: boolean): Promise<void> {
  if (isOpen) return;
  generation++;
  controller?.abort();
  busy.value = false;
  page.value = null;
  result.value = null;
  // Render without the response before the dialog keeps its last frame for the leave animation.
  await nextTick();
  if (result.value === null) resultOpen.value = false;
}

function clear(): void {
  originalPermissions = undefined;
  generation++;
  controller?.abort();
  data.value = {};
  page.value = null;
  result.value = null;
  resultOpen.value = false;
  error.value = '';
  busy.value = false;
  preparing.value = false;
  unavailable.value = false;
  stepUp.value = false;
}
async function prepare(): Promise<void> {
  const op = props.operation;
  if (!op || !open.value) return;
  clear();
  const version = generation;
  const epoch = coreAdminSession.epoch();
  data.value = initialData(fields.value, props.row);
  initial.value = JSON.stringify(data.value);
  ack.value = false;
  fieldError.value = '';
  reviewed.value = false;
  if (!op.prepare) return;
  preparing.value = true;
  controller = new AbortController();
  const timer = setTimeout(() => controller?.abort(), 10000);
  try {
    const path = op.prepare.replace(/\{(\w+)\}/g, (_, key: string) =>
      encodeURIComponent(String(props.row[key] ?? '')),
    );
    const record = await coreAdminHttp.get<Record<string, unknown>>(path, controller.signal);
    if (version !== generation || epoch !== coreAdminSession.epoch()) return;
    if (!record || typeof record !== 'object' || Array.isArray(record))
      throw new ApiResponseError(path);
    if (op.key === 'role.replace') {
      if (!isRolePermissions(record)) throw new ApiResponseError(path);
      originalPermissions = [...record.permissions];
      uncertain.value = false;
    }
    data.value = initialData(fields.value, { ...props.row, ...record });
    initial.value = JSON.stringify(data.value);
  } catch (e) {
    if (version === generation) {
      error.value = resolveErrorMessage(e);
      unavailable.value = true;
    }
  } finally {
    clearTimeout(timer);
    if (version === generation) preparing.value = false;
  }
}
function erasurePreflight(value: unknown, path: string): string[] {
  if (
    !value ||
    typeof value !== 'object' ||
    !('blockers' in value) ||
    !Array.isArray(value.blockers)
  )
    throw new ApiResponseError(path);
  const reasons = value.blockers.map((code: unknown) => {
    if (typeof code !== 'string' || !/^[a-z]+\.[a-z]+\.[a-z_]+$/.test(code))
      throw new ApiResponseError(path);
    const key = 'workbench.blockers.' + code.replaceAll('.', '_');
    if (!te(key)) throw new ApiResponseError(path);
    return t(key);
  });
  return [
    t('workbench.preflightScope'),
    ...(reasons.length ? reasons : [t('workbench.noSharedBlockers')]),
  ];
}
async function submit(offset = 0): Promise<void> {
  const op = props.operation;
  if (
    !op ||
    busy.value ||
    preparing.value ||
    unavailable.value ||
    (op.danger && !ack.value) ||
    (uncertain.value && !reviewed.value)
  )
    return;
  let body: Record<string, unknown>;
  let path: string;
  error.value = '';
  fieldError.value = '';
  try {
    body = serialize(fields.value, data.value);
    path = operationPath(op, props.row, data.value);
    if (op.key === 'role.replace') {
      if (!originalPermissions) throw new ApiResponseError(path);
      body.expectedPermissions = originalPermissions;
    }
    if (op.key === 'account.create' && body.accountType === 'human' && !body.personId)
      throw new FormValidationError('personId', 'required');
    if (op.key === 'hold.create' && body.scopeType === 'subject' && !body.subjectPersonId)
      throw new FormValidationError('subjectPersonId', 'required');
    if (op.key === 'representation.create' && body.subjectPersonId === body.representativePersonId)
      throw new FormValidationError('representativePersonId', 'invalid');
  } catch (e) {
    if (e instanceof FormValidationError) {
      fieldError.value = e.field;
      error.value = t('workbench.invalidField');
    } else error.value = resolveErrorMessage(e);
    return;
  }
  busy.value = true;
  const version = ++generation;
  const epoch = coreAdminSession.epoch();
  controller = new AbortController();
  const timer = setTimeout(() => controller?.abort(), 20000);
  try {
    if (op.method === 'GET' && op.pageSize && !props.run) {
      const response = await loadOrganizationPage(
        path,
        { limit: op.pageSize, offset },
        controller.signal,
      );
      if (version !== generation || epoch !== coreAdminSession.epoch()) return;
      page.value = { total: response.total, offset: response.offset, limit: op.pageSize };
      result.value = response.items;
      open.value = false;
      resultOpen.value = true;
      return;
    }
    const value = props.run
      ? await props.run(op, path, body, controller.signal)
      : op.method === 'GET'
        ? await coreAdminHttp.get<unknown>(path, controller.signal)
        : op.method === 'DELETE'
          ? await coreAdminHttp.delete<unknown>(path, undefined, controller.signal)
          : op.method === 'PATCH'
            ? await coreAdminHttp.patch<unknown>(path, body, controller.signal)
            : op.method === 'PUT'
              ? await coreAdminHttp.put<unknown>(path, body, controller.signal)
              : await coreAdminHttp.post<unknown>(path, body, controller.signal);
    if (version !== generation || (!props.run && epoch !== coreAdminSession.epoch())) return;
    if (value !== undefined && (value === null || typeof value !== 'object'))
      throw new ApiResponseError(path);
    result.value =
      op.key === 'erasure.preflight'
        ? erasurePreflight(value, path)
        : (value ?? { status: 'completed' });
    open.value = false;
    resultOpen.value = op.method !== 'DELETE' || value !== undefined;
    if (op.method === 'DELETE') toast.success(t('workbench.completed'));
    uncertain.value = false;
    if (op.method !== 'GET') emit('done');
  } catch (e) {
    if (version !== generation) return;
    error.value = resolveErrorMessage(e);
    if (
      op.key === 'representation.verify' &&
      e instanceof ApiError &&
      [409, 422].includes(e.status)
    ) {
      error.value = t('workbench.checkRepresentation');
      unavailable.value = true;
      emit('refresh');
    }
    if (op.key === 'role.replace' && e instanceof ApiError && e.status === 409) {
      unavailable.value = true;
      error.value = t('admin.rbacMatrixConflict');
    }
    stepUp.value =
      !!props.run &&
      e instanceof ApiError &&
      ['recent_authentication_required', 'recent_mfa_required', 'mfa_enrollment_required'].includes(
        e.code,
      );
    if (e instanceof ApiError && [403, 404].includes(e.status) && !stepUp.value) {
      data.value = {};
      unavailable.value = true;
      if (page.value) {
        page.value = null;
        result.value = [];
      }
    }
    if (op.method !== 'GET' && isMutationOutcomeUnknown(e)) {
      if (op.key === 'role.replace') unavailable.value = true;
      uncertain.value = true;
      reviewed.value = false;
    }
  } finally {
    clearTimeout(timer);
    if (version === generation) busy.value = false;
  }
}
watch(
  () => [open.value, props.operation, props.row],
  () => {
    if (open.value) void prepare();
    else if (!busy.value) {
      data.value = {};
      controller?.abort();
    }
  },
);
watch(
  () => props.sessionKey,
  () => {
    clear();
    open.value = false;
    uncertain.value = false;
  },
);
onBeforeUnmount(clear);
</script>
<template>
  <AppFormDialog
    v-model="open"
    :title="operation ? t(operation.label) : t('admin.actions')"
    :submitting="busy"
    :confirm-close="mutation && (ack || JSON.stringify(data) !== initial)"
    :action-error="error"
    :action-retry="unavailable && !!operation?.prepare"
    :uncertain="uncertain ? t('workbench.uncertain') : null"
    :submit-label="t(mutation ? 'common.save' : 'workbench.open')"
    :submit-variant="operation?.danger ? 'danger' : 'primary'"
    :submit-disabled="
      !operation ||
      preparing ||
      unavailable ||
      (operation.danger && !ack) ||
      (uncertain && !reviewed)
    "
    @submit="submit()"
    @retry-action="prepare"
  >
    <template
      v-if="stepUp"
      #before
    >
      <slot name="authorization" />
    </template>
    <p
      v-if="row.name || row.displayName || row.label || row.id"
      class="app-secondary-text app-multiline"
    >
      {{
        operation?.key.startsWith('role.') && typeof row.name === 'string'
          ? labelWithCode(row.name, row.code)
          : row.name || row.displayName || row.label || row.id
      }}
      <span v-if="operation && fields.length < operation.fields.length && row.name">
        · {{ row.id }}
      </span>
    </p>
    <AppContentState
      :loading="preparing"
      loading-variant="text"
      :loading-lines="3"
    >
      <TypedFields
        v-if="operation && !unavailable"
        v-model="data"
        :fields="fields"
        :row="row"
        :disabled="busy || preparing"
        :error-field="fieldError"
      />
    </AppContentState>
    <AppCheckbox
      v-if="uncertain"
      id="wb-reviewed"
      v-model="reviewed"
      :label="t('workbench.reviewed')"
      :disabled="busy"
    />
    <AppCheckbox
      v-if="operation?.danger"
      id="wb-ack"
      v-model="ack"
      :label="t('workbench.confirmAction')"
      :disabled="busy"
    />
  </AppFormDialog>
  <RecordDetailsDialog
    :model-value="resultOpen"
    :confirm-close="resultSecret ? 'sensitive' : false"
    :title="t('admin.response')"
    :data="result"
    @update:model-value="closeResult"
  >
    <template #notice>
      <slot
        v-if="resultOpen"
        name="result-notice"
        :result="result"
      />
      <AppPagination
        v-if="page"
        v-bind="page"
        :label="t('admin.response')"
        :loading="busy"
        @update:offset="submit"
      />
      <p
        v-if="operation?.pageSize && error"
        role="alert"
      >
        {{ error }}
      </p>
      <p
        v-if="mutation"
        role="status"
      >
        {{ t('workbench.completed') }}
      </p>
      <p
        v-if="resultSecret"
        role="alert"
      >
        {{ t('workbench.secretOnce') }}
      </p>
      <AppButton
        v-if="resultSecret"
        leading-icon="copy"
        variant="secondary"
        @click="copySecret"
      >
        {{ t('developer.copySecret') }}
      </AppButton>
    </template>
  </RecordDetailsDialog>
</template>
