<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';
import { ChevronRight } from '@/shared/ui/icons';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppItemList from './AppItemList.vue';

interface LinkItem {
  id: string;
  to: RouteLocationRaw;
  title: string;
  description?: string | null;
  badge?: string;
}

defineProps<{
  title: string;
  to: RouteLocationRaw;
  label: string;
  items: readonly LinkItem[];
}>();
</script>

<template>
  <AppPageSection
    v-if="items.length"
    :title="title"
  >
    <template #actions>
      <RouterLink
        :to="to"
        class="app-compact-link"
      >
        {{ label }}
        <ChevronRight
          size="var(--icon-xs)"
          aria-hidden="true"
        />
      </RouterLink>
    </template>
    <AppItemList>
      <li
        v-for="item in items"
        :key="item.id"
      >
        <RouterLink
          :to="item.to"
          class="app-item-list__row"
        >
          <div class="app-item-list__main">
            <strong>{{ item.title }}</strong>
            <p
              v-if="item.description"
              class="app-secondary-text"
            >
              {{ item.description }}
            </p>
          </div>
          <AppBadge
            v-if="item.badge"
            size="s"
            variant="primary"
          >
            {{ item.badge }}
          </AppBadge>
          <ChevronRight
            v-else
            size="var(--icon-control)"
            aria-hidden="true"
          />
        </RouterLink>
      </li>
    </AppItemList>
  </AppPageSection>
</template>
