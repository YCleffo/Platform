import type { InjectionKey, Ref } from 'vue';

/** Keep cards free of clipped shadows inside a rounded scrollport. */
export const flatCardElevation: InjectionKey<Readonly<Ref<boolean>> | false> =
  Symbol('flatCardElevation');
