import type { InjectionKey, Ref } from 'vue';
import type { RouteRecordNormalized } from 'vue-router';

/** A shell may show the page label visually while the page retains its semantic h1. */
export const shellPageLabel: InjectionKey<Readonly<Ref<string>>> = Symbol('shell-page-label');

/** Register a primary heading with the shell that owns browser metadata for its route. */
export const registerPageHeading: InjectionKey<
  (title: Readonly<Ref<string>>, record?: RouteRecordNormalized) => () => void
> = Symbol('register-page-heading');
