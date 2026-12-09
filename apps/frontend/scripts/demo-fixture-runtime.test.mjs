import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { fixtureRuntime, testRecipient } from '../../../scripts/dev/demo-fixture-runtime.mjs';

const project = 'platform-demo-guards';
const proof = 'fresh-test-proof-123456789012345678901234567890';
const env = {
  COMPOSE_PROJECT_NAME: project, COMPOSE_PROFILES: 'control-test',
  E2E_ALLOW_MUTATIONS: '1', E2E_ISOLATION_PROOF: proof,
};
const label = 'com.docker.compose.';
const network = `${project}_control_test_net`;
const volume = `${project}_control_postgres_test_data`;

function rig() {
  const calls = [];
  const requests = [];
  const services = Object.fromEntries(['control-postgres-test', 'control-plane-test', 'mailpit-test'].map((name, index) => [
    name, { Id: `${index + 1}`.repeat(64), State: { Running: true }, Config: { Labels: {
      [`${label}project`]: project, [`${label}service`]: name, [`${label}oneoff`]: 'False',
      [`${label}project.config_files`]: '/checkout/compose.yaml,/checkout/compose.ci.yaml',
    } }, NetworkSettings: { Networks: { [network]: { NetworkID: network, Aliases: [name] } } } },
  ]));
  const postgres = services['control-postgres-test'];
  postgres.Config.Env = ['POSTGRES_DB=platform_commercial_test', 'POSTGRES_USER=platform_control_test'];
  postgres.Mounts = [{ Type: 'volume', Name: volume, Destination: '/var/lib/postgresql' }];
  const app = services['control-plane-test'];
  app.Config.Env = ['APP_ENV=test', 'TEST_ISOLATED_RUNTIME=1', 'CONTROL_TEST_ISOLATED=1', `CONTROL_E2E_ISOLATION_NONCE=${proof}`,
    'CONTROL_DATABASE_URL=postgresql://platform_control_test:fixture@control-postgres-test:5432/platform_commercial_test?serverVersion=18',
    'CONTROL_MAILER_DSN=smtp://mailpit-test:1025'];
  app.NetworkSettings.Ports = { '8000/tcp': [{ HostIp: '127.0.0.1', HostPort: '8091' }] };
  const mail = services['mailpit-test'];
  mail.Config.Env = ['MP_MAX_MESSAGES=0'];
  mail.Config.Entrypoint = ['/mailpit'];
  mail.NetworkSettings.Ports = { '8025/tcp': [{ HostIp: '127.0.0.1', HostPort: '8026' }] };

  const json = (value) => JSON.stringify([value]);
  const engine = (args, _input, _timeout, host) => {
    calls.push(args);
    if (args[0] !== 'context') assert.equal(host, 'unix:///var/run/docker.sock');
    switch (args[0]) {
      case 'context': return 'unix:///var/run/docker.sock\n';
      case 'ps': return args[1] === '-aq' ? `${postgres.Id}\n` : `${services[args.at(-1).split('=').at(-1)]?.Id ?? ''}\n`;
      case 'inspect': return json(Object.values(services).find((service) => service.Id === args.at(-1)));
      case 'network': return json({ Name: network, Id: network,
        Labels: { [`${label}project`]: project, [`${label}network`]: 'control_test_net' },
        Containers: Object.fromEntries(Object.values(services).map(({Id}) => [Id, {}])),
      });
      case 'volume': return json({ Name: volume, Labels: { [`${label}project`]: project, [`${label}volume`]: 'control_postgres_test_data' } });
      case 'exec':
        assert.deepEqual(args.slice(-2), ['-tAc', 'SELECT current_database()']);
        return 'platform_commercial_test\n';
      default: throw new Error('Unexpected Docker action');
    }
  };
  const request = async (url, options) => {
    requests.push([url, options]);
    assert.equal(options.method, undefined);
    assert.equal(options.redirect, 'error');
    return Response.json({ status: 'ok', nonce: createHash('sha256').update(proof).digest('hex') });
  };
  return { calls, requests, engine, request, postgres, app, mail };
}

test('fixture preflight refuses default/working project and absent opt-in/profile before Docker access', async () => {
  for (const changes of [{ COMPOSE_PROJECT_NAME: 'platform' }, { COMPOSE_PROJECT_NAME: '' }, { COMPOSE_PROFILES: 'control' }, { E2E_ALLOW_MUTATIONS: '0' }]) {
    const { calls, engine } = rig();
    await assert.rejects(fixtureRuntime('catalog', { ...env, ...changes }, engine), /explicit opt-in/i);
    assert.deepEqual(calls, []);
  }
});

test('catalog refuses nominally correct test service with the wrong configured database', async () => {
  const { calls, engine, postgres } = rig();
  postgres.Config.Env[0] = 'POSTGRES_DB=platform_commercial';
  await assert.rejects(fixtureRuntime('catalog', env, engine), /dedicated platform_commercial_test/);
  assert.ok(calls.every(([command]) => command !== 'exec'));
});

test('a local-looking DOCKER_HOST cannot mask the selected remote Docker context', async () => {
  const calls = [];
  const engine = (...[args]) => {
    calls.push(args);
    return 'ssh://fixtures@example.test';
  };
  await assert.rejects(fixtureRuntime('catalog', {
    ...env, DOCKER_HOST: 'unix:///var/run/docker.sock', DOCKER_CONTEXT: 'explicit-remote',
  }, engine), /local Docker socket/);
  assert.deepEqual(calls, [['context', 'inspect', '--format', '{{.Endpoints.docker.Host}}', '--', 'explicit-remote']]);
});

test('catalog accepts the exact disposable service, DB and network and returns a pinned container ID', async () => {
  const { engine, postgres } = rig();
  const { psql } = await fixtureRuntime('catalog', env, engine);
  assert.deepEqual(psql.slice(0, 4), ['exec', '-i', postgres.Id, 'psql']);
  assert.ok(psql.includes('platform_commercial_test'));
});

test('working localhost URLs and shared Mailpit fail before any HTTP request', async () => {
  for (const changes of [{ CONTROL_API_URL: 'http://localhost:8090' }, { MAILPIT_URL: 'http://127.0.0.1:8025' }]) {
    const { engine, request, requests } = rig();
    await assert.rejects(fixtureRuntime('commercial', { ...env, ...changes }, engine, request), /does not match/);
    assert.deepEqual(requests, []);
  }
  const { engine, request, requests, mail } = rig();
  mail.Mounts = [{ Type: 'volume', Name: 'shared-mailpit-data' }];
  await assert.rejects(fixtureRuntime('commercial', env, engine, request), /shared storage/);
  assert.deepEqual(requests, []);
});

test('the HTTP API proves the test nonce before accessing only the inspected Mailpit port', async () => {
  const { engine, request, requests } = rig();
  const target = await fixtureRuntime('commercial', env, engine, request);
  assert.equal(target.mailpit, 'http://127.0.0.1:8026');
  assert.deepEqual(requests.map(([url]) => url), [
    'http://127.0.0.1:8091/health/isolation', 'http://127.0.0.1:8026/api/v1/messages?limit=1',
  ]);
});

test('fixtures use only explicit synthetic recipients', () => {
  assert.equal(testRecipient('QA+Demo@example.test'), 'qa+demo@example.test');
  assert.throws(() => testRecipient('user@example.org'), /synthetic/);
  assert.throws(() => testRecipient('user@example.test another@example.test'), /synthetic/);
});
