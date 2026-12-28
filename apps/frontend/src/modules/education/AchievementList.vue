<script setup lang="ts">
import { formatDate } from '@/shared/formatting/date';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { AppIcon } from '@/shared/ui/icons';
import { achievementText, useEducationI18n } from './i18n';
import type { Achievement } from './activityTypes';
defineProps<{ items: Achievement[]; compact?: boolean }>();
const { t, locale } = useEducationI18n();
</script>
<template>
  <p
    v-if="!items.length"
    class="app-secondary-text"
  >
    {{ t('education.parentNoAchievements') }}
  </p>
  <ul
    v-else
    class="app-card-grid"
    :class="{ 'edu-achievements--compact': compact }"
  >
    <AppCard
      v-for="item in items"
      :key="`${item.code}:${item.ruleVersion}`"
      class="edu-achievement"
      :class="{ 'edu-achievement--unlocked': item.unlockedAt }"
      as="li"
    >
      <span
        class="edu-achievement__badge"
        aria-hidden="true"
      >
        <AppIcon
          :name="item.unlockedAt ? 'star' : 'star-off'"
          size="var(--icon-m)"
        />
      </span>
      <div>
        <strong>{{ achievementText(item) }}</strong>
        <p class="app-secondary-text">{{ achievementText(item, 'description') }}</p>
        <p
          v-if="item.unlockedAt"
          class="app-caption"
        >
          <span>{{ t('education.achievementUnlocked') }} ·</span>
          <time :datetime="item.unlockedAt">
            {{ formatDate(item.unlockedAt, locale) }}
          </time>
        </p>
        <template v-else>
          <p class="app-caption">
            {{ t('education.achievementLocked') }} · {{ item.progress.current }} /
            {{ item.progress.target }}
          </p>
          <AppProgress
            v-if="item.progress.target > 0"
            class="edu-achievement__progress"
            :value="item.progress.current"
            :max="item.progress.target"
            :label="achievementText(item)"
          />
        </template>
      </div>
    </AppCard>
  </ul>
</template>

<style scoped>
.edu-achievement__progress {
  max-inline-size: 25rem;
  margin-block: var(--space-10);
}
.edu-achievement {
  display: flex;
  gap: var(--space-12);
  align-items: flex-start;
  margin: 0;
  min-width: 0;
}
.edu-achievement__badge {
  display: grid;
  place-items: center;
  flex: 0 0 var(--control-size-m);
  width: var(--control-size-m);
  height: var(--control-size-m);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-circle);
  font-size: var(--type-display-size);
  line-height: var(--type-display-line);
  font-weight: var(--type-display-weight);
  color: var(--text-3);
  background: var(--surface-2);
}
.edu-achievement--unlocked .edu-achievement__badge {
  color: var(--accent-text);
  background: var(--accent-soft);
  border-color: var(--accent);
}
.edu-achievement p {
  margin: var(--space-4) 0 0;
  overflow-wrap: anywhere;
}
</style>
