<script setup lang="ts">
import { useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useEducationI18n } from '../i18n';
import HomeworkForm from './HomeworkForm.vue';
const router = useRouter(),
  { t } = useEducationI18n();
</script>
<template>
  <AppPage>
    <template #header>
      <AppPageHeader
        class="edu-page-title"
        :title="t('education.createHomework')"
        :description="t('education.homeworkDescription')"
        :back-to="'/homework'"
      >
        <template #actions>
          <AppButton
            to="/homework"
            variant="soft"
          >
            {{ t('education.back') }}
          </AppButton>
        </template>
      </AppPageHeader>
    </template>
    <HomeworkForm
      @saved="(detail) => router.replace(`/homework/${detail.assignment.id}`)"
      @cancel="router.push('/homework')"
    />
  </AppPage>
</template>
