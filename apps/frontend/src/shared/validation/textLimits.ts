/** Native editing limits count UTF-16 code units. Domain validators remain authoritative. */
export const TEXT_LIMITS = {
  name: 120,
  note: 4_000,
  multiline: 20_000,
  singleLine: 1_024,
  search: 256,
  email: 254,
  telephone: 64,
  url: 4_096,
  password: 4_096,
} as const;

export function defaultTextLimit(type: string, multiline = false): number | undefined {
  if (multiline) return TEXT_LIMITS.multiline;
  switch (type) {
    case 'text': return TEXT_LIMITS.singleLine;
    case 'search': return TEXT_LIMITS.search;
    case 'email': return TEXT_LIMITS.email;
    case 'tel': return TEXT_LIMITS.telephone;
    case 'url': return TEXT_LIMITS.url;
    case 'password': return TEXT_LIMITS.password;
    default: return undefined;
  }
}
