<script setup lang="ts">
import { RouterLink } from 'vue-router';
</script>

<template>
  <div
    class="app-notice app-notice--warning app-notice--flush"
    role="alert"
  >
    <p>{{ $t('security.mfaRequired') }}</p>
    <RouterLink :to="{ name: 'security' }">{{ $t('security.goToSecurity') }}</RouterLink>
  </div>
</template>
