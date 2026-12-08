<script setup lang="ts">
import { useRouter } from 'vue-router';
import HomeworkForm from './HomeworkForm.vue';

const router = useRouter();
</script>

<template>
  <HomeworkForm
    @saved="(detail) => router.replace(`/homework/${detail.assignment.id}`)"
    @cancel="router.push('/homework')"
  />
</template>
