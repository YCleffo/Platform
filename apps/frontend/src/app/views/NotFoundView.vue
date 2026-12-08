<script setup lang="ts">
import { useRouter } from 'vue-router';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';

const router = useRouter();
</script>

<template>
  <AppPage
    class="not-found"
    width="narrow"
  >
    <AppErrorState
      :title="$t('notFound.title')"
      :message="$t('notFound.text')"
      :heading-level="1"
    >
      <AppButton @click="router.push({ name: 'catalog' })">{{ $t('notFound.back') }}</AppButton>
    </AppErrorState>
  </AppPage>
</template>
