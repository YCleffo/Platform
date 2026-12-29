import { readFileSync } from 'node:fs';
import { fixtureRuntime, testRecipient } from './demo-fixture-runtime.mjs';

async function run() {
  const action = process.argv[2];
  if (action === 'catalog') {
    const { psql, execute } = await fixtureRuntime(action);
    const sql = readFileSync(new URL('./seed-demo-catalog.sql', import.meta.url));
    execute(psql, sql, 60_000);
    console.log('Demo catalog seeded in platform_commercial_test.');
    return;
  }
  if (action === 'previews') {
    const recipient = testRecipient(process.env.PREVIEW_TO ?? 'preview@platform.test');
    const { coreId, commercialId, coreMailpit, mailpit, execute } = await fixtureRuntime(action);
    console.log(execute(['exec', '-e', 'CORE_AUTH_BROWSER_SMTP=1', coreId, 'php', 'yii', 'communication:preview-emails',
      `--to=${recipient}`, '--locale=all'], undefined, 60_000).trim());
    console.log(execute(['exec', commercialId, 'php', 'bin/console', 'control:preview-emails', `--to=${recipient}`, '--locale=all'], undefined, 60_000).trim());
    console.log(`Core inbox ${coreMailpit}; Commercial inbox ${mailpit}. Existing mail is retained.`);
    return;
  }
  throw new Error('Expected catalog or previews.');
}

run().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
