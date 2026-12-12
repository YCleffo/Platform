<script setup lang="ts">
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { Settings } from '@/shared/ui/icons';
import { useRoute } from 'vue-router';
import AppMobileMenuSection from './AppMobileMenuSection.vue';

const route = useRoute();

defineProps<{
  isDark: boolean;
  localeLabel: string;
  showWorkspaceActions: boolean;
}>();

const emit = defineEmits<{
  'toggle-theme': [];
  'toggle-locale': [];
  select: [];
  'command-palette': [];
  operations: [];
}>();
</script>

<template>
  <section
    class="mobile-menu__preferences"
    :aria-label="$t('nav.preferences')"
  >
    <div class="mobile-menu__quick">
      <AppButton
        variant="secondary"
        size="s"
        align="start"
        :leading-icon="isDark ? 'sun' : 'moon'"
        block
        @click="emit('toggle-theme')"
      >
        {{ isDark ? $t('theme.light') : $t('theme.dark') }}
      </AppButton>

      <AppButton
        variant="secondary"
        size="s"
        align="start"
        leading-icon="earth"
        :label="`${$t('theme.shortLocale')} ${localeLabel}. ${$t('theme.locale')}`"
        block
        @click="emit('toggle-locale')"
      >
        <span>{{ $t('theme.shortLocale') }}</span>
        <AppBadge
          class="mobile-menu__locale"
          variant="primary"
          size="s"
        >
          {{ localeLabel }}
        </AppBadge>
      </AppButton>

      <AppButton
        v-if="showWorkspaceActions"
        leading-icon="search"
        variant="secondary"
        size="s"
        align="start"
        block
        @click="emit('command-palette')"
      >
        {{ $t('nav.spotlight') }}
      </AppButton>

      <AppButton
        v-if="showWorkspaceActions"
        leading-icon="clock"
        variant="secondary"
        size="s"
        align="start"
        block
        @click="emit('operations')"
      >
        {{ $t('nav.operations') }}
      </AppButton>

      <AppMobileMenuSection
        :label="$t('appearance.appearance')"
        :active-route="String(route.name ?? '')"
        :links="[
          { label: $t('appearance.appearance'), routeName: 'settings-appearance', icon: Settings },
        ]"
        @select="emit('select')"
      />
    </div>
  </section>
</template>

<style scoped>
.mobile-menu__preferences {
  min-width: 0;
}
.mobile-menu__quick {
  display: grid;
  gap: var(--space-8);
}

.mobile-menu__locale {
  margin-inline-start: auto;
}
</style>
