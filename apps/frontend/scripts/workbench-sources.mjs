import { fileURLToPath } from 'node:url';
import { runnerImport } from 'vite';

// Both the browser scenarios and the contract tests need the complete import graph.
async function load(source) {
  const file = fileURLToPath(new URL(`../src/${source}`, import.meta.url));
  const { module } = await runnerImport(file, { configFile: false, envFile: false });
  return module;
}

export const { coreOperations, coreResources } = await load('modules/admin/workbench/catalog.ts');
export const { operatorOperations } = await load('modules/commercial/operator/operations.ts');

export async function loadWorkbenchMessages(locale) {
  const { default: messages } = await load(`shared/i18n/messages/${locale}.ts`);
  return messages;
}
