<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import { Archive, Check } from '@/shared/ui/icons';

defineProps<{
  groupedView: boolean;
  unreadOnly: boolean;
  includeArchived: boolean;
  itemsCount: number;
  allSelected: boolean;
  selectedCount: number;
  hasSelectedRead: boolean;
  hasSelectedArchived: boolean;
  bulkBusy: boolean;
}>();

const emit = defineEmits<{
  'update:groupedView': [value: boolean];
  'update:unreadOnly': [value: boolean];
  'update:includeArchived': [value: boolean];
  'toggle-select-all': [];
  'bulk-read': [];
  'mark-unread': [];
  restore: [];
  'bulk-archive': [];
  'archive-read': [];
}>();

const { t } = useI18n();
</script>

<template>
  <AppToolbar class="unotif__toolbar">
    <template #start>
      <div class="unotif__toggles">
        <AppCheckbox
          id="notif-grouped-toggle"
          :label="t('workspace.notificationsGroupToggle')"
          :model-value="groupedView"
          data-testid="notif-grouped-toggle"
          @update:model-value="emit('update:groupedView', $event)"
        />
        <AppCheckbox
          id="notif-unread-toggle"
          :label="t('workspace.notificationsUnreadOnly')"
          :model-value="unreadOnly"
          data-testid="notif-unread-toggle"
          @update:model-value="emit('update:unreadOnly', $event)"
        />
        <AppCheckbox
          id="notif-include-archived"
          :label="t('workspace.notificationsIncludeArchived')"
          :model-value="includeArchived"
          @update:model-value="emit('update:includeArchived', $event)"
        />
        <AppCheckbox
          v-if="itemsCount > 0"
          id="notif-select-all"
          :label="t('workspace.notificationsSelectAll')"
          :model-value="allSelected"
          data-testid="notif-select-all"
          @update:model-value="emit('toggle-select-all')"
        />
      </div>
    </template>

    <template #actions>
      <div class="unotif__bulk-actions">
        <span
          v-if="selectedCount > 0"
          class="unotif__selected-count"
        >
          {{ t('workspace.notificationsSelectedCount', { count: selectedCount }) }}
        </span>
        <AppButton
          v-if="selectedCount > 0"
          size="s"
          variant="secondary"
          :loading="bulkBusy"
          data-testid="notif-bulk-read"
          @click="emit('bulk-read')"
        >
          <Check
            size="var(--icon-xs)"
            aria-hidden="true"
          />
          {{ t('workspace.notificationsBulkRead') }}
        </AppButton>
        <AppButton
          v-if="hasSelectedRead"
          size="s"
          variant="secondary"
          :disabled="bulkBusy"
          @click="emit('mark-unread')"
        >
          {{ t('workspace.notificationsMarkUnread') }}
        </AppButton>
        <AppButton
          v-if="includeArchived && hasSelectedArchived"
          size="s"
          variant="secondary"
          :disabled="bulkBusy"
          @click="emit('restore')"
        >
          {{ t('workspace.notificationsRestore') }}
        </AppButton>
        <AppButton
          v-if="selectedCount > 0"
          size="s"
          variant="secondary"
          :loading="bulkBusy"
          data-testid="notif-bulk-archive"
          @click="emit('bulk-archive')"
        >
          <Archive
            size="var(--icon-xs)"
            aria-hidden="true"
          />
          {{ t('workspace.notificationsBulkArchive') }}
        </AppButton>
        <AppButton
          size="s"
          variant="ghost"
          :loading="bulkBusy"
          data-testid="notif-archive-read"
          @click="emit('archive-read')"
        >
          {{ t('workspace.notificationsArchiveRead') }}
        </AppButton>
      </div>
    </template>
  </AppToolbar>
</template>

<style scoped>
.unotif__toggles,
.unotif__bulk-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
}

.unotif__selected-count {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-emphasis-weight);
}
</style>
