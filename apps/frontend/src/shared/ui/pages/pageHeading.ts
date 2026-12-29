import type { InjectionKey, Ref, Slot } from 'vue';
import type { RouteLocationRaw, RouteRecordNormalized } from 'vue-router';

/** A shell may show the page label visually while the page retains its semantic h1. */
export const shellPageLabel: InjectionKey<Readonly<Ref<string>>> = Symbol('shell-page-label');

/** A single compact, non-interactive summary follows the active heading on wide screens. */
export const shellPageSummary: InjectionKey<Readonly<Ref<Slot | undefined>>> =
  Symbol('shell-page-summary');

export interface PageBack {
  to: RouteLocationRaw;
  label?: string;
  disabled: boolean;
}

/** The compact shell can place the back link beside the page title. */
export const shellPageBack: InjectionKey<Readonly<Ref<PageBack | undefined>>> =
  Symbol('shell-page-back');

/** Register a primary heading with the shell that owns browser metadata for its route. */
export const registerPageHeading: InjectionKey<
  (
    title: Readonly<Ref<string>>,
    record?: RouteRecordNormalized,
    summary?: Slot,
    back?: Readonly<Ref<PageBack | undefined>>,
  ) => () => void
> = Symbol('register-page-heading');
