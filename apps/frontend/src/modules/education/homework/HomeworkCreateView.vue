<script setup lang="ts">
import { useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useEducationI18n } from '../i18n';
import HomeworkForm from './HomeworkForm.vue';
const router = useRouter(),
  { t } = useEducationI18n();
</script>
<template>
  <section>
    <header class="edu-page-title">
      <div>
        <h1>{{ t('education.createHomework') }}</h1>
        <p class="edu-page-description">{{ t('education.homeworkDescription') }}</p>
      </div>
      <div class="edu-page-title__actions">
        <AppButton
          to="/homework"
          variant="soft"
        >
          {{ t('education.back') }}
        </AppButton>
      </div>
    </header>
    <HomeworkForm
      @saved="(detail) => router.replace(`/homework/${detail.assignment.id}`)"
      @cancel="router.push('/homework')"
    />
  </section>
</template>
