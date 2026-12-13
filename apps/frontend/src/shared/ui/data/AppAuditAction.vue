<script lang="ts">
import { codeLabel, isDiagnosticCode } from '@/shared/i18n/codeLabel';

/** The collapsed mobile row uses the same title as the expanded action. */
export function auditActionTitle(code: unknown): string {
  if (typeof code !== 'string' || !code) return '—';
  return codeLabel('audit.actions.' + code, code, 'audit.otherAction');
}
</script>

<script setup lang="ts">
defineProps<{ code: unknown; title: unknown }>();
</script>

<template>
  <span>
    {{ title }}
    <small
      v-if="isDiagnosticCode(code) && !String(title).includes(code)"
      class="audit-action__code"
    >
      {{ code }}
    </small>
  </span>
</template>

<style scoped>
.audit-action__code {
  display: block;
  margin-block-start: var(--space-2);
  color: var(--text-2);
  overflow-wrap: anywhere;
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
