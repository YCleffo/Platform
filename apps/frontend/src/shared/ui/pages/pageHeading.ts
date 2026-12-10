import type { InjectionKey, Ref } from 'vue';

/** A shell may show the page label visually while the page retains its semantic h1. */
export const shellPageLabel: InjectionKey<Readonly<Ref<string>>> = Symbol('shell-page-label');
