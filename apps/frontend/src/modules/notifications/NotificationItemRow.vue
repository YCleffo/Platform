<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { chatT } from '@/modules/chat/chatI18n';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';

const props = defineProps<{
  item: NotificationItem;
  title: string;
  meta: string;
  selected: boolean;
  targetAvailable: boolean;
  preview?: boolean;
}>();

const emit = defineEmits<{
  select: [];
  open: [];
  'mark-read': [];
}>();

const { t } = useI18n();
const fileName = computed(() =>
  props.item.resourceAvailable && !props.item.parentStudentId && props.item.category === 'media'
    ? props.item.fileName
    : undefined,
);
</script>

<template>
  <li
    class="unotif__item"
    :class="{
      'unotif__item--unread': !item.readAt,
      'unotif__item--preview': preview,
    }"
    data-testid="notif-item"
  >
    <div class="unotif__item-lead">
      <AppCheckbox
        v-if="!preview"
        :id="`notif-select-${item.id}`"
        class="unotif__checkbox"
        :label="fileName ? `${title} · ${fileName}` : title"
        hide-label
        :model-value="selected"
        data-testid="notif-item-checkbox"
        @update:model-value="emit('select')"
      />
      <div class="unotif__item-body">
        <div class="unotif__item-title-row">
          <strong>
            {{ title }}
          </strong>
          <AppBadge
            v-if="!preview && !item.readAt && !item.archivedAt"
            variant="primary"
            size="s"
          >
            {{ chatT('notifUnread') }}
          </AppBadge>
          <span
            v-else-if="preview && !item.readAt && !item.archivedAt"
            class="unotif__unread-dot"
          >
            <span class="visually-hidden">{{ chatT('notifUnread') }}</span>
          </span>
          <AppBadge
            v-if="!preview && item.resourceAvailable === false"
            variant="warning"
            data-testid="notif-unavailable-badge"
          >
            {{ t('workspace.notificationsUnavailable') }}
          </AppBadge>
        </div>
        <bdi
          v-if="fileName"
          class="unotif__file-name"
        >
          {{ fileName }}
        </bdi>
        <p v-if="!preview && item.body && !item.parentStudentId">
          {{
            item.kind === 'achievement_unlocked' ? t('education.activityAwardNotice') : item.body
          }}
        </p>
        <small class="unotif__item-meta">
          {{ meta }}
        </small>
      </div>
    </div>

    <div class="unotif__item-actions">
      <AppButton
        icon="external-link"
        :label="t('workspace.notificationsOpenTarget')"
        :aria-description="fileName"
        v-if="
          preview
            ? targetAvailable && item.resourceAvailable !== false
            : item.resourcePath || item.roomId
        "
        size="s"
        :variant="preview ? 'ghost' : 'secondary'"
        :disabled="item.resourceAvailable === false || !targetAvailable"
        data-testid="notif-open-target"
        @click="emit('open')"
      />
      <AppButton
        icon="check"
        :label="t('workspace.notificationsMarkRead')"
        :aria-description="fileName"
        v-if="
          !item.readAt &&
          !item.archivedAt &&
          (!preview || !targetAvailable || item.resourceAvailable === false)
        "
        size="s"
        variant="ghost"
        :data-testid="'notif-mark-read'"
        @click="emit('mark-read')"
      />
    </div>
  </li>
</template>

<style scoped>
.unotif__item {
  border-bottom: var(--control-stroke) solid var(--border);
  padding: var(--space-10) var(--space-8);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-10);
  transition: var(--theme-transition);
}

.unotif__item--unread {
  background: var(--surface);
}

.unotif__item--preview {
  flex-wrap: nowrap;
  padding: var(--space-6) var(--space-8);
}
.unotif__item--preview:last-child {
  border-block-end: 0;
}
.unotif__unread-dot {
  flex: none;
  order: -1;
  inline-size: var(--space-6);
  block-size: var(--space-6);
  border-radius: var(--radius-circle);
  background: var(--accent-text);
}

.unotif__item-lead {
  display: flex;
  align-items: flex-start;
  gap: var(--space-10);
  flex: 1 1 14rem;
  min-width: 0;
}

.unotif__checkbox {
  margin-top: var(--space-4);
  flex: 0 0 auto;
}

.unotif__item-body {
  min-width: 0;
  overflow-wrap: anywhere;
}

.unotif__item-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-6);
}

.unotif__item--preview .unotif__item-title-row {
  flex-wrap: nowrap;
  align-items: baseline;
}

.unotif__item-body p {
  margin: var(--space-4) 0;
}

.unotif__file-name {
  display: block;
  margin-block: var(--space-4);
}

.unotif__item--preview .unotif__file-name {
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow: hidden;
}

.unotif__item-meta {
  color: var(--text-2);
  font-size: var(--type-body-caption-size);
  line-height: var(--type-body-caption-line);
  font-weight: var(--type-body-caption-weight);
}

.unotif__item-actions {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  margin-inline-start: auto;
}
</style>
