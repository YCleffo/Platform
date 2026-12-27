import { isUuid } from '@/shared/api/guards';
import {
  assertTransferCurrent,
  hashBlob,
  uploadSigned,
  signedRequestRejected,
} from '@/shared/api/signedObjectTransfer';
import { isSignedObjectRequest, type SignedObjectRequest } from '@/shared/api/signedObjectRequest';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiResponseError } from '@/shared/api/errors';
import { applyPlatformBranding } from '@/shared/branding';
import { coreAdminSession } from '@/core/admin/session';

const MAX_ICON_BYTES = 524288;
interface IconUpload {
  id: string;
  request: SignedObjectRequest;
}

function uploadSession(value: unknown): IconUpload {
  if (typeof value !== 'object' || value === null) throw new ApiResponseError('/branding/favicon');
  const item = value as Partial<IconUpload>;
  if (!isUuid(item.id) || !isSignedObjectRequest(item.request) || item.request.method !== 'PUT') {
    throw new ApiResponseError('/branding/favicon');
  }
  return item as IconUpload;
}

async function putIcon(
  session: IconUpload,
  file: File,
  signal: AbortSignal,
  progress: (value: number) => void,
): Promise<void> {
  await uploadSigned(session.request, file, {
    signal,
    timeoutMs: 60_000,
    progress: ({ loaded, total }) => progress(Math.round((loaded / total) * 100)),
  });
}

export const brandingApi = {
  async rename(name: string) {
    return applyPlatformBranding(await coreAdminHttp.put('/branding', { name }));
  },
  async removeIcon() {
    return applyPlatformBranding(await coreAdminHttp.delete('/branding/favicon'));
  },
  async uploadIcon(file: File, signal: AbortSignal, progress: (value: number) => void) {
    if (file.size < 1 || file.size > MAX_ICON_BYTES || !/\.(png|ico)$/i.test(file.name)) {
      throw new TypeError('Choose a PNG or ICO file up to 512 KB');
    }
    const epoch = coreAdminSession.epoch();
    const ensureCurrent = () => assertTransferCurrent(epoch, signal);
    const sha256 = await hashBlob(file, { signal });
    ensureCurrent();
    const session = uploadSession(
      await coreAdminHttp.post('/branding/favicon', { sizeBytes: file.size, sha256 }, signal),
    );
    try {
      ensureCurrent();
      try {
        await putIcon(session, file, signal, progress);
      } catch (error) {
        if (!signedRequestRejected(error)) throw error;
        ensureCurrent();
        const renewed = uploadSession(
          await coreAdminHttp.post(`/branding/favicon/${session.id}/refresh`, {}, signal),
        );
        ensureCurrent();
        if (renewed.id !== session.id) throw new ApiResponseError('/branding/favicon');
        progress(0);
        await putIcon(renewed, file, signal, progress);
      }
      ensureCurrent();
    } catch (error) {
      if (epoch === coreAdminSession.epoch()) {
        await coreAdminHttp.post(`/branding/favicon/${session.id}/abort`).catch(() => undefined);
      }
      throw error;
    }
    const branding = await coreAdminHttp.post(
      `/branding/favicon/${session.id}/complete`,
      {},
      signal,
    );
    ensureCurrent();
    return applyPlatformBranding(branding);
  },
};
