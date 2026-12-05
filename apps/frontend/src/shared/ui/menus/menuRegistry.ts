export interface MenuLifecycle {
  dismiss(): void;
}

/** Only one menu surface may stay mounted; opening another finishes the previous one. */
export const liveMenus = new Set<MenuLifecycle>();
