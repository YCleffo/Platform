import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  platformAdminApi,
  type OrganizationStatus,
  type PlatformOrganization,
} from '@/shared/api/core/platformAdmin';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from '../useAdminOperation';
import { useSuperadminList } from './useSuperadminList';

export function useSuperadminOrganizations() {
  const { t } = useI18n();
  const toast = useToast();
  const mutation = useAdminOperation();
  const {
    items: organizations,
    loading,
    error,
    load,
  } = useSuperadminList(() => platformAdminApi.listOrganizations());

  const saving = ref(false);
  const showCreateModal = ref(false);
  const newOrg = ref({ name: '', slug: '' });
  const showStatusModal = ref(false);
  const editingOrg = ref<PlatformOrganization | null>(null);
  const selectedStatus = ref<OrganizationStatus>('active');
  const statusOptions = computed(() => [
    { value: 'active', label: t('platformAdmin.orgStatus_active') },
    { value: 'suspended', label: t('platformAdmin.orgStatus_suspended') },
    { value: 'archived', label: t('platformAdmin.orgStatus_archived') },
  ]);

  async function createOrganization(): Promise<void> {
    const name = newOrg.value.name.trim();
    const slug = newOrg.value.slug.toLowerCase().trim();
    if (!name || !slug) return;

    const op = mutation.begin();
    saving.value = true;
    try {
      const created = await platformAdminApi.createOrganization({ name, slug });
      if (!mutation.current(op)) return;
      organizations.value = [created, ...organizations.value];
      showCreateModal.value = false;
      newOrg.value = { name: '', slug: '' };
      toast.success(t('platformAdmin.orgCreated'));
    } catch (caught) {
      if (!mutation.current(op)) return;
      toast.error(resolveErrorMessage(caught));
    } finally {
      if (mutation.current(op)) saving.value = false;
    }
  }

  function openStatusModal(org: PlatformOrganization): void {
    editingOrg.value = org;
    selectedStatus.value = org.status;
    showStatusModal.value = true;
  }

  async function updateStatus(): Promise<void> {
    const org = editingOrg.value;
    if (!org) return;

    const op = mutation.begin();
    saving.value = true;
    try {
      const updated = await platformAdminApi.updateOrganization(org.id, {
        status: selectedStatus.value,
      });
      if (!mutation.current(op)) return;
      organizations.value = organizations.value.map((item) =>
        item.id === updated.id ? updated : item,
      );
      showStatusModal.value = false;
      toast.success(t('platformAdmin.orgUpdated'));
    } catch (caught) {
      if (!mutation.current(op)) return;
      toast.error(resolveErrorMessage(caught));
    } finally {
      if (mutation.current(op)) saving.value = false;
    }
  }

  return {
    organizations,
    loading,
    error,
    load,
    saving,
    showCreateModal,
    newOrg,
    showStatusModal,
    editingOrg,
    selectedStatus,
    statusOptions,
    createOrganization,
    openStatusModal,
    updateStatus,
  };
}
