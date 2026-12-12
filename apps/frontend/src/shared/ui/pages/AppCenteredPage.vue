<template>
  <main class="app-centered-page">
    <slot />
  </main>
</template>

<style scoped>
.app-centered-page {
  min-block-size: 100dvh;
  padding: var(--space-24) var(--pad-page-mobile-horizontal);
  display: grid;
  place-items: center;
}
</style>
