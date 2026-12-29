import { describe, expect, it } from 'vitest';
import {
  entityValue,
  initialData,
  operationFields,
  serialize,
  operationPath,
  rowsFrom,
  FormValidationError,
} from './form';
import { coreOperations, coreResources } from './catalog';
const id = '01900000-0000-7000-8000-000000000001';
const operation = (key: string) => coreOperations.find((op) => op.key === key)!;
describe('Core workflow request contracts', () => {
  it('covers the 57 previously generic operations with structured forms and lists', () => {
    const previous = coreOperations.filter((op) => op.key !== 'erasure.preflight');
    expect(previous.length + coreResources.length).toBe(57);
    expect(new Set(coreOperations.map((o) => o.method + ' ' + o.path)).size).toBe(
      coreOperations.length,
    );
  });
  it('offers a separate operator-only GET before erasure and sends only the case ID', () => {
    const preflight = operation('erasure.preflight');
    expect(coreOperations.filter((op) => op.key === 'erasure.preflight')).toHaveLength(1);
    expect(preflight.method).toBe('GET');
    expect(preflight.permission).toBe('core.privacy.erasure.manage');
    expect(preflight.danger).toBeFalsy();
    expect(operationPath(preflight, {}, { id })).toBe(
      '/core/privacy/erasure-cases/' + id + '/preflight',
    );
    expect(serialize(preflight.fields, { id, subjectPersonId: id, limit: 25 })).toEqual({});
    const actions = coreResources.find((item) => item.key === 'erasureCases')!.actions;
    expect(actions).toContain('erasure.preflight');
    expect(actions.indexOf('erasure.preflight')).toBeLessThan(actions.indexOf('erasure.execute'));
    expect(operation('erasure.execute').danger).toBe(true);
  });
  it('creates an erasure case with sourceRequestId, not rejected legacy keys', () => {
    const op = operation('erasure.create');
    const body = serialize(op.fields, {
      subjectPersonId: id,
      reasonCode: 'request',
      sourceRequestId: id,
      deadlineAt: '2026-12-01T12:30:00Z',
      deadlineCalendarType: 'calendar_days',
      requestId: 'untrusted',
      scopeType: 'subject',
    });
    expect(body).toEqual({
      subjectPersonId: id,
      reasonCode: 'request',
      sourceRequestId: id,
      deadlineAt: '2026-12-01T12:30:00Z',
      deadlineCalendarType: 'calendar_days',
    });
  });
  it('uses status instead of toStatus for the actual incident API', () => {
    const op = operation('incident.transition');
    const data = { id, status: 'contained', reasonCode: 'investigated' };
    expect(operationPath(op, {}, data)).toBe('/core/privacy/incidents/' + id + '/transition');
    expect(serialize(op.fields, data)).toEqual({ status: 'contained', reasonCode: 'investigated' });
  });
  it('does not seed action targets from the current row state', () => {
    expect(
      initialData(operation('incident.transition').fields, { id, status: 'detected' }).status,
    ).toBe('investigating');
    expect(
      initialData(operation('hold.release').fields, { id, reasonCode: 'litigation' }).reasonCode,
    ).toBe('');
  });
  it('keeps protected roles immutable and does not invent lifecycle permissions', () => {
    expect(operation('role.update').blocked!({ isSystem: true })).toBe(true);
    expect(operation('role.replace').blocked!({ isProtected: true })).toBe(true);
    expect(operation('account.disable').permission).toBe('core.accounts.manage');
    expect(operation('account.approve').blocked!({ status: 'active' })).toBe(true);
    expect(operation('account.enable').blocked!({ status: 'disabled' })).toBe(false);
    expect(operation('person.update').permission).toBe('core.persons.manage');
  });
  it.each(['declared', 'verification_pending', 'verified', 'revoked', 'rejected', 'expired'])(
    'binds representation actions to the selected %s record',
    (status) => {
      const verify = operation('representation.verify');
      const revoke = operation('representation.revoke');
      expect(verify.blocked!({ status })).toBe(
        !['declared', 'verification_pending'].includes(status),
      );
      expect(revoke.blocked!({ status })).toBe(status !== 'verified');
      expect(operationPath(verify, { id }, {})).toBe(
        '/core/privacy/representations/' + id + '/verify',
      );
      for (const action of [verify, revoke]) {
        const row = { id, status };
        expect(operationFields(action, row).some((field) => field.name === 'id')).toBe(false);
        const selector = operationFields(action, {}).find((field) => field.name === 'id')!;
        expect(selector.path).toBe('/core/privacy/work-items/representation');
        expect(selector.blocked!(row)).toBe(action.blocked!(row));
        const other = '01900000-0000-7000-8000-000000000002';
        expect(operationPath(action, row, { id: other })).toBe(action.path.replace('{id}', id));
        expect(operationPath(action, {}, { id: other })).toBe(action.path.replace('{id}', other));
        expect(() => operationPath(action, {}, {})).toThrow(FormValidationError);
      }
    },
  );
  it('uses the public credential identifier and limits new keys to active machine accounts', () => {
    const create = operation('credential.create');
    const rotate = operation('credential.rotate');
    const revoke = operation('credential.revoke');
    const credentialId = '01900000-0000-7000-8000-000000000002';
    expect(create.blocked?.({ accountType: 'service', status: 'active' })).toBe(false);
    expect(create.blocked?.({ accountType: 'human', status: 'active' })).toBe(true);
    expect(rotate.blocked?.({ accountType: 'system', status: 'disabled' })).toBe(true);
    expect(revoke.blocked?.({ accountType: 'system', status: 'disabled' })).toBe(false);
    expect(serialize(create.fields, { scopes: ['usage.report'], name: 'ignored' })).toEqual({
      scopes: ['usage.report'],
      expiresAt: null,
    });
    for (const action of [rotate, revoke]) {
      const selectedId = entityValue(action.fields[0]!, { id, credentialId });
      expect(selectedId).toBe(credentialId);
      expect(entityValue(action.fields[0]!, { id })).toBe('');
      expect(operationPath(action, { id }, { credentialId: selectedId })).toContain(
        `/${credentialId}/`,
      );
    }
  });
  it('retains unchanged nullable person values and false booleans', () => {
    const op = operation('person.update');
    expect(
      serialize(
        op.fields,
        initialData(op.fields, {
          givenName: 'Alex',
          familyName: 'Smith',
          middleName: null,
          displayName: null,
          birthDate: null,
          jobTitle: null,
        }),
      ),
    ).toEqual({
      givenName: 'Alex',
      familyName: 'Smith',
      middleName: null,
      displayName: null,
      birthDate: null,
      jobTitle: null,
    });
    expect(
      serialize(operation('person.contact').fields, {
        contactType: 'email',
        value: 'a@example.test',
        label: '',
        isPrimary: false,
      }),
    ).toEqual({ contactType: 'email', value: 'a@example.test', label: null, isPrimary: false });
  });
  it('does not mix path-only identifiers into a request body', () => {
    const op = operation('role.assign');
    expect(serialize(op.fields, { accountId: id, roleId: id })).toEqual({});
    expect(operationPath(op, {}, { accountId: id, roleId: id })).toBe(
      '/core/accounts/' + id + '/roles/' + id,
    );
  });
  it('permits an explicit empty permission replacement', () => {
    const op = operation('role.replace');
    expect(serialize(op.fields, { permissions: [] })).toEqual({ permissions: [] });
  });
  it.each(['../secrets', 'not-a-uuid', id + '/extra'])('rejects path injection %s', (value) => {
    expect(() => operationPath(operation('person.detail'), { id: value }, {})).toThrow(
      FormValidationError,
    );
  });
  it.each([
    ['limit', 0],
    ['limit', 101],
    ['limit', 1.5],
    ['limit', 'oops'],
  ])('rejects invalid batch %s=%s', (key, value) => {
    expect(() => serialize(operation('erasure.execute').fields, { id, [key]: value })).toThrow(
      FormValidationError,
    );
  });
  it('drops hidden hold scope fields and validates machine codes', () => {
    const op = operation('hold.create');
    expect(
      serialize(op.fields, {
        scopeType: 'resource',
        resourceType: 'file',
        resourceId: id,
        subjectPersonId: id,
        purposeCode: 'billing',
        reasonCode: 'litigation',
      }),
    ).toEqual({
      scopeType: 'resource',
      resourceType: 'file',
      resourceId: id,
      reasonCode: 'litigation',
    });
    expect(() =>
      serialize(op.fields, { scopeType: 'subject', subjectPersonId: id, reasonCode: 'bad code' }),
    ).toThrow();
  });
  it('rejects invalid date normalization, duplicate lists and unsupported enums', () => {
    expect(() =>
      serialize(operation('person.create').fields, {
        givenName: 'A',
        familyName: 'B',
        birthDate: '2026-02-31',
      }),
    ).toThrow();
    expect(() =>
      serialize(operation('incident.create').fields, {
        incidentType: 'access',
        reasonCode: 'detected',
        categoryCodes: ['contact', 'contact'],
      }),
    ).toThrow();
    expect(() =>
      serialize(operation('incident.transition').fields, {
        id,
        status: 'anything',
        reasonCode: 'x',
      }),
    ).toThrow();
  });
  it('rejects a malformed list instead of showing a false empty result', () => {
    expect(() => rowsFrom({ message: 'wrong server' })).toThrow();
    expect(rowsFrom({ items: [{ id }], pagination: { total: 100 } }).total).toBe(100);
  });
});
