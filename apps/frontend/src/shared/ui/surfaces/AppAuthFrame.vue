<script setup lang="ts">
import AppCard from './AppCard.vue';
</script>

<template>
  <div class="app-auth-frame">
    <AppCard
      class="app-auth-frame__card"
      padding="large"
    >
      <slot />
    </AppCard>
  </div>
</template>

<style scoped>
.app-auth-frame {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  align-items: safe center;
  justify-items: center;
  min-width: 0;
}
.app-auth-frame__card {
  width: min(100%, 420px);
  min-width: 0;
}
</style>
