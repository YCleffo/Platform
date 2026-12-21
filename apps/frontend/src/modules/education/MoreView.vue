<script setup lang="ts">
import { computed } from 'vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppMobileMenuSection from '@/app/layouts/AppMobileMenuSection.vue';
import { useEducationNavigation } from './secondaryNavigation';
import { useEducationI18n } from './i18n';

const { t } = useEducationI18n();
const { secondaryLinks } = useEducationNavigation();
const links = computed(() =>
  secondaryLinks.value.map((link) => ({
    routeName: link.route,
    icon: link.icon,
    label: t(link.label),
  })),
);
</script>

<template>
  <AppPage>
    <template #header>
      <AppPageHeader :title="t('education.more')" />
    </template>
    <AppMobileMenuSection
      :links="links"
      active-route=""
      :label="t('menus.tools')"
    />
  </AppPage>
</template>
