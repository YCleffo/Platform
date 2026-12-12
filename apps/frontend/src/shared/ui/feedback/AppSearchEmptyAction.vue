<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { useHeaderSearch } from '@/shared/navigation/headerSearch';
import AppButton from '@/shared/ui/actions/AppButton.vue';

const props = withDefaults(defineProps<{ pageSearch?: boolean }>(), { pageSearch: true });
const emit = defineEmits<{ clear: [] }>();
const { t } = useI18n();
const search = useHeaderSearch();
const destination = search?.destination;
</script>

<template>
  <AppButton
    v-if="props.pageSearch && destination"
    leading-icon="earth"
    variant="secondary"
    data-testid="search-empty-global"
    :to="destination"
  >
    {{ t('workspace.goToGlobalSearch') }}
  </AppButton>
  <AppButton
    v-else
    variant="soft"
    @click="emit('clear')"
  >
    {{ t('common.clear') }}
  </AppButton>
</template>
