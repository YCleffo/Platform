<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { Info, MoreHorizontal, Pencil, Trash2 } from '@/shared/ui/icons';

const props = withDefaults(
  defineProps<{ title: string; editable: boolean; disabled?: boolean; removable?: boolean }>(),
  {
    removable: true,
  },
);
const emit = defineEmits<{ details: []; remove: [] }>();
const { t } = useI18n();
const actions = computed<ContextMenuItem[]>(() => [
  {
    id: 'details',
    label: t(props.editable ? 'configuration.edit' : 'configuration.details'),
    icon: props.editable ? Pencil : Info,
  },
  ...(props.editable && props.removable
    ? [{ id: 'delete', label: t('configuration.delete'), icon: Trash2, danger: true }]
    : []),
]);

function select(item: MenuItem) {
  if (props.disabled) return;
  if (item.id === 'details') emit('details');
  else if (item.id === 'delete' && props.editable && props.removable) emit('remove');
}
</script>

<template>
  <AppCard
    class="config-card"
    as="article"
    padding="compact"
  >
    <AppContextMenu
      v-slot="{ triggerAttrs }"
      as="div"
      class="config-card__content"
      :items="actions"
      :disabled="disabled"
      :label="$t('menus.actionsFor', { name: title })"
      @select="select"
    >
      <header class="config-card__head">
        <h3>{{ title }}</h3>
        <AppIconButton
          v-bind="triggerAttrs(title)"
          :disabled="disabled"
          :label="$t('menus.actionsFor', { name: title })"
          size="s"
        >
          <MoreHorizontal :size="18" />
        </AppIconButton>
      </header>
      <slot />
    </AppContextMenu>
  </AppCard>
</template>
