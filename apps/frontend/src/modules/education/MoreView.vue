<script setup lang="ts">
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { teacherCourseLinks, teacherResourceLinks } from './secondaryNavigation';
import { useEducationI18n } from './i18n';

const { t } = useEducationI18n();
</script>

<template>
  <AppPage>
    <template #header>
      <AppPageHeader :title="t('education.more')" />
    </template>
    <nav
      class="edu-toolbar"
      :aria-label="t('menus.tools')"
    >
      <RouterLink
        v-for="link in [...teacherCourseLinks, ...teacherResourceLinks]"
        :key="link.route"
        class="app-compact-link"
        :to="{ name: link.route }"
      >
        {{ t(link.label) }}
      </RouterLink>
    </nav>
  </AppPage>
</template>

<style scoped>
.edu-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-10);
  align-items: center;
  margin: var(--space-12) 0;
}
</style>
