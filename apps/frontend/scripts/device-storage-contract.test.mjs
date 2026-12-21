import { readFileSync } from 'node:fs';
import { strict as assert } from 'node:assert';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..', '..');

function loadOpenApi(name) {
  return JSON.parse(readFileSync(path.join(root, 'contracts', 'openapi', name), 'utf8'));
}
function routesFrom(file) {
  const source = readFileSync(path.join(root, 'apps', 'backend', 'config', 'common', file), 'utf8');
  return [...source.matchAll(/\['(GET|POST|PUT|DELETE)', '([^']+)', '([^']+)'\]/g)]
    .map(match => ({ method: match[1], path: match[2].replace('/api/education', '').replace('/api/device-management', '').replace('/api/device-agent', '/agent').replace('/api/storage', ''), operation: match[3] }));
}
function operationId(file, route) {
  const map = { device: 'device_', agent: 'device_agent_', storage: 'storage_', agentStorage: 'storage_agent_' };
  const prefix = route.path.startsWith('/agent/storage')
    ? map.agentStorage
    : file === 'device-routes.php' ? (route.path.startsWith('/agent') ? map.agent : map.device) : map.storage;
  const ids = {
    classrooms: 'device_classrooms', create_classroom: 'device_create_classroom',
    update_classroom: 'device_update_classroom', archive_classroom: 'device_archive_classroom', restore_classroom: 'device_restore_classroom',
    devices: 'device_devices', create_device: 'device_create_device', device: 'device_device',
    update_device: 'device_update_device', device_sessions: 'device_sessions',
    device_enroll: 'device_enroll', revoke_device: 'device_revoke', device_events: 'device_events',
    device_session: 'device_start_session', device_session_end: 'device_end_session',
    cancel_assignment: 'device_cancel_assignment', retry_recovery: 'device_retry_recovery', device_commands: 'device_commands',
    agent_enroll: 'device_agent_enroll', agent_heartbeat: 'device_agent_heartbeat', agent_commands: 'device_agent_commands',
    agent_command_ack: 'device_agent_command_ack', agent_session: 'device_agent_session', agent_session_state: 'device_agent_session_state',
    agent_event: 'device_agent_event', agent_session_end: 'agent_session_end',
    space: 'storage_space', files: 'storage_files', ticket: 'storage_ticket', upload: 'storage_upload', download: 'storage_download',
    file_details: 'storage_file_details', file_versions: 'storage_file_versions', restore_file: 'storage_restore_file', delete_file: 'storage_delete_file',
    rename_file: 'storage_rename_file', conflicts: 'storage_conflicts', resolve_conflict: 'storage_resolve_conflict',
    agent_storage_manifest: 'storage_agent_manifest', agent_storage_manifest_read: 'storage_agent_manifest_read',
    agent_storage_manifest_rebase: 'agent_storage_manifest_rebase',
    agent_storage_ticket: 'storage_agent_ticket', agent_storage_sync: 'storage_agent_sync',
    agent_storage_space: 'storage_agent_space', agent_storage_upload: 'storage_agent_upload', agent_storage_download: 'storage_agent_download',
  };
  void prefix;
  if (/^(agent_storage_)?transfer_(start|read|refresh|parts|complete|abort)$/.test(route.operation)) {
    return route.operation.startsWith('agent_storage_') ? route.operation : `storage_${route.operation}`;
  }
  return ids[route.operation];
}
function checkRefs(openapi) {
  const schemas = openapi.components?.schemas ?? {};
  const responses = openapi.components?.responses ?? {};
  const unresolved = [];
  const walk = (node, where) => {
    if (node === null || typeof node !== 'object') return;
    if (Array.isArray(node)) return node.forEach(item => walk(item, where));
    for (const [key, value] of Object.entries(node)) {
      if (key === '$ref') {
        const schemasRef = value.startsWith('#/components/schemas/') && schemas[value.slice('#/components/schemas/'.length)];
        const responsesRef = value.startsWith('#/components/responses/') && responses[value.slice('#/components/responses/'.length)];
        const parameterRef = value.startsWith('#/components/parameters/') &&
          openapi.components?.parameters?.[value.slice('#/components/parameters/'.length)];
        if (!schemasRef && !responsesRef && !parameterRef) {
          unresolved.push(`${where}: ${value}`);
        }
      } else {
        walk(value, `${where}.${key}`);
      }
    }
  };
  walk(openapi, 'root');
  assert.deepEqual(unresolved, []);
}

const byPath = (a, b) => (a.path === b.path ? a.method.localeCompare(b.method) : a.path.localeCompare(b.path));
const httpMethods = new Set(['get', 'post', 'put', 'delete', 'patch', 'head', 'options', 'trace']);
function documentedOperations(openapi) {
  return Object.entries(openapi.paths).flatMap(([routePath, item]) =>
    Object.entries(item).filter(([method]) => httpMethods.has(method))
      .map(([method, op]) => ({ method: method.toUpperCase(), path: routePath, operationId: op.operationId })));
}

test('device-management OpenAPI matches registered routes', () => {
  const openapi = loadOpenApi('device-management.yaml');
  const routes = routesFrom('device-routes.php');
  const documented = documentedOperations(openapi);
  const actual = routes.map(route => ({ method: route.method, path: route.path, operationId: operationId('device-routes.php', route) }));
  assert.deepEqual(documented.sort(byPath), actual.sort(byPath));
  checkRefs(openapi);
});

test('classrooms and computers share search and status constraints across clients', () => {
  const { paths, components: { parameters, schemas } } = loadOpenApi('device-management.yaml');
  assert.equal(parameters.Search.name, 'search');
  assert.equal(parameters.Search.schema.maxLength, 80);
  for (const path of ['/classrooms', '/devices']) {
    assert.ok(paths[path].get.parameters.some(p => p.$ref === '#/components/parameters/Search'));
  }
  const filters = paths['/devices'].get.parameters;
  assert.equal(filters.find(p => p.name === 'classroomId').schema.format, 'uuid');
  assert.deepEqual(filters.find(p => p.name === 'status').schema, schemas.Device.properties.status);
  assert.deepEqual(schemas.Device.properties.status, schemas.DeviceDetail.properties.status);
  assert.equal(schemas.DeviceSave.properties.classroomId.nullable, true);
});

test('an active device session can be managed without disclosing a student record', () => {
  const { DeviceDetail, DeviceSession } = loadOpenApi('device-management.yaml').components.schemas;
  const state = DeviceDetail.properties.activeSession;
  assert.equal(state.nullable, true);
  assert.equal(state.additionalProperties, false);
  assert.deepEqual(Object.keys(state.properties).sort(), ['desiredStatus', 'id', 'status']);
  assert.deepEqual([...state.required].sort(), ['desiredStatus', 'id', 'status']);
  for (const key of state.required) assert.deepEqual(state.properties[key], DeviceSession.properties[key]);
  assert.equal(DeviceDetail.properties.sessions.items.$ref, '#/components/schemas/DeviceSession');
});

test('command and event history expose only technical fields to a teacher', () => {
  const { AgentCommand, DeviceCommand, DeviceEvent } = loadOpenApi('device-management.yaml').components.schemas;
  const history = DeviceCommand.properties.payload;
  const events = DeviceEvent.properties.payload;
  assert.equal(history.additionalProperties, false);
  assert.deepEqual(Object.keys(history.properties), ['sessionId']);
  assert.equal(events.additionalProperties, false);
  assert.deepEqual(Object.keys(events.properties).sort(), ['from', 'status']);
  const assignment = AgentCommand.properties.payload.properties;
  assert.deepEqual(Object.keys(assignment).sort(), ['sessionId', 'studentId']);
  for (const field of Object.values(assignment)) assert.equal(field.format, 'uuid');
});

test('storage keeps device credentials separate from the selected student organization', () => {
  const api = loadOpenApi('storage.yaml');
  const organization = api.components.parameters.Organization;
  assert.equal(organization.name, 'X-Platform-Organization');
  assert.equal(organization.in, 'header');
  assert.equal(organization.required, true);
  for (const { path, method } of documentedOperations(api)) {
    const operation = api.paths[path][method.toLowerCase()];
    const device = path.startsWith('/agent/');
    const scheme = device ? 'deviceBearer' : 'sessionBearer';
    assert.equal(api.components.securitySchemes[scheme].scheme, 'bearer');
    assert.deepEqual(operation.security, [{ [scheme]: [] }], method + ' ' + path);
    const headers = (operation.parameters ?? []).filter((p) => p.$ref === '#/components/parameters/Organization');
    assert.equal(headers.length, device ? 0 : 1, method + ' ' + path);
    if (!device) assert.equal(operation.responses['400'].$ref, '#/components/responses/InvalidOrganization');
  }
});

test('storage OpenAPI matches registered routes', () => {
  const openapi = loadOpenApi('storage.yaml');
  const routes = routesFrom('storage-routes.php');
  const documented = documentedOperations(openapi);
  const actual = routes.map(route => ({ method: route.method, path: route.path, operationId: operationId('storage-routes.php', route) }));
  assert.deepEqual(documented.sort(byPath), actual.sort(byPath));
  checkRefs(openapi);
});
