<script setup lang="ts">
import { ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { coreAdminSession } from '@/core/admin/session';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';
import UniversalMessenger from '@/modules/chat/UniversalMessenger.vue';
import CloudDriveView from '@/modules/storage/CloudDriveView.vue';
import HomeworkFiles from '@/modules/education/homework/HomeworkFiles.vue';
import AssessmentRunnerPlugin from '@/modules/activity/plugins/AssessmentRunnerPlugin.vue';
import AppMediaCarousel from '@/shared/ui/media/AppMediaCarousel.vue';

const gallery = [
  { id: 'gallery-a', name: 'Inline picture A.png', src: '/api/media/stream/gallery-a' },
  { id: 'video', name: 'Inline clip.webm', src: '/api/media/stream/video' },
  { id: 'gallery-b', name: 'Inline picture B.png', src: '/api/media/stream/gallery-b' },
];

const route = useRoute();
const organization = ref('org-a');
const { setTheme } = useTheme();
const exercise = {
  questions: [
    {
      id: 'listening',
      questionType: 'short_text',
      points: 1,
      content: {
        prompt: 'Listening exercise',
        media: { kind: 'audio', url: 'https://media-fixture.test/activity.wav' },
      },
    },
  ],
};
</script>

<template>
  <nav aria-label="Test sections">
    <RouterLink to="/__media-e2e/messenger">Messenger</RouterLink>
    <RouterLink to="/__media-e2e/storage">Storage</RouterLink>
    <RouterLink to="/__media-e2e/education">Education</RouterLink>
    <RouterLink to="/__media-e2e/activity">Activity</RouterLink>
    <RouterLink to="/__media-e2e/carousel">Carousel</RouterLink>
    <RouterLink to="/__media-e2e/other">Other section</RouterLink>
    <button
      type="button"
      @click="organization = 'org-b'"
    >
      Switch organization
    </button>
    <button
      type="button"
      @click="coreAdminSession.clear()"
    >
      Sign out fixture
    </button>
    <button
      type="button"
      @click="
        setTheme('dark');
        setLocale('ru');
      "
    >
      Russian dark theme
    </button>
  </nav>

  <UniversalMessenger
    v-if="route.params.section === 'messenger'"
    :organization-id="organization"
    current-person-id="person"
    initial-room-id="room"
  />
  <div
    v-else-if="route.params.section === 'storage'"
    class="fixture-workspace"
  >
    <CloudDriveView :organization-id="organization" />
  </div>
  <HomeworkFiles
    v-else-if="route.params.section === 'education'"
    :organization-id="organization"
    assignment-id="9f6165aa-e6ae-4a63-a012-010000000001"
    title="Homework materials"
    :files="[
      {
        id: '9f6165aa-e6ae-4a63-a012-010000000002',
        name: 'Homework audio.wav',
        mime: 'audio/wav',
        sizeBytes: 64044,
      },
    ]"
  />
  <AssessmentRunnerPlugin
    v-else-if="route.params.section === 'activity'"
    :exercise="exercise"
  />
  <AppMediaCarousel v-else-if="route.params.section === 'carousel'" :items="gallery" thumbnails />
</template>

<style scoped>
/* AppWorkspaceShell reserves this space for the table scrollbar in compact workspaces. */
.fixture-workspace {
  padding-inline: var(--space-12);
}
</style>
