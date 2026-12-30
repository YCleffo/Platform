<script setup lang="ts">
import { computed, provide, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { AppIcon } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { flatCardElevation } from '@/shared/ui/surfaces/cardElevation';
import PlatformScene from './PlatformScene.vue';

provide(flatCardElevation, ref(true));
const { t } = useI18n();
const education = useRouter().hasRoute('education-contexts');
const examples = {
  team: ['chat', 'drive', 'search'],
  meeting: ['calendar', 'call', 'notes'],
  lesson: ['schedule', 'homework', 'results'],
} as const;
const icons = {
  chat: 'message',
  drive: 'folder-open',
  search: 'search',
  calendar: 'calendar',
  call: 'phone',
  notes: 'pin',
  schedule: 'clock',
  homework: 'checklist',
  results: 'book',
};
const topics = computed(() =>
  Object.keys(examples)
    .filter((value) => value !== 'lesson' || education)
    .map((value) => ({ value, label: t(`platform.${value}`) })),
);
const current = ref('team');
const selected = computed(() => examples[current.value as keyof typeof examples]);
</script>

<template>
  <AppPage
    class="platform"
    width="standard"
  >
    <template #header>
      <div class="platform__intro">
        <div class="platform__copy">
          <AppPageHeader
            :title="t('platform.title')"
            size="hero"
          />
          <p class="platform__description">
            {{ t('platform.description') }}
            <template v-if="education">{{ t('platform.school') }}</template>
          </p>
          <div class="platform__actions">
            <AppButton
              size="l"
              :to="{ name: 'register' }"
            >
              {{ t('platform.start') }}
              <AppIcon
                name="arrow-right"
                size="var(--icon-s)"
              />
            </AppButton>
            <AppButton
              variant="secondary"
              size="l"
              :to="{ name: 'catalog' }"
            >
              {{ t('nav.catalog') }}
            </AppButton>
          </div>
        </div>
        <PlatformScene :layer="topics.findIndex((topic) => topic.value === current)" />
      </div>
    </template>

    <div class="platform__tour">
      <AppTabs
        v-model="current"
        :items="topics"
        :label="t('platform.tour')"
      >
        <template #panel>
          <div class="platform__steps">
            <AppPageSection
              v-for="item in selected"
              :key="item"
              :title="t(`platform.${item}.title`)"
              class="platform__step"
              padding="compact"
            >
              <template #actions>
                <AppIcon
                  class="platform__icon"
                  :name="icons[item]"
                  size="var(--icon-l)"
                />
              </template>
              <p>{{ t(`platform.${item}.body`) }}</p>
            </AppPageSection>
          </div>
        </template>
      </AppTabs>
    </div>

    <template #footer>
      <div class="platform__links">
        <AppButton
          variant="text"
          :to="{ name: 'plans' }"
        >
          {{ t('plans.compareTitle') }}
        </AppButton>
        <AppButton
          variant="text"
          :to="{ name: 'legal' }"
        >
          {{ t('billing.legal') }}
        </AppButton>
      </div>
    </template>
  </AppPage>
</template>

<style scoped>
.platform {
  align-content: start;
  gap: var(--space-16);
  padding-block: var(--space-16) max(var(--space-12), env(safe-area-inset-bottom));
}

.platform__intro,
.platform__copy,
.platform__tour,
.platform__steps {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
}

.platform__intro {
  align-items: center;
}

.platform__copy {
  gap: var(--space-16);
}

.platform__description,
.platform__steps p {
  color: var(--text-2);
  text-wrap: pretty;
  transition: var(--theme-transition);
}

.platform__description {
  max-inline-size: 42ch;
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-weight);
  letter-spacing: var(--type-body-large-tracking);
}

.platform__actions,
.platform__links {
  display: flex;
  align-items: center;
  gap: var(--space-8);
  flex-wrap: wrap;
}

.platform__links {
  justify-content: center;
  padding-block-start: var(--space-8);
}

.platform__tour {
  container-type: inline-size;
  justify-items: center;
  gap: var(--space-12);
}

.platform__steps {
  inline-size: 100cqi;
  gap: var(--space-8);
}

.platform__step {
  align-content: start;
}

.platform__steps p {
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
}

.platform__icon {
  color: var(--accent-text);
  transition: var(--theme-transition);
}

@media (min-width: 768px) {
  .platform {
    padding-top: var(--space-32);
    gap: var(--space-24);
  }

  .platform__intro {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1.1fr);
    gap: var(--space-8);
  }

  .platform__copy {
    gap: var(--space-24);
  }

  .platform__copy:only-child {
    grid-column: 1 / -1;
    justify-self: center;
  }

  .platform__steps {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--space-16);
  }

  .platform__description {
    font-size: var(--type-intro-size);
    line-height: var(--type-intro-line);
    font-weight: var(--type-intro-weight);
    letter-spacing: var(--type-intro-tracking);
  }
}
</style>
