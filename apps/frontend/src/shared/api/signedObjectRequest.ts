export interface SignedObjectRequest {
  url: string;
  method: 'GET' | 'PUT';
  headers: Record<string, string>;
  expiresAt: string;
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);

export function isSignedObjectRequest(value: unknown): value is SignedObjectRequest {
  if (
    !isRecord(value) ||
    typeof value.url !== 'string' ||
    (value.method !== 'GET' && value.method !== 'PUT') ||
    typeof value.expiresAt !== 'string' ||
    !Number.isFinite(Date.parse(value.expiresAt)) ||
    !isRecord(value.headers) ||
    Object.entries(value.headers).some(
      ([name, header]) =>
        typeof header !== 'string' || /^(authorization|cookie|proxy-authorization)$/i.test(name),
    )
  ) {
    return false;
  }
  try {
    const url = new URL(value.url);
    return (
      !url.username &&
      !url.password &&
      !url.hash &&
      (url.protocol === 'https:' ||
        (url.protocol === 'http:' && ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname)))
    );
  } catch {
    return false;
  }
}
