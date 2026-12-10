import type { InjectionKey } from 'vue';

export const requestSecurityConfirmation: InjectionKey<() => Promise<void>> = Symbol(
  'requestSecurityConfirmation',
);
