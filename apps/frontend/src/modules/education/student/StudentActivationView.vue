<script setup lang="ts">
import AppCenteredPage from '@/shared/ui/pages/AppCenteredPage.vue';
import { onScopeDispose, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { ApiError } from '@/shared/api/errors';
import { educationApi } from '../api';
import { useEducationI18n } from '../i18n';
import { useEducationError } from '../resources';
const { t } = useEducationI18n();
const issue = useEducationError();
const router = useRouter();
const code = ref('');
const busy = ref(false);
const error = ref('');
let controller: AbortController | null = null;
function reset(): void {
  controller?.abort();
  controller = null;
  code.value = '';
  busy.value = false;
  error.value = '';
}
watch(coreAdminSessionEpoch, reset, { flush: 'sync' });
onScopeDispose(reset);
async function activate(): Promise<void> {
  if (busy.value || !code.value.trim()) return;
  const request = new AbortController();
  const epoch = coreAdminSession.epoch();
  const current = () => !request.signal.aborted && epoch === coreAdminSession.epoch();
  controller = request;
  busy.value = true;
  error.value = '';
  try {
    await educationApi.activateStudent(code.value.trim(), request.signal);
    if (current()) await router.replace('/student/home');
  } catch (failure) {
    if (current())
      error.value =
        failure instanceof ApiError && [404, 409, 410, 422].includes(failure.status)
          ? t('education.invalidInvite')
          : issue(failure);
  } finally {
    if (controller === request) {
      controller = null;
      busy.value = false;
    }
  }
}
</script>
<template>
  <AppCenteredPage>
    <AppFormPage
      :title="t('education.activateStudentAccount')"
      :action-error="error"
      :submitting="busy"
      :submit-disabled="!code.trim()"
      :submit-label="t('education.activate')"
      cancel-to="/student"
      :cancel-label="t('education.studentCabinet')"
      @submit="activate"
    >
      <AppInput
        id="education-student-invite"
        :hint="t('education.studentActivationHint')"
        v-model="code"
        :label="t('education.inviteCode')"
        maxlength="64"
        autocomplete="off"
        required
        :disabled="busy"
      />
    </AppFormPage>
  </AppCenteredPage>
</template>
