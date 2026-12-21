<script lang="ts">
import type { MenuItem } from '@/shared/ui/menus/types';

export interface WorkspaceProfileMenu {
  label: string;
  items: readonly MenuItem[];
  testId?: string;
  identity?: string;
}
</script>

<script setup lang="ts">
import { computed, ref, shallowRef, useId, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useInterfaceSettingsLink } from './appNavigationLinks';
import { useShellPreferences } from './useShellPreferences';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';

const props = defineProps<{
  menu?: WorkspaceProfileMenu;
  suspended: boolean;
  core: boolean;
  signOutLabel?: string;
}>();
const { t } = useI18n();
const route = useRoute();
const appearance = useInterfaceSettingsLink();
const emit = defineEmits<{ signOut: [] }>();
const { toggleLocale, toggleTheme, isDark, localeLabel } = useShellPreferences();
const confirmSwitch = ref(false);
const auth = useAdminAuthStore();
const id = `shell-profile-${useId()}`;
const open = ref(false);
const anchor = shallowRef<HTMLElement | null>(null);
const identity = computed(() =>
  props.core ? auth.displayName || props.menu?.identity : props.menu?.identity,
);
const label = computed(() => {
  const title = props.menu?.label ?? t('coreProfile.title');
  return identity.value ? `${identity.value} · ${title}` : title;
});
const items = computed<MenuItem[]>(() => [
  ...(props.core
    ? [
        {
          id: 'profile',
          label: t('coreProfile.title'),
          description:
            auth.profile?.person && !auth.displayName ? t('coreProfile.chooseName') : undefined,
          icon: 'user',
          to: { name: 'admin-profile' },
        },
        {
          id: 'account',
          label: t('coreProfile.preferences'),
          icon: 'settings',
          to: { name: 'admin-profile-preferences' },
        },
      ]
    : []),
  ...(props.menu?.items ?? []),
  ...(props.core && !props.menu?.identity
    ? [{ id: 'security', label: t('admin.security'), icon: 'lock', to: { name: 'admin-security' } }]
    : []),
  { id: 'preferences', label: '', kind: 'separator' },
  {
    id: 'interface',
    label: appearance.value.label,
    icon: 'monitor',
    to: { name: appearance.value.routeName },
  },
  {
    id: 'theme',
    label: t(isDark.value ? 'theme.light' : 'theme.dark'),
    icon: isDark.value ? 'sun' : 'moon',
  },
  { id: 'locale', label: `${localeLabel.value}: ${t('theme.locale')}`, icon: 'earth' },
  { id: 'sessions', label: '', kind: 'separator' },
  ...(props.core && !props.menu?.identity
    ? [
        {
          id: 'add-account',
          label: t('nav.addAccount'),
          description: t('nav.separateTab'),
          icon: 'user-plus',
          to: { name: route.meta.requiresEducationAuth ? 'education-login' : 'admin-login' },
          newTab: true,
        },
      ]
    : []),
  ...(props.signOutLabel
    ? [
        { id: 'switch-account', label: t('account.switchAccount'), icon: 'transfer-horizontal' },
        { id: 'logout', label: props.signOutLabel, icon: 'logout' },
      ]
    : []),
]);
function select(item: MenuItem): void {
  if (item.id === 'theme') toggleTheme();
  if (item.id === 'locale') toggleLocale();
  if (item.id === 'logout') emit('signOut');
  if (item.id === 'switch-account') confirmSwitch.value = true;
}
function switchAccount(): void {
  confirmSwitch.value = false;
  emit('signOut');
}
const avatarSrc = computed(() => {
  const image = props.core && auth.profile?.avatarBase64;
  return image ? `data:image/jpeg;base64,${image}` : null;
});

watch(
  () => (props.core ? auth.identity?.account : null),
  (account) => {
    if (account?.personId) void auth.loadProfile().catch(() => undefined);
  },
  { immediate: true },
);
watch(
  [() => props.suspended, () => (props.core ? coreAdminSessionEpoch.value : props.menu?.identity)],
  () => {
    open.value = false;
    confirmSwitch.value = false;
  },
);

function toggle(event: MouseEvent): void {
  if (!(event.currentTarget instanceof HTMLElement)) return;
  anchor.value = event.currentTarget;
  open.value = !open.value;
}
</script>

<template>
  <AppIconButton
    round
    :label="label"
    data-shell-profile
    :data-testid="menu?.testId ?? 'shell-profile'"
    aria-haspopup="menu"
    :aria-expanded="open"
    :aria-controls="open ? id : undefined"
    @click="toggle"
  >
    <AppAvatar
      :src="avatarSrc"
      size="s"
    />
  </AppIconButton>
  <AppMenu
    :id="id"
    v-model="open"
    :label="menu?.label ?? $t('coreProfile.title')"
    :anchor="anchor"
    :items="items"
    @select="select"
  >
    <template #heading>
      <div class="app-shell-profile">
        <AppAvatar
          :src="avatarSrc"
          size="l"
        />
        <strong>{{ identity || menu?.label || $t('coreProfile.title') }}</strong>
        <span
          v-if="menu?.identity && menu.identity !== identity"
          class="app-secondary-text"
        >
          {{ menu.identity }}
        </span>
      </div>
    </template>
  </AppMenu>
  <AppConfirmDialog
    v-model="confirmSwitch"
    :title="$t('account.switchAccount')"
    :description="$t('nav.switchHint')"
    :confirm-label="$t('account.switchAccount')"
    @confirm="switchAccount"
  />
</template>

<style scoped>
.app-shell-profile {
  display: grid;
  justify-items: center;
  text-align: center;
  overflow-wrap: anywhere;
  gap: var(--space-8);
}
.app-shell-profile strong {
  overflow: hidden;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}
</style>
