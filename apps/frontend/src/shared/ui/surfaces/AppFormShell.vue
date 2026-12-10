<script setup lang="ts">
interface Props {
  title: string;
  error?: string | null;
  centered?: boolean;
  nativeValidation?: boolean;
}

withDefaults(defineProps<Props>(), {
  error: null,
  centered: false,
  nativeValidation: false,
});
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
  <section
    class="app-form-shell"
    :class="{ 'app-form-shell--centered': centered }"
  >
    <div
      v-if="$slots.icon"
      class="app-form-shell__icon"
    >
      <slot name="icon" />
    </div>
    <h1 class="app-form-shell__title">{{ title }}</h1>
    <p
      v-if="error"
      class="app-form-shell__error"
      role="alert"
    >
      {{ error }}
    </p>
    <div class="app-form-shell__body">
      <form
        v-if="$slots.form"
        class="app-form-shell__form"
        :novalidate="!nativeValidation"
        @submit.prevent="emit('submit')"
      >
        <slot name="form" />
        <div
          v-if="$slots['form-footer']"
          class="app-form-shell__form-footer"
        >
          <slot name="form-footer" />
        </div>
      </form>
      <slot v-else />
    </div>
  </section>
</template>

<style scoped>
.app-form-shell {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-8);
}

.app-form-shell--centered {
  text-align: center;
  justify-items: center;
}

.app-form-shell__icon {
  display: flex;
  justify-content: center;
  margin-bottom: var(--space-4);
}

.app-form-shell__title {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  letter-spacing: var(--type-h1-tracking);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.app-form-shell__error {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--danger-text);
  transition: var(--theme-transition);
}

.app-form-shell__body {
  margin-top: var(--space-8);
  width: 100%;
}

.app-form-shell__form {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  text-align: start;
}

.app-form-shell__form-footer {
  display: grid;
  gap: var(--space-8);
  text-align: center;
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.app-form-shell__form-footer :slotted(p) {
  margin: 0;
}
</style>
