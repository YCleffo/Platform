<script setup lang="ts">
import { ref, watch } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useOrganizationMutation } from '@/shared/composables/useOrganizationResource';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { activityApi } from '../activityApi';
import { actT } from '../activityI18n';

const props = defineProps<{ organizationId: string; assignmentId: string; disabled?: boolean }>();
const emit = defineEmits<{ revoked: [] }>();
const open = ref(false);
const { busy, error, uncertain, run } = useOrganizationMutation(
  () => props.organizationId,
  () => props.assignmentId,
);
watch([() => props.organizationId, () => props.assignmentId, coreAdminSessionEpoch], () => {
  open.value = false;
});
async function revoke() {
  if (!open.value || props.disabled || busy.value) return;
  // The same assignment ID is safe to retry after a lost response.
  uncertain.value = false;
  await run(
    () => activityApi.revokeAssignment(props.organizationId, props.assignmentId),
    () => {
      open.value = false;
      emit('revoked');
    },
  );
}
</script>

<template>
  <AppButton
    variant="secondary"
    :disabled="disabled || busy"
    @click="open = true"
  >
    {{ actT('revokeAssignment') }}
  </AppButton>
  <AppConfirmDialog
    v-model="open"
    :title="actT('revokeAssignment')"
    :description="actT('revokeAssignmentConfirm')"
    :confirm-label="actT('revokeAssignment')"
    :busy="busy"
    :action-error="error ? resolveErrorMessage(error) : null"
    :confirm-disabled="disabled"
    danger
    @confirm="revoke"
  />
</template>
