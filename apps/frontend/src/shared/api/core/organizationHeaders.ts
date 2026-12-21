/** Personal requests must not inherit the last organization or a student selection. */
export function organizationHeaders(
  organizationId?: string | null,
  studentId?: string,
): Record<string, string> | undefined {
  const org = organizationId?.trim();
  if (!org) return undefined;
  const student = studentId?.trim();
  return {
    'X-Platform-Organization': org,
    ...(student ? { 'X-Platform-Student': student } : {}),
  };
}
