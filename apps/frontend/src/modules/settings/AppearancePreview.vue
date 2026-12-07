<script setup lang="ts">
import { ref } from 'vue';
import type { Density } from '@/app/appearance';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';

defineProps<{ density: Density }>();

const previewName = ref('Platform');
const dialogOpen = ref(false);
const spinning = ref(false);
const previewSelected = ref(true);
</script>

<template>
  <aside
    class="appearance-view__preview"
    :aria-label="$t('appearance.preview')"
  >
    <AppCard padding="large">
      <div class="appearance-preview__body">
        <div class="appearance-view__preview-heading">
          <span class="appearance-view__eyebrow">{{ $t('appearance.preview') }}</span>
          <AppBadge variant="primary">
            {{ $t(`appearance.density_${density}`) }}
          </AppBadge>
        </div>
        <h2>{{ $t('appearance.previewTitle') }}</h2>
        <p class="appearance-view__note">{{ $t('appearance.previewDescription') }}</p>
        <AppInput
          id="appearance-preview-input"
          v-model="previewName"
          :label="$t('appearance.exampleField')"
        />
        <AppCheckbox
          id="appearance-preview-checkbox"
          v-model="previewSelected"
          :label="$t('controls.previewSelection')"
        />
        <div class="appearance-view__buttons">
          <AppButton
            :loading="spinning"
            @click="dialogOpen = true"
          >
            {{ $t('appearance.primaryButton') }}
          </AppButton>
          <AppButton
            variant="secondary"
            @click="spinning = !spinning"
          >
            {{ spinning ? $t('appearance.stop') : $t('appearance.play') }}
          </AppButton>
        </div>
        <AppSkeleton
          variant="text"
          :lines="2"
        />
        <p class="appearance-view__note">{{ $t('appearance.previewHint') }}</p>
      </div>
    </AppCard>
    <AppDialog
      v-model="dialogOpen"
      :title="$t('appearance.previewTitle')"
      :description="$t('appearance.previewDescription')"
    >
      <AppButton
        block
        @click="dialogOpen = false"
      >
        {{ $t('common.close') }}
      </AppButton>
    </AppDialog>
  </aside>
</template>

<style scoped>
.appearance-view__preview {
  min-width: 0;
}
.appearance-preview__body {
  display: grid;
  gap: var(--space-20);
}
.appearance-view__preview h2 {
  margin: 0;
  font-size: var(--type-h2-size);
  font-weight: var(--type-h2-weight);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
}
.appearance-view__preview-heading {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--gap-s);
}
.appearance-view__eyebrow {
  font-size: var(--type-body-caption-size);
  font-weight: var(--type-body-caption-weight);
  line-height: var(--type-body-caption-line);
  color: var(--text-3);
  text-transform: uppercase;
  letter-spacing: 0.08em;
  transition: var(--theme-transition);
}
.appearance-view__buttons {
  display: flex;
  gap: var(--gap-s);
  flex-wrap: wrap;
}
.appearance-view__note {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
</style>
