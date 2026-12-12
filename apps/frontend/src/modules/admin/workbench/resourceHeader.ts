import type { InjectionKey, Ref } from 'vue';

export const resourceHeaderTotal: InjectionKey<
  (resource: string, source: Readonly<Ref<number | null>>) => () => void
> = Symbol('resourceHeaderTotal');
