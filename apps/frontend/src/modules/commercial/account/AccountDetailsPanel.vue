<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import AppMetadataList from '@/shared/ui/surfaces/AppMetadataList.vue';
import type { AppMetadataItem } from '@/shared/ui/surfaces/AppMetadataList.vue';
import type { CommercialAccountDetail } from '@/shared/types';

const props = defineProps<{ account: CommercialAccountDetail }>();

const { t, locale } = useI18n();

const items = computed<AppMetadataItem[]>(() => {
  const list: AppMetadataItem[] = [
    { key: 'code', label: t('account.code'), value: props.account.code, mono: true },
  ];
  if (props.account.legal_name) {
    list.push({ key: 'legalName', label: t('account.legalName'), value: props.account.legal_name });
  }
  list.push(
    { key: 'role', label: t('account.yourRole'), value: t(`cabinet.role_${props.account.role}`) },
    {
      key: 'createdAt',
      label: t('account.createdAt'),
      value: formatDateTime(props.account.created_at, locale.value),
    },
    {
      key: 'updatedAt',
      label: t('account.updatedAt'),
      value: formatDateTime(props.account.updated_at, locale.value),
    },
  );
  return list;
});
</script>

<template>
  <AppMetadataList :items="items" />
</template>
