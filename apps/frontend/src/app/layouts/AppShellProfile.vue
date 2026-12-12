<script lang="ts">
import type { MenuItem } from '@/shared/ui/menus/types';

export interface WorkspaceProfileMenu {
  label: string;
  items: readonly MenuItem[];
  testId?: string;
}
</script>

<script setup lang="ts">
import { computed, ref, shallowRef, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppAvatar from '@/shared/ui/surfaces/AppAvatar.vue';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';

const props = defineProps<{ menu?: WorkspaceProfileMenu; suspended: boolean }>();
const { t } = useI18n();
const auth = useAdminAuthStore();
const id = `shell-profile-${useId()}`;
const open = ref(false);
const anchor = shallowRef<HTMLElement | null>(null);
const profileTo = { name: 'admin-profile' };
const label = computed(() => {
  if (props.menu) return props.menu.label;
  const identity = auth.displayName || auth.identity?.roles.join(' · ');
  const title = t('coreProfile.title');
  return identity ? `${identity} · ${title}` : title;
});
const avatarSrc = computed(() => {
  const image = auth.profile?.avatarBase64;
  return image ? `data:image/jpeg;base64,${image}` : null;
});

watch(
  () => auth.identity?.account,
  (account) => {
    if (account?.personId) void auth.loadProfile().catch(() => undefined);
  },
  { immediate: true },
);
watch([() => props.suspended, coreAdminSessionEpoch], () => (open.value = false));

function toggle(event: MouseEvent): void {
  if (!props.menu || !(event.currentTarget instanceof HTMLElement)) return;
  anchor.value = event.currentTarget;
  open.value = !open.value;
}
</script>

<template>
  <AppIconButton
    round
    :label="label"
    :to="menu ? undefined : profileTo"
    :data-testid="menu?.testId"
    :aria-haspopup="menu ? 'menu' : undefined"
    :aria-expanded="menu ? open : undefined"
    :aria-controls="menu && open ? id : undefined"
    @click="toggle"
  >
    <AppAvatar :src="avatarSrc" />
  </AppIconButton>
  <AppMenu
    v-if="menu"
    :id="id"
    v-model="open"
    :label="menu.label"
    :anchor="anchor"
    :items="menu.items"
    size="s"
  />
</template>
