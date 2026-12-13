<script setup lang="ts">
import { inject } from 'vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { coreCredentials } from '@/shared/api/core/credentials';
import AppPasskeys from '@/shared/ui/settings/AppPasskeys.vue';
import { requestSecurityConfirmation } from './securityConfirmation';

const confirmIdentity = inject(requestSecurityConfirmation);
</script>

<template>
  <AppPasskeys
    :key="coreAdminSessionEpoch"
    :epoch="coreAdminSessionEpoch"
    :api="coreCredentials"
    @confirm-identity="confirmIdentity?.()"
  />
</template>
