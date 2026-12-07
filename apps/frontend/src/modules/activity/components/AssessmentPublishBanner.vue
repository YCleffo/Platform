<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { useEducationI18n } from '@/modules/education/i18n';

defineProps<{
  editingNewVersion: boolean;
  saving: boolean;
  publishing: boolean;
}>();

const emit = defineEmits<{
  duplicate: [];
  editNewVersion: [];
}>();

const { t } = useEducationI18n();
</script>

<template>
  <div class="edu-immutable-banner">
    <div class="edu-immutable-banner__text">
      <strong>
        {{
          editingNewVersion ? t('education.editNewVersion') : t('education.publishedImmutableTitle')
        }}
      </strong>
      <p>
        {{
          editingNewVersion
            ? t('education.newVersionDraftNotice')
            : t('education.publishedImmutableDesc')
        }}
      </p>
    </div>
    <div class="edu-immutable-banner__actions">
      <AppButton
        type="button"
        :disabled="saving || publishing"
        @click="emit('duplicate')"
        variant="secondary"
        size="s"
      >
        {{ t('education.duplicateAsDraft') }}
      </AppButton>
      <AppButton
        v-if="!editingNewVersion"
        type="button"
        @click="emit('editNewVersion')"
        variant="primary"
        size="s"
      >
        {{ t('education.editNewVersion') }}
      </AppButton>
    </div>
  </div>
</template>

<style scoped>
.edu-immutable-banner {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-12);
  padding: var(--space-12) var(--space-16);
  border-radius: var(--radius-control-s);
  border: 1px solid var(--accent);
  background: color-mix(in srgb, var(--accent) 8%, var(--surface));
}

.edu-immutable-banner__text p {
  margin: var(--space-4) 0 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}

.edu-immutable-banner__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}
</style>
