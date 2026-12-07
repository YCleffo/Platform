<script setup lang="ts">
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import type { SavedPaymentMethod } from '@/shared/types';

defineProps<{
  methods: SavedPaymentMethod[];
  canManage: boolean;
  actionBusy: boolean;
}>();

const emit = defineEmits<{
  'set-default': [method: SavedPaymentMethod];
  disable: [method: SavedPaymentMethod];
}>();
</script>

<template>
  <AppCard>
    <div class="billing__card-head">
      <h3>{{ $t('billing.paymentMethods') }}</h3>
    </div>
    <AppEmptyState
      v-if="methods.length === 0"
      :title="$t('billing.noPaymentMethods')"
      :description="$t('billing.noPaymentMethodsText')"
    />
    <div
      v-else
      class="billing__methods"
    >
      <div
        v-for="method in methods"
        :key="method.id"
        class="billing__method"
      >
        <div>
          <strong>
            {{
              method.title?.trim() ||
              $t(method.method_type === 'bank_card' ? 'billing.bankCard' : 'billing.paymentMethod')
            }}
          </strong>
          <p class="billing__muted">
            {{ method.card_brand ?? method.method_type }} ·
            {{ method.last4 ? `•••• ${method.last4}` : '' }}
            <AppBadge
              v-if="method.is_default"
              variant="success"
            >
              {{ $t('billing.default') }}
            </AppBadge>
          </p>
        </div>
        <div class="billing__actions">
          <AppButton
            v-if="!method.is_default && method.status === 'active' && canManage"
            size="s"
            variant="secondary"
            :loading="actionBusy"
            @click="emit('set-default', method)"
          >
            {{ $t('billing.makeDefault') }}
          </AppButton>
          <AppButton
            v-if="method.status === 'active' && canManage"
            size="s"
            variant="danger"
            :loading="actionBusy"
            @click="emit('disable', method)"
          >
            {{ $t('billing.disableMethod') }}
          </AppButton>
        </div>
      </div>
    </div>
  </AppCard>
</template>

<style scoped>
.billing__muted {
  margin-top: var(--space-4);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}
.billing__card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-12);
}
.billing__card-head h3,
.billing h3 {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.billing__methods {
  display: grid;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
.billing__method {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
}
.billing__method .billing__muted {
  display: flex;
  align-items: center;
  gap: var(--space-6);
  margin-top: 0;
}
.billing__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-12);
}
</style>
