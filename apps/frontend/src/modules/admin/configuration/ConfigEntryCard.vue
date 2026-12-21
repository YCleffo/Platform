<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { Info, MoreHorizontal, Pencil, Trash2 } from '@/shared/ui/icons';

const props = withDefaults(
  defineProps<{
    title: string;
    action?: 'edit' | 'details';
    disabled?: boolean;
    removable?: boolean;
  }>(),
  {
    removable: true,
  },
);
const emit = defineEmits<{ details: []; remove: [] }>();
const { t } = useI18n();
const actions = computed<ContextMenuItem[]>(() =>
  props.action
    ? [
        {
          id: 'details',
          label: t(props.action === 'edit' ? 'configuration.edit' : 'configuration.details'),
          icon: props.action === 'edit' ? Pencil : Info,
        },
        ...(props.action === 'edit' && props.removable
          ? [{ id: 'delete', label: t('configuration.delete'), icon: Trash2, danger: true }]
          : []),
      ]
    : [],
);

function select(item: MenuItem) {
  if (props.disabled || !props.action) return;
  if (item.id === 'details') emit('details');
  else if (item.id === 'delete' && props.action === 'edit' && props.removable) emit('remove');
}
</script>

<template>
  <AppContextMenu
    v-slot="{ triggerAttrs }"
    as="div"
    :items="actions"
    :disabled="disabled || !action"
    :label="$t('menus.actionsFor', { name: title })"
    @select="select"
  >
    <AppCard
      class="config-card"
      as="article"
      padding="compact"
      :heading="title"
    >
      <template
        v-if="action"
        #header-actions
      >
        <AppIconButton
          v-bind="triggerAttrs(title)"
          :disabled="disabled"
          :label="$t('menus.actionsFor', { name: title })"
          size="s"
        >
          <MoreHorizontal size="var(--icon-control)" />
        </AppIconButton>
      </template>
      <slot />
    </AppCard>
  </AppContextMenu>
</template>
