import { router } from '@/app/router';
import MediaEngineFixture from './MediaEngineFixture.vue';

router.addRoute({
  path: '/__media-e2e/:section',
  component: MediaEngineFixture,
});

void import('@/main');
