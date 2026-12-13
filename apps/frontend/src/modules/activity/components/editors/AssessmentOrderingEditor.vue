<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import { AppIcon } from '@/shared/ui/icons';
import { actT } from '@/modules/activity/activityI18n';
import type { QuestionEditorProps } from './assessmentEditorTypes';

defineProps<QuestionEditorProps>();
</script>

<template>
  <div class="edu-q-ordering">
    <p class="edu-q-hint">{{ actT('orderingHint') }}</p>
    <div
      v-for="(item, oi) in question.items || []"
      :key="oi"
      class="edu-q-order-row"
    >
      <span class="edu-q-order-idx">{{ oi + 1 }}.</span>
      <AppInput
        :id="`asm-order-item-${question.id}-${oi}`"
        :model-value="item"
        :label="actT('orderingItemPlaceholder')"
        hide-label
        :disabled="isReadOnly"
        :placeholder="actT('orderingItemPlaceholder')"
        @update:model-value="
          question.items![oi] = String($event);
          actions.syncOrderingAnswerKey(question);
        "
      />
      <AppButton
        :label="actT('moveUp')"
        v-if="!isReadOnly"
        type="button"
        :disabled="oi === 0"
        @click="actions.moveOrderingItem(question, oi, -1)"
        variant="secondary"
        size="xs"
        tooltip
      >
        <AppIcon
          name="arrow-up"
          size="var(--icon-control)"
        />
      </AppButton>
      <AppButton
        :label="actT('moveDown')"
        v-if="!isReadOnly"
        type="button"
        :disabled="oi === (question.items?.length ?? 1) - 1"
        @click="actions.moveOrderingItem(question, oi, 1)"
        variant="secondary"
        size="xs"
        tooltip
      >
        <AppIcon
          name="arrow-down"
          size="var(--icon-control)"
        />
      </AppButton>
      <AppButton
        :label="actT('removeOrderingItem')"
        v-if="!isReadOnly && (question.items?.length ?? 0) > 2"
        type="button"
        @click="actions.removeOrderingItem(question, oi)"
        variant="secondary"
        size="xs"
        tooltip
      >
        <AppIcon
          name="close"
          size="var(--icon-control)"
        />
      </AppButton>
    </div>
    <AppButton
      v-if="!isReadOnly"
      type="button"
      @click="actions.addOrderingItem(question)"
      variant="secondary"
      size="s"
    >
      + {{ actT('addOrderingItem') }}
    </AppButton>
  </div>
</template>

<style scoped>
.edu-q-ordering {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.edu-q-order-row {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

.edu-q-hint {
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  margin: 0;
}
</style>
