import { ApiResponseError } from '../errors';
import { coreAdminHttp } from './adminHttp';

export interface CollectionNotice {
  id: string;
  source: string;
  purpose: string;
  basis: string;
  collectedAt: string;
  version: string;
  sha256: string;
  text: string;
}

const path = '/auth/me/privacy/collection-notices';

function personNotices(person: string) {
  return '/core/persons/' + encodeURIComponent(person) + '/collection-notices';
}

export const collectionNotices = {
  pendingOffline: (person: string, signal: AbortSignal) =>
    coreAdminHttp.get<{ items: CollectionNotice[] }>(personNotices(person), signal),
  async issue(
    person: string,
    { id, version, sha256 }: CollectionNotice,
    evidenceReference: string,
    signal: AbortSignal,
  ) {
    const url = personNotices(person) + '/' + encodeURIComponent(id) + '/issue';
    const result = await coreAdminHttp.post<{ issued: true }>(
      url,
      { version, sha256, evidenceReference },
      signal,
    );
    if (result?.issued !== true) throw new ApiResponseError(url);
  },
  pending: () => coreAdminHttp.get<{ items: CollectionNotice[] }>(path),
  acknowledge: ({ id, version, sha256 }: CollectionNotice) =>
    coreAdminHttp.post<{ acknowledged: true }>(
      path + '/' + encodeURIComponent(id) + '/acknowledge',
      { version, sha256 },
    ),
};
