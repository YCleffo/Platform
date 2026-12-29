<script setup lang="ts">
import { useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';

const router = useRouter();
</script>

<template>
  <AppPage
    class="not-found"
    width="narrow"
  >
    <template #header>
      <AppPageHeader :title="$t('notFound.title')" />
    </template>
    <AppErrorState :message="$t('notFound.text')">
      <AppButton @click="router.push({ name: 'catalog' })">{{ $t('notFound.back') }}</AppButton>
    </AppErrorState>
  </AppPage>
</template>
