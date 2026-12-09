import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';

const label = 'com.docker.compose.';
const commercial = {
  profile: 'control-test', database: 'platform_commercial_test', dbKey: 'CONTROL_TEST_DB',
  postgres: 'control-postgres-test', volume: 'control_postgres_test_data', network: 'control_test_net',
  app: 'control-plane-test', mail: 'mailpit-test',
};
const core = {
  profile: 'test', database: 'platform_test', dbKey: 'POSTGRES_TEST_DB',
  postgres: 'postgres-test', volume: 'postgres_test_data', network: 'test_net',
  app: 'backend-test', mail: 'mailpit-core-test',
};

const vars = (container) => Object.fromEntries((container.Config?.Env ?? []).map((entry) => {
  const separator = entry.indexOf('=');
  return [entry.slice(0, separator), entry.slice(separator + 1)];
}));

function docker(args, input, timeout = 20_000, host) {
  const env = { ...process.env };
  if (host) {
    delete env.DOCKER_CONTEXT;
    delete env.DOCKER_HOST;
  }
  const result = spawnSync('docker', host ? ['--host', host, ...args] : args, { env, encoding: 'utf8', input, timeout, windowsHide: true });
  // Do not echo Docker's stderr/inspect output: these can contain internal configuration.
  if (result.status !== 0) throw new Error(`Docker ${args[0]} failed (${result.status ?? result.error?.code ?? 'unknown error'}).`);
  return result.stdout;
}

export function testRecipient(value) {
  if (!/^[a-z0-9][a-z0-9._+-]*@(?:[a-z0-9][a-z0-9-]*\.)+test$/i.test(value)) {
    throw new Error('Use a synthetic recipient under .test.');
  }
  return value.toLowerCase();
}

function localOrigin(container, port, requested) {
  const [binding, extra] = container.NetworkSettings?.Ports?.[`${port}/tcp`] ?? [];
  if (extra || binding?.HostIp !== '127.0.0.1' || !/^\d+$/.test(binding.HostPort)) {
    throw new Error('Expected an exclusive loopback publication on the disposable service.');
  }
  const origin = `http://127.0.0.1:${binding.HostPort}`;
  if (requested && requested !== origin && requested !== `${origin}/`
      && requested !== origin.replace('127.0.0.1', 'localhost') && requested !== `${origin.replace('127.0.0.1', 'localhost')}/`) {
    throw new Error('The requested URL does not match the disposable service publication.');
  }
  return origin;
}

function dsnMatches(value, {protocol, hostname, port, pathname, user}) {
  try {
    const url = new URL(value);
    return url.protocol === protocol && url.hostname === hostname && url.port === port && url.pathname === pathname
      && !url.hash && (user === undefined ? !url.username && !url.password && !url.search : decodeURIComponent(url.username) === user);
  } catch {
    return false;
  }
}

export async function fixtureRuntime(action, env = process.env, engine = docker, request = fetch) {
  if (!['catalog', 'commercial', 'previews'].includes(action)) throw new Error('Unknown demo fixture action.');
  const project = env.COMPOSE_PROJECT_NAME ?? '';
  const projectPattern = env.CI === 'true' ? /^platform-[a-z0-9-]+-ci$/ : /^platform-demo-[a-z0-9][a-z0-9-]*$/;
  const planes = action === 'previews' ? [commercial, core] : [commercial];
  const profiles = new Set((env.COMPOSE_PROFILES ?? '').split(','));
  if (env.E2E_ALLOW_MUTATIONS !== '1' || !projectPattern.test(project) || planes.some(({profile}) => !profiles.has(profile))) {
    throw new Error('Explicit opt-in (E2E_ALLOW_MUTATIONS=1), disposable COMPOSE_PROJECT_NAME and test COMPOSE_PROFILES are required.');
  }
  if (action !== 'catalog' && (env.E2E_ISOLATION_PROOF ?? '').length < 32) throw new Error('A fresh fixture isolation nonce is required.');
  const dockerHost = (env.DOCKER_CONTEXT ? undefined : env.DOCKER_HOST)
    || engine(['context', 'inspect', '--format', '{{.Endpoints.docker.Host}}', ...(env.DOCKER_CONTEXT ? ['--', env.DOCKER_CONTEXT] : [])]).trim();
  if (!/^(?:unix:\/\/\/|npipe:\/\/\/\/\.\/pipe\/)/.test(dockerHost)) throw new Error('The demo fixtures require a local Docker socket.');
  const execute = (args, input, timeout) => engine(args, input, timeout, dockerHost);

  function service(name) {
    const ids = execute(['ps', '-q', '--no-trunc', '--filter', `label=${label}project=${project}`,
      '--filter', `label=${label}service=${name}`]).trim().split(/\s+/);
    if (ids.length !== 1 || !/^[a-f0-9]{64}$/.test(ids[0])) throw new Error(`Expected one running disposable ${name} service in ${project}.`);
    const [container] = JSON.parse(execute(['inspect', '--type', 'container', ids[0]]));
    const labels = container.Config?.Labels ?? {};
    if (container.Id !== ids[0] || !container.State?.Running || labels[`${label}project`] !== project
        || labels[`${label}service`] !== name || labels[`${label}oneoff`] !== 'False'
        || !labels[`${label}project.config_files`]?.split(',').some((file) => /(?:^|[\\/])compose\.ci\.yaml$/.test(file))) {
      throw new Error(`Service ${name} is not from the canonical disposable Compose configuration.`);
    }
    return container;
  }

  function ownedNetwork(name) {
    const network = `${project}_${name}`;
    const [metadata] = JSON.parse(execute(['network', 'inspect', network]));
    if (metadata.Name !== network || metadata.Labels?.[`${label}project`] !== project
        || metadata.Labels?.[`${label}network`] !== name) throw new Error(`Expected the project-owned ${name} network.`);
    return metadata;
  }

  function requireDedicatedNetwork(plane, ...containers) {
    const metadata = ownedNetwork(plane.network);
    const network = metadata.Name;
    if (!containers.every((container) => {
          const member = container.NetworkSettings?.Networks?.[network];
          return member?.NetworkID === metadata.Id && metadata.Containers?.[container.Id]
            && member.Aliases?.includes(container.Config.Labels[`${label}service`]);
        })) throw new Error(`Expected the project-owned ${plane.network} for all fixture services.`);
    for (const container of containers) {
      const serviceName = container.Config.Labels[`${label}service`];
      const attachments = Object.keys(container.NetworkSettings.Networks);
      const other = `${project}_${core.network}`;
      if (attachments.some((name) => name !== network && !(serviceName === commercial.app && name === other))
          || container.HostConfig?.ExtraHosts?.length || container.HostConfig?.Links?.length || container.HostConfig?.Dns?.length) {
        throw new Error(`Unexpected network for ${serviceName}.`);
      }
      if (network !== other && attachments.includes(other)) {
        const testNetwork = ownedNetwork(core.network);
        if (testNetwork.Id !== container.NetworkSettings.Networks[other].NetworkID || !testNetwork.Containers?.[container.Id]) {
          throw new Error(`Unexpected second fixture network for ${serviceName}.`);
        }
      }
    }
    const allowed = plane === commercial
      ? [commercial.postgres, commercial.app, commercial.mail]
      : [core.postgres, core.app, core.mail, commercial.app, 'redis-test', 'seaweedfs-test'];
    for (const id of Object.keys(metadata.Containers ?? {})) {
      const [member] = JSON.parse(execute(['inspect', '--type', 'container', id]));
      if (member.Config?.Labels?.[`${label}project`] !== project || !allowed.includes(member.Config?.Labels?.[`${label}service`])) {
        throw new Error(`Unexpected service on the fixture ${plane.network}.`);
      }
    }
  }

  function databaseFor(plane) {
    if (env[plane.dbKey] !== undefined && env[plane.dbKey] !== plane.database) throw new Error(`Expected ${plane.dbKey}=${plane.database}.`);
    const postgres = service(plane.postgres);
    const pg = vars(postgres);
    const name = `${project}_${plane.volume}`;
    const [volume] = JSON.parse(execute(['volume', 'inspect', name]));
    if (pg.POSTGRES_DB !== plane.database || !/^[a-z_][a-z0-9_]*$/.test(pg.POSTGRES_USER ?? '')
        || volume.Name !== name || volume.Labels?.[`${label}project`] !== project || volume.Labels?.[`${label}volume`] !== plane.volume
        || !postgres.Mounts?.some(({Type, Name, Destination}) => Type === 'volume' && Name === name && Destination === '/var/lib/postgresql')) {
      throw new Error(`Expected a dedicated ${plane.database} service and volume.`);
    }
    const users = execute(['ps', '-aq', '--no-trunc', '--filter', `volume=${name}`]).trim();
    if (users !== postgres.Id) throw new Error('The fixture PostgreSQL volume is shared.');
    const psql = ['exec', '-i', postgres.Id, 'psql', '-X', '-h', '/var/run/postgresql', '-U', pg.POSTGRES_USER,
      '-d', plane.database, '-v', 'ON_ERROR_STOP=1'];
    if (execute([...psql, '-tAc', 'SELECT current_database()']).trim() !== plane.database) {
      throw new Error(`PostgreSQL did not verify the ${plane.database} target.`);
    }
    return { postgres, pg, psql };
  }

  function bindMail(plane, postgres) {
    const app = service(plane.app);
    const mail = service(plane.mail);
    const appEnv = vars(app);
    const mailEnv = vars(mail);
    requireDedicatedNetwork(plane, postgres, app, mail);
    if (mail.Config.Entrypoint?.join(' ') !== '/mailpit' || mail.Config.Cmd?.length || mail.Mounts?.length
        || mailEnv.MP_MAX_MESSAGES !== '0' || Object.keys(mailEnv).some((key) => key.startsWith('MP_') && key !== 'MP_MAX_MESSAGES')
        || Object.entries(mail.NetworkSettings.Ports).some(([port, bindings]) => port !== '8025/tcp' && bindings?.length)) {
      throw new Error('Expected a dedicated Mailpit without external forwarding, shared storage, or pruning.');
    }
    if (appEnv.APP_ENV !== 'test' || appEnv.TEST_ISOLATED_RUNTIME !== '1') throw new Error('The application is not in the isolated test runtime.');
    const mailpit = localOrigin(mail, 8025, plane === commercial ? env.MAILPIT_URL : undefined);
    return { app, appEnv, mailpit };
  }

  const target = databaseFor(commercial);
  if (action === 'catalog') {
    requireDedicatedNetwork(commercial, target.postgres);
    return { psql: target.psql, execute };
  }

  const control = bindMail(commercial, target.postgres);
  const proof = env.E2E_ISOLATION_PROOF;
  if (control.appEnv.CONTROL_TEST_ISOLATED !== '1' || control.appEnv.CONTROL_E2E_ISOLATION_NONCE !== proof
      || !dsnMatches(control.appEnv.CONTROL_DATABASE_URL, { protocol: 'postgresql:', hostname: commercial.postgres, port: '5432',
        pathname: `/${commercial.database}`, user: target.pg.POSTGRES_USER })
      || !dsnMatches(control.appEnv.CONTROL_MAILER_DSN, { protocol: 'smtp:', hostname: commercial.mail, port: '1025', pathname: '' })) {
    throw new Error('Commercial test database, isolation nonce or SMTP sink does not match the dedicated services.');
  }
  const api = localOrigin(control.app, 8000, env.CONTROL_API_URL);
  const proofResponse = await request(`${api}/health/isolation`, { redirect: 'error', signal: AbortSignal.timeout(5000) });
  const body = await proofResponse.json();
  if (!proofResponse.ok || body?.status !== 'ok' || body.nonce !== createHash('sha256').update(proof).digest('hex')) {
    throw new Error('The published Commercial endpoint did not prove its isolated fixture identity.');
  }

  let backend;
  if (action === 'previews') {
    const coreTarget = databaseFor(core);
    backend = bindMail(core, coreTarget.postgres);
    const actual = backend.appEnv;
    if (actual.DB_HOST !== core.postgres || actual.DB_NAME !== core.database || actual.DB_PORT !== '5432'
        || actual.DB_USER !== coreTarget.pg.POSTGRES_USER || actual.E2E_ISOLATION_PROOF !== proof || actual.REDIS_HOST !== 'redis-test'
        || actual.SMTP_HOST !== core.mail || actual.SMTP_PORT !== '1025' || actual.SMTP_ENCRYPTION !== 'none'
        || actual.SMTP_USERNAME || actual.SMTP_PASSWORD) {
      throw new Error('Core test database, isolation nonce or SMTP sink does not match the dedicated services.');
    }
  }
  for (const runtime of [control, backend].filter(Boolean)) {
    const response = await request(`${runtime.mailpit}/api/v1/messages?limit=1`, { redirect: 'error', signal: AbortSignal.timeout(5000) });
    if (!response.ok) throw new Error('The dedicated Mailpit HTTP endpoint is unavailable.');
    await response.body?.cancel();
  }
  return { api, mailpit: control.mailpit, commercialId: control.app.Id, coreId: backend?.app.Id, coreMailpit: backend?.mailpit, execute };
}
