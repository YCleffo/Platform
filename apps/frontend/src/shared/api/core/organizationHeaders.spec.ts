import { describe, expect, it } from 'vitest';
import { organizationHeaders } from './organizationHeaders';

describe('organizationHeaders', () => {
  it.each([undefined, null, '', '  '])('omits all context when the organization is %s', (org) => {
    expect(organizationHeaders(org, 'student')).toBeUndefined();
  });

  it('uses the same explicit selection in every module, without retaining previous values', () => {
    expect(organizationHeaders(' org1 ', ' student1 ')).toEqual({
      'X-Platform-Organization': 'org1',
      'X-Platform-Student': 'student1',
    });
    expect(organizationHeaders('org2', ' ')).toEqual({ 'X-Platform-Organization': 'org2' });
    expect(organizationHeaders()).toBeUndefined();
  });
});
