import { hashBlobSha256, sendBinary } from '@/shared/api/binaryTransfer';
import { isSignedObjectRequest, type SignedObjectRequest } from '@/shared/api/signedObjectRequest';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { ApiResponseError, SupersededOperationError } from '@/shared/api/errors';
import { applyPlatformBranding } from '@/shared/branding';
import { coreAdminSession } from '@/core/admin/session';

const MAX_ICON_BYTES = 524288;
interface IconUpload {
  id: string;
  request: SignedObjectRequest;
}

class SignedIconRequestRejected extends Error {}

function uploadSession(value: unknown): IconUpload {
  if (typeof value !== 'object' || value === null) throw new ApiResponseError('/branding/favicon');
  const item = value as Partial<IconUpload>;
  if (
    typeof item.id !== 'string' ||
    !/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(item.id) ||
    !isSignedObjectRequest(item.request) ||
    item.request.method !== 'PUT'
  ) {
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
  if (Date.parse(session.request.expiresAt) <= Date.now()) {
    throw new SignedIconRequestRejected('The upload link expired.');
  }
  const { status } = await sendBinary(file, {
    url: session.request.url,
    method: 'PUT',
    headers: session.request.headers,
    signal,
    timeoutMs: 60_000,
    onProgress: ({ lengthComputable, loaded, total }) => {
      if (lengthComputable && total > 0) progress(Math.round((loaded / total) * 100));
    },
  });
  if (status === 403) throw new SignedIconRequestRejected('The upload link was rejected.');
  if (status < 200 || status >= 300) throw new Error('Icon transfer failed');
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
    const ensureCurrent = () => {
      if (epoch !== coreAdminSession.epoch()) throw new SupersededOperationError();
      signal.throwIfAborted();
    };
    const sha256 = await hashBlobSha256(file, signal);
    ensureCurrent();
    const session = uploadSession(
      await coreAdminHttp.post('/branding/favicon', { sizeBytes: file.size, sha256 }, signal),
    );
    try {
      ensureCurrent();
      try {
        await putIcon(session, file, signal, progress);
      } catch (error) {
        if (!(error instanceof SignedIconRequestRejected)) throw error;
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
