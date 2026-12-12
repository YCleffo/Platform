import { coreAdminHttp } from './adminHttp';
import { ApiResponseError } from '../errors';

export interface CorePersonalFields {
  givenName: string;
  familyName: string;
  middleName: string | null;
  displayName: string | null;
  birthDate: string | null;
}

export interface CoreOwnProfile {
  person: CorePersonalFields & { id: string; jobTitle: string | null };
  avatarBase64: string | null;
}

export type CoreOwnProfilePatch = Partial<CorePersonalFields & { avatarBase64: string | null }>;

const path = '/auth/me/profile';
const nullableText = (value: unknown) => value === null || typeof value === 'string';

function decode(raw: unknown): CoreOwnProfile {
  const { person, avatarBase64 } = (raw ?? {}) as Partial<CoreOwnProfile>;
  if (
    !person ||
    ![person.id, person.givenName, person.familyName].every((value) => typeof value === 'string') ||
    ![person.middleName, person.displayName, person.birthDate, person.jobTitle].every(
      nullableText,
    ) ||
    (avatarBase64 !== null &&
      (typeof avatarBase64 !== 'string' ||
        avatarBase64.length > 174764 ||
        !/^\/9j\/[\w+/]+={0,2}$/.test(avatarBase64)))
  ) {
    throw new ApiResponseError(path);
  }
  return { person, avatarBase64 };
}

export const coreProfile = {
  get: (signal?: AbortSignal) => coreAdminHttp.get<unknown>(path, signal).then(decode),
  patch: (patch: CoreOwnProfilePatch, signal?: AbortSignal) =>
    coreAdminHttp.patch<unknown>(path, patch, signal).then(decode),
};
