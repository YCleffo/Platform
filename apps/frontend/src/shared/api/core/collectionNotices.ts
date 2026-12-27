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

export const collectionNotices = {
  pending: () => coreAdminHttp.get<{ items: CollectionNotice[] }>(path),
  acknowledge: ({ id, version, sha256 }: CollectionNotice) =>
    coreAdminHttp.post<{ acknowledged: true }>(
      path + '/' + encodeURIComponent(id) + '/acknowledge',
      { version, sha256 },
    ),
};
