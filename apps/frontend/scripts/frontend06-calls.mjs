import { dirname, join, resolve } from 'node:path';
import ts from 'typescript';
import { parse } from 'vue/compiler-sfc';

export function parseSource(file, contents) {
  let code = contents;
  const components = new Set();
  if (file.endsWith('.vue')) {
    const { descriptor } = parse(contents, { filename: file });
    const lines = [];
    function include(text, start) {
      for (const [index, line] of text.split('\n').entries()) {
        const position = start - 1 + index;
        lines[position] = (lines[position] ?? '') + line;
      }
    }
    for (const block of [descriptor.script, descriptor.scriptSetup]) {
      if (block) include(block.content, block.loc.start.line);
    }
    function eventHandlers(element) {
      if (element?.tag) components.add(element.tag);
      for (const prop of element?.props ?? []) {
        if (prop.name === 'on' && prop.exp) include(';' + prop.exp.content + ';', prop.exp.loc.start.line);
      }
      for (const child of element?.children ?? []) eventHandlers(child);
    }
    eventHandlers(descriptor.template?.ast);
    code = lines.join('\n');
  }
  return { file, contents, components, ast: ts.createSourceFile(file, code, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS) };
}

export function walk(node, visit) {
  visit(node);
  ts.forEachChild(node, child => walk(child, visit));
}

export function property(object, name) {
  if (!object || !ts.isObjectLiteralExpression(object)) return undefined;
  return object.properties.find(field => ts.isPropertyAssignment(field) && field.name.getText() === name)?.initializer;
}

export function declaration(node, name) {
  for (let scope = node.parent; scope; scope = scope.parent) {
    if (!ts.isBlock(scope) && !ts.isSourceFile(scope)) continue;
    for (const statement of scope.statements) {
      if (!ts.isVariableStatement(statement)) continue;
      for (const variable of statement.declarationList.declarations) {
        if (variable.name.getText() === name) return variable.initializer;
      }
    }
  }
}

// File identity is part of every key. In particular, activityApi in Education
// and activityApi in Activity must never satisfy each other's operations.
function key(file, owner, action) {
  return file + '#' + (owner ?? '') + '.' + action;
}

function httpConfig(object) {
  const call = object.parent;
  if (!ts.isCallExpression(call) || call.expression.getText() !== 'createHttpClient') return;
  if (ts.isVariableDeclaration(call.parent)) return call.parent.name.getText();
}

export function caller(node) {
  for (let current = node.parent; current; current = current.parent) {
    if (ts.isPropertyAssignment(current) || ts.isMethodDeclaration(current)) {
      const object = current.parent;
      const action = current.name.getText();
      if (ts.isClassDeclaration(object) && object.name) return { action, owner: object.name.text };
      if (ts.isObjectLiteralExpression(object)) {
        if (ts.isVariableDeclaration(object.parent)) return { action, owner: object.parent.name.getText() };
        if (ts.isReturnStatement(object.parent)) return { action };
        const owner = httpConfig(object);
        if (owner) return { action, owner };
      }
    }
    if (ts.isFunctionDeclaration(current) && current.name) return { action: current.name.text };
    if (ts.isVariableDeclaration(current) && current.initializer &&
      (ts.isArrowFunction(current.initializer) || ts.isFunctionExpression(current.initializer))) {
      return { action: current.name.getText() };
    }
  }
  return {};
}

// Use the compiler's bindings (including aliases and shadowing) for application
// sources only. Never load tests, node_modules or ambient library declarations.
export function indexConsumers(sources, importedFile, expand) {
  const files = new Map(sources.map(source => [resolve(source.file), source.ast]));
  const options = { allowNonTsExtensions: true, noLib: true, noImplicitThis: true, types: [], target: ts.ScriptTarget.Latest };
  const host = ts.createCompilerHost(options);
  host.getSourceFile = file => files.get(resolve(file));
  host.resolveModuleNames = (names, file) => names.map(name => {
    const path = importedFile(resolve(file), name);
    return path ? { resolvedFileName: path, extension: ts.Extension.Ts } : undefined;
  });
  const program = ts.createProgram([...files.keys()], options, host);
  const checker = program.getTypeChecker();
  const edges = new Map();
  const fileOf = node => resolve(node.getSourceFile().fileName);
  const symbol = node => {
    const found = checker.getSymbolAtLocation(node);
    return found?.flags & ts.SymbolFlags.Alias ? checker.getAliasedSymbol(found) : found;
  };
  const symbolDeclaration = node => symbol(node)?.valueDeclaration;
  function add(target, node, parent = caller(node)) {
    const file = fileOf(node);
    const line = node.getSourceFile().getLineAndCharacterOfPosition(node.getStart()).line + 1;
    let outer = node;
    while (outer.parent && !ts.isSourceFile(outer.parent)) outer = outer.parent;
    const exported = ts.isFunctionDeclaration(outer) && outer.modifiers?.some(m => m.kind === ts.SyntaxKind.ExportKeyword)
      ? outer.name?.text : undefined;
    const calls = edges.get(target) ?? [];
    calls.push({ file, line, exported, parent: parent.action ? key(file, parent.owner, parent.action) : null });
    edges.set(target, calls);
  }

  // TypeScript does not infer a Promise or Pinia store here (noLib, no dependencies).
  // Resolve only direct local module bindings and the actions the setup store returns.
  function importedBinding(binding) {
    if (!ts.isBindingElement(binding) || !ts.isObjectBindingPattern(binding.parent) || binding.dotDotDotToken) return;
    const declaration = binding.parent.parent;
    if (!ts.isVariableDeclaration(declaration) || !declaration.initializer ||
        !ts.isAwaitExpression(declaration.initializer)) return;
    const call = declaration.initializer.expression;
    if (!ts.isCallExpression(call) || call.expression.kind !== ts.SyntaxKind.ImportKeyword ||
        !call.arguments[0] || !ts.isStringLiteral(call.arguments[0])) return;
    const file = importedFile(fileOf(call), call.arguments[0].text);
    const module = file && files.get(file);
    const exported = (binding.propertyName ?? binding.name).getText();
    if (!module || !symbol(module)) return;
    const member = checker.getExportsOfModule(symbol(module)).find(item => item.name === exported);
    return member?.valueDeclaration;
  }
  function setupStore(factory) {
    return factory && ts.isVariableDeclaration(factory) && factory.initializer &&
      ts.isCallExpression(factory.initializer) && factory.initializer.expression.getText() === 'defineStore'
      ? factory.initializer : undefined;
  }
  function storeAction(expr) {
    if (!ts.isPropertyAccessExpression(expr)) return;
    const binding = symbolDeclaration(expr.expression);
    if (!binding || !ts.isVariableDeclaration(binding) || !binding.initializer ||
        !ts.isCallExpression(binding.initializer)) return;
    const setup = setupStore(symbolDeclaration(binding.initializer.expression))?.arguments[1];
    if (!setup || !ts.isArrowFunction(setup)) return;
    const signature = checker.getSignatureFromDeclaration(setup);
    if (!signature) return;
    const api = checker.getReturnTypeOfSignature(signature);
    const field = checker.getPropertyOfType(api, expr.name.text)?.valueDeclaration;
    if (field && ts.isShorthandPropertyAssignment(field)) {
      return checker.getShorthandAssignmentValueSymbol(field)?.valueDeclaration;
    }
  }

  const callbacks = new Map();
  function invokedArgumentIndexes(call) {
    const fn = symbolDeclaration(call.expression) ?? storeAction(call.expression);
    if (!fn || !ts.isFunctionDeclaration(fn) || !fn.body) return [];
    if (!callbacks.has(fn)) {
      const params = fn.parameters.map(parameter => symbol(parameter.name));
      const invoked = new Set();
      walk(fn.body, node => {
        if (!ts.isCallExpression(node) || !ts.isIdentifier(node.expression)) return;
        const ref = symbol(node.expression);
        const index = ref && params.indexOf(ref);
        if (index >= 0) invoked.add(index);
      });
      callbacks.set(fn, invoked);
    }
    return callbacks.get(fn);
  }

  function receiver(expr, action, node, seen = new Set()) {
    if (expr.kind === ts.SyntaxKind.ThisKeyword) {
      const { owner } = caller(node);
      if (owner) add(key(fileOf(node), owner, action), node);
      return;
    }
    const reference = symbolDeclaration(expr);
    const binding = reference && ts.isBindingElement(reference) ? importedBinding(reference) : reference;
    if (!binding || seen.has(binding) || !ts.isVariableDeclaration(binding)) return;
    seen.add(binding);
    const init = binding.initializer;
    if (!init) return;
    if (ts.isNewExpression(init) && init.expression.getText() === 'Proxy' && init.arguments?.[0]) {
      receiver(init.arguments[0], action, node, seen);
    } else if (ts.isCallExpression(init)) {
      const factory = symbolDeclaration(init.expression);
      const config = init.arguments[0];
      if (factory && ts.isFunctionDeclaration(factory) && factory.name?.text === 'createHttpClient' &&
          /\/shared\/api\/http\.ts$/.test(fileOf(factory).replaceAll('\\', '/')) &&
          ['request', 'get', 'post', 'put', 'patch', 'delete'].includes(action) &&
          config && ts.isObjectLiteralExpression(config) && property(config, 'refreshTokens') && property(config, 'getAccessToken')) {
        add(key(fileOf(binding), binding.name.getText(), 'refreshTokens'), node);
      }
      if (setupStore(factory)) {
        add(key(fileOf(factory), factory.name.getText(), action), node);
      }
    } else if (ts.isObjectLiteralExpression(init)) {
      add(key(fileOf(binding), binding.name.getText(), action), node);
    }
  }

  function called(expr, node, seen = new Set()) {
    if (!expr || seen.has(expr)) return;
    seen.add(expr);
    if (ts.isConditionalExpression(expr)) {
      called(expr.whenTrue, node, seen);
      called(expr.whenFalse, node, seen);
      return;
    }
    if (ts.isElementAccessExpression(expr)) {
      for (const action of expand(expr.argumentExpression)) {
        if (/^[A-Za-z_$][\w$]*$/.test(action)) receiver(expr.expression, action, node);
      }
      return;
    }
    if (!ts.isPropertyAccessExpression(expr) && !ts.isIdentifier(expr)) return;
    if (ts.isPropertyAccessExpression(expr)) {
      // Shared panels are matched against the actual :api binding separately.
      if (expr.expression.getText() === 'props.api') {
        const props = symbolDeclaration(expr.expression.expression);
        const init = props && ts.isVariableDeclaration(props) && props.initializer;
        if (init && ts.isCallExpression(init) && init.expression.getText() === 'defineProps' && init.typeArguments?.length) {
          const type = checker.getTypeAtLocation(init.typeArguments[0]);
          const api = checker.getPropertyOfType(type, 'api');
          const method = api && checker.getPropertyOfType(checker.getTypeOfSymbolAtLocation(api, props), expr.name.text);
          if (method?.valueDeclaration) add(key(fileOf(method.valueDeclaration), '', expr.name.text), node);
        }
        return;
      }
      receiver(expr.expression, expr.name.text, node);
    }
    const target = symbolDeclaration(expr);
    if (!target) return;
    const file = fileOf(target);
    if (ts.isFunctionDeclaration(target) && target.name) {
      add(key(file, '', target.name.text), node);
    } else if (ts.isVariableDeclaration(target) && target.initializer) {
      if (ts.isArrowFunction(target.initializer) || ts.isFunctionExpression(target.initializer)) {
        add(key(file, '', target.name.getText()), node);
      } else {
        called(target.initializer, node, seen);
      }
    } else if (ts.isMethodSignature(target) || ts.isPropertySignature(target)) {
      // Factory clients are returned under a typed interface in their own file.
      add(key(file, '', target.name.getText()), node);
    } else if (ts.isMethodDeclaration(target) || ts.isPropertyAssignment(target)) {
      const method = caller(target.name);
      if (method.action) add(key(file, method.owner, method.action), node);
      if (ts.isPropertyAssignment(target)) called(target.initializer, node, seen);
    }
  }

  for (const { ast } of sources) walk(ast, node => {
    if (ts.isCallExpression(node)) {
      called(node.expression, node);
      if (node.arguments.length && (ts.isIdentifier(node.expression) || ts.isPropertyAccessExpression(node.expression))) {
        for (const index of invokedArgumentIndexes(node)) called(node.arguments[index], node);
      }
    }
    if (ts.isReturnStatement(node) && node.expression && ts.isObjectLiteralExpression(node.expression)) {
      const setup = node.parent.parent;
      if (!ts.isArrowFunction(setup) || !ts.isCallExpression(setup.parent) ||
          setup.parent.expression.getText() !== 'defineStore' || !ts.isVariableDeclaration(setup.parent.parent)) return;
      const owner = setup.parent.parent.name.getText();
      for (const property of node.expression.properties) {
        if (ts.isShorthandPropertyAssignment(property)) {
          const action = property.name.text;
          add(key(fileOf(property), '', action), property, { owner, action });
        }
      }
    }
  });

  return (origin, client) => {
    const found = new Map();
    const seen = new Set();
    function follow(target) {
      if (seen.has(target)) return;
      seen.add(target);
      for (const { file, line, parent, exported } of edges.get(target) ?? []) {
        if (file !== origin) {
          // A file can export unrelated workflows (e.g. start vs callback).
          // Only follow parents importing the workflow that contains the call.
          const evidence = found.get(file) ?? { line, bindings: new Set() };
          if (exported) evidence.bindings?.add(exported);
          else evidence.bindings = undefined;
          found.set(file, evidence);
        } else if (parent) {
          follow(parent);
        }
      }
    }
    follow(key(origin, client.owner, client.action));
    return found;
  };
}

export function routedConsumers({ sources, frontend, root, sourcePath, expand }) {
  const byFile = new Map(sources.map(source => [source.file, source]));
  const routeSources = sources.filter(({ file }) => [
    'apps/frontend/src/app/router/index.ts',
    'apps/frontend/src/modules/education/routes.ts',
  ].includes(sourcePath(file)));

  function importedFile(from, specifier) {
    const target = specifier.startsWith('@/') ? resolve(frontend, specifier.slice(2))
      : specifier.startsWith('.') ? resolve(dirname(from), specifier) : '';
    return [target, target + '.ts', target && join(target, 'index.ts')].find(file => byFile.has(file));
  }

  const vueRoutes = new Map();
  for (const { file, ast } of routeSources) {
    // Shells such as PublicLayout use a static default import. Their actions are
    // reachable from the layout route even when no child imports them directly.
    const staticViews = new Map();
    for (const statement of ast.statements) {
      if (!ts.isImportDeclaration(statement) || !ts.isStringLiteral(statement.moduleSpecifier)) continue;
      const clause = statement.importClause;
      if (clause?.name && !clause.isTypeOnly) staticViews.set(clause.name.text, statement.moduleSpecifier.text);
    }
    walk(ast, node => {
      if (!ts.isObjectLiteralExpression(node)) return;
      const component = property(node, 'component');
      if (!component) return;
      const value = ts.isIdentifier(component) ? declaration(component, component.text) : component;
      const specifier = ts.isIdentifier(component) && !value
        ? staticViews.get(component.text)
        : /import\(['"]([^'"]+)['"]\)/.exec(value?.getText() ?? '')?.[1];
      const route = property(node, 'name') ?? property(node, 'path');
      const imported = specifier && importedFile(file, specifier);
      if (!imported || !route) return;
      const routes = vueRoutes.get(imported) ?? new Set();
      for (const name of expand(route)) {
        if (!name.includes('{}')) routes.add(name);
      }
      vueRoutes.set(imported, routes);
    });
  }

  const parents = new Map();
  const importsByFile = new Map();
  for (const { file, ast } of sources) {
    const namedImports = new Map();
    importsByFile.set(file, namedImports);
    walk(ast, node => {
      if (!ts.isImportDeclaration(node) || !ts.isStringLiteral(node.moduleSpecifier)) return;
      const imported = importedFile(file, node.moduleSpecifier.text);
      if (!imported) return;
      const clause = node.importClause;
      if (clause?.isTypeOnly || (!clause?.name && clause?.namedBindings && ts.isNamedImports(clause.namedBindings)
          && clause.namedBindings.elements.every(binding => binding.isTypeOnly))) return;
      const consumers = parents.get(imported) ?? [];
      consumers.push(file);
      parents.set(imported, consumers);
      if (clause?.name && !clause.isTypeOnly) namedImports.set(clause.name.text, { imported, name: 'default' });
      const bindings = node.importClause?.namedBindings;
      if (node.importClause?.isTypeOnly || !bindings || !ts.isNamedImports(bindings)) return;
      for (const binding of bindings.elements) {
        if (!binding.isTypeOnly) namedImports.set(binding.name.text, {
          imported, name: binding.propertyName?.text ?? binding.name.text,
        });
      }
    });
  }

  // A component mounted next to RouterView has an application consumer, but
  // does not belong to a particular route. Verify both creation and template use.
  const appComponents = new Map();
  const main = join(frontend, 'main.ts');
  walk(byFile.get(main).ast, node => {
    if (!ts.isCallExpression(node) || node.expression.getText() !== 'createApp' || !node.arguments.length) return;
    const app = importsByFile.get(main).get(node.arguments[0].getText())?.imported;
    if (!app) return;
    for (const name of byFile.get(app).components) {
      const file = importsByFile.get(app).get(name)?.imported;
      if (file) appComponents.set(file, sourcePath(app));
    }
  });

  // A shared panel can receive different clients via :api. Attribute the actual
  // props.api.method() calls to each binding's owner, never to every parent route.
  const injectedCalls = new Map();
  for (const { file, contents } of sources) {
    if (!file.endsWith('.vue') || !contents.includes(':api=')) continue;
    for (const match of contents.matchAll(/<(\w+)\b[^>]*\s:api="(\w+)"/g)) {
      const imports = importsByFile.get(file);
      const panel = byFile.get(imports.get(match[1])?.imported);
      // Clients can also be instantiated in the route's own session scope.
      const binding = imports.get(match[2]) ?? { imported: file, name: match[2] };
      if (!panel || !byFile.get(binding.imported)?.ast.statements.length) continue;
      const initializer = declaration(byFile.get(binding.imported).ast.statements[0], binding.name);
      if (!initializer) continue;
      // Follow the factory import in the scope that created this client.
      // A standalone session can create the same client when no parent provided it.
      const creation = ts.isBinaryExpression(initializer) &&
        initializer.operatorToken.kind === ts.SyntaxKind.QuestionQuestionToken ? initializer.right : initializer;
      const factory = ts.isCallExpression(creation)
        ? importsByFile.get(binding.imported).get(creation.expression.getText()) : null;
      const owner = factory ? factory.imported + '#' : binding.imported + '#' + binding.name;
      walk(panel.ast, node => {
        if (!ts.isCallExpression(node) || !ts.isPropertyAccessExpression(node.expression) ||
          node.expression.expression.getText() !== 'props.api') return;
        const key = owner + '.' + node.expression.name.text;
        const calls = injectedCalls.get(key) ?? new Map();
        calls.set(file, contents.slice(0, match.index).split('\n').length);
        injectedCalls.set(key, calls);
      });
    }
  }

  function routesFor(file, seen = new Set(), bindings) {
    if (seen.has(file)) return [];
    seen.add(file);
    if (vueRoutes.has(file)) return [...vueRoutes.get(file)];
    return (parents.get(file) ?? []).flatMap(parent => {
      if (bindings && ![...importsByFile.get(parent).values()].some(ref =>
        ref.imported === file && bindings.has(ref.name))) return [];
      return routesFor(parent, seen);
    });
  }

  const boundCalls = indexConsumers(sources, importedFile, expand);
  const usageCache = new Map();
  function consumers(client) {
    const key = JSON.stringify(client);
    if (usageCache.has(key)) return usageCache.get(key);
    const result = new Map();
    const bindings = new Map();
    const origin = join(root, client.file);
    if (vueRoutes.has(origin) || origin.endsWith('.vue')) result.set(origin, client.line);
    if (client.action && /^[A-Za-z_$][\w$]*$/.test(client.action)) {
      const injection = origin + '#' + (client.owner ?? '') + '.' + client.action;
      for (const [file, line] of injectedCalls.get(injection) ?? []) result.set(file, line);
      for (const [file, evidence] of boundCalls(origin, client)) {
        result.set(file, evidence.line);
        bindings.set(file, evidence.bindings);
      }
    }
    if (client.file.endsWith('/commercial/operator/operations.ts') || client.file.endsWith('/admin/workbench/catalog.ts')) {
      result.set(origin, client.line);
    }
    const mapped = [...result].flatMap(([file, line]) => {
      const routes = [...new Set(routesFor(file, new Set(), bindings.get(file)))].sort();
      const appRoot = appComponents.get(file);
      return routes.length || appRoot ? [{ file: sourcePath(file), line, routes, ...(appRoot && { appRoot }) }] : [];
    });
    usageCache.set(key, mapped);
    return mapped;
  }

  return consumers;
}
