import type { InjectionKey, Ref, Slot } from 'vue';
import type { RouteRecordNormalized } from 'vue-router';

/** A shell may show the page label visually while the page retains its semantic h1. */
export const shellPageLabel: InjectionKey<Readonly<Ref<string>>> = Symbol('shell-page-label');

/** A single compact, non-interactive summary follows the active heading on wide screens. */
export const shellPageSummary: InjectionKey<Readonly<Ref<Slot | undefined>>> =
  Symbol('shell-page-summary');

/** Register a primary heading with the shell that owns browser metadata for its route. */
export const registerPageHeading: InjectionKey<
  (title: Readonly<Ref<string>>, record?: RouteRecordNormalized, summary?: Slot) => () => void
> = Symbol('register-page-heading');
