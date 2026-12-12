import { readonly, ref } from 'vue';

// Only UI state lives here. The server owns the session and its credential.
let epoch = 0;
const epochRef = ref(0);
const principal = ref<string | null>(null);

export const sessionEpoch = readonly(epochRef);

function bumpEpoch(): void {
  epoch += 1;
  epochRef.value = epoch;
}

export function getSessionEpoch(): number {
  return epoch;
}

export function hasSession(): boolean {
  return principal.value !== null;
}

export function getSessionPrincipal(): string | null {
  return principal.value;
}

export function beginSession(userId: string): void {
  principal.value = userId;
  bumpEpoch();
}

/** Invalidate in-flight UI data from the old authenticated session. */
export function endSession(): void {
  principal.value = null;
  bumpEpoch();
}

type UnauthorizedHandler = () => void;

let unauthorizedHandler: UnauthorizedHandler = () => {};

export function setUnauthorizedHandler(handler: UnauthorizedHandler): void {
  unauthorizedHandler = handler;
}

export function runUnauthorizedHandler(): void {
  unauthorizedHandler();
}
