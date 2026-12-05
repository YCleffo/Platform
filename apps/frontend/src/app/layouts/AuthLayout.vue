<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { Layers, Moon, Sun } from '@/shared/ui/icons';
import { useTheme } from '@/app/theme';
import { setLocale } from '@/shared/i18n';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';

const { locale } = useI18n();
const { isDark, toggleTheme } = useTheme();

function toggleLocale(): void {
  setLocale(locale.value === 'ru' ? 'en' : 'ru');
}
</script>

<template>
  <div class="auth-layout">
    <a
      class="auth-layout__skip"
      href="#auth-main"
    >
      {{ $t('nav.skipToContent') }}
    </a>
    <header class="auth-layout__header">
      <RouterLink
        class="brand"
        :to="{ name: 'catalog' }"
        :aria-label="$t('app.name')"
      >
        <span
          class="brand__mark"
          aria-hidden="true"
        >
          <Layers :size="18" />
        </span>
        <span class="brand__name">{{ $t('app.name') }}</span>
      </RouterLink>
      <div class="auth-layout__actions">
        <AppIconButton
          :label="isDark ? $t('theme.light') : $t('theme.dark')"
          @click="toggleTheme"
        >
          <Sun
            v-if="isDark"
            :size="20"
            aria-hidden="true"
          />
          <Moon
            v-else
            :size="20"
            aria-hidden="true"
          />
        </AppIconButton>
        <AppIconButton
          :label="`${locale === 'ru' ? 'RU' : 'EN'}: ${$t('theme.locale')}`"
          @click="toggleLocale"
        >
          <span class="auth-layout__locale">{{ locale === 'ru' ? 'RU' : 'EN' }}</span>
        </AppIconButton>
      </div>
    </header>

    <main
      id="auth-main"
      class="auth-layout__main"
      tabindex="-1"
      data-route-focus
    >
      <div class="auth-layout__card">
        <RouterView />
      </div>
    </main>
  </div>
</template>

<style scoped>
.auth-layout {
  min-height: 100dvh;
  display: flex;
  flex-direction: column;
  background: var(--bg);
  transition: var(--theme-transition);
}

.auth-layout__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--gap-l);
  padding: calc(var(--space-8) + env(safe-area-inset-top)) var(--pad-page-mobile-horizontal)
    var(--space-8);
  background: var(--surface);
  border-bottom: 1px solid var(--border);
  transition: var(--theme-transition);
}

.auth-layout__skip {
  position: fixed;
  top: calc(var(--space-8) + env(safe-area-inset-top));
  left: var(--space-8);
  z-index: 1200;
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  text-decoration: none;
  transform: translateY(-200%);
  transition:
    var(--theme-transition),
    transform var(--motion-fast-duration) var(--motion-ease);
}

.auth-layout__skip:focus-visible {
  transform: translateY(0);
  outline: 2px solid var(--focus-border);
  outline-offset: 2px;
}

.brand {
  display: inline-flex;
  align-items: center;
  gap: var(--gap-s);
  color: var(--text-1);
  transition: var(--theme-transition);
}

.brand__mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: var(--radius-control-s);
  background: var(--accent);
  color: var(--on-accent);
  transition: var(--theme-transition);
}

.brand__name {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
}

.auth-layout__actions {
  display: flex;
  align-items: center;
  gap: var(--gap-xs);
}

.auth-layout__locale {
  font-size: var(--type-body-small-emphasis-size);
  line-height: var(--type-body-small-emphasis-line);
  font-weight: var(--type-body-small-emphasis-weight);
  letter-spacing: 0.02em;
}

.auth-layout__main {
  flex: 1;
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding: var(--space-24) var(--pad-page-mobile-horizontal);
}

.auth-layout__main:focus {
  outline: none;
}

.auth-layout__card {
  width: 100%;
  max-width: 420px;
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-l);
  box-shadow: var(--shadow-card);
  padding: var(--space-24);
  transition: var(--theme-transition);
}

@media (min-width: 768px) {
  .auth-layout__header {
    padding: var(--space-12) var(--pad-page-desktop);
  }

  .auth-layout__main {
    align-items: center;
    padding: var(--space-48) var(--pad-page-desktop);
  }
}
@media (max-width: 479px) {
  .brand__name {
    display: none;
  }
}
</style>
