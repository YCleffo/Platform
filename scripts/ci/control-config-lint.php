<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../../apps/control-plane/vendor/autoload.php';

$configDir = __DIR__ . '/../../apps/control-plane/config';
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configDir, FilesystemIterator::SKIP_DOTS));
$parsed = 0;

foreach ($files as $file) {
    if (!str_ends_with($file->getFilename(), '.yaml')) {
        continue;
    }

    Yaml::parseFile($file->getPathname(), Yaml::PARSE_CUSTOM_TAGS);
    $parsed++;
    echo 'YAML OK: ' . $file->getPathname() . PHP_EOL;
}

if ($parsed === 0) {
    fwrite(STDERR, "No YAML files found under {$configDir}.\n");
    exit(1);
}

// Syntax alone accepts dangling $ref values; check all local JSON pointers as well.
foreach (glob(__DIR__ . '/../../contracts/openapi/*.yaml') ?: [] as $file) {
    $document = Yaml::parseFile($file);
    if (!is_array($document) || !isset($document['openapi'], $document['paths'])) {
        throw new RuntimeException('Invalid OpenAPI document: ' . basename($file));
    }
    $pending = [[$document, '', false]];
    while ($pending !== []) {
        [$node, $path, $data] = array_pop($pending);
        $reference = $node['$ref'] ?? null;
        if (is_string($reference) && str_starts_with($reference, '#/')) {
            $target = $document;
            foreach (explode('/', substr($reference, 2)) as $part) {
                $part = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($part));
                if (!is_array($target) || !array_key_exists($part, $target)) {
                    throw new RuntimeException('Broken OpenAPI reference in ' . basename($file) . ': ' . $reference);
                }
                $target = $target[$part];
            }
        }
        foreach ($node as $key => $child) {
            $childPath = $path . '/' . $key;
            if (is_array($child)) {
                // Examples and defaults can contain application data named title or description.
                $pending[] = [$child, $childPath, $data || in_array($key, ['example', 'examples', 'default', 'enum'], true)];
            } elseif (!$data && is_string($child) && in_array($key, ['title', 'summary', 'description'], true)
                && preg_match('~\p{Cyrillic}.*(?: / |\n\n).*\p{Latin}~us', $child) !== 1) {
                throw new RuntimeException('Missing RU/EN text in ' . basename($file) . '#' . $childPath);
            }
        }
    }
    echo 'OpenAPI refs OK: ' . basename($file) . PHP_EOL;
}

$chatRoutesFile = __DIR__ . '/../../apps/backend/config/common/chat-routes.php';
$chatContractFile = __DIR__ . '/../../contracts/openapi/chat.yaml';
$routeSource = file_get_contents($chatRoutesFile);
if (!is_string($routeSource)) {
    throw new RuntimeException('Chat routes are not readable.');
}
preg_match_all("/Route::(get|post|put|patch|delete)\\('([^']+)'/i", $routeSource, $routeMatches, PREG_SET_ORDER);
$routes = [];
foreach ($routeMatches as $match) {
    $routes[strtoupper($match[1]) . ' ' . $match[2]] = true;
}
$chatDocument = Yaml::parseFile($chatContractFile);
if (!is_array($chatDocument) || !isset($chatDocument['paths'])) {
    throw new RuntimeException('Invalid Chat OpenAPI document.');
}
$documented = [];
foreach ($chatDocument['paths'] as $path => $item) {
    foreach (array_keys($item) as $method) {
        $method = strtoupper((string) $method);
        if (in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $documented[$method . ' ' . $path] = $item[strtolower($method)];
        }
    }
}
$missingRoutes = array_diff_key($documented, $routes);
$undocumentedRoutes = array_diff_key($routes, $documented);
if ($missingRoutes !== [] || $undocumentedRoutes !== []) {
    throw new RuntimeException(
        'Chat routes and OpenAPI paths diverged. Missing routes: '
        . implode(', ', array_keys($missingRoutes))
        . '. Undocumented routes: ' . implode(', ', array_keys($undocumentedRoutes)) . '.',
    );
}
$expectedQuery = [
    'GET /api/chat/organizations' => ['roomId'],
    'GET /api/chat/contacts' => ['q', 'contextType', 'contextId', 'limit', 'offset'],
    'GET /api/chat/search' => ['q', 'roomId', 'contextType', 'contextId', 'limit', 'offset'],
    'GET /api/chat/rooms' => ['offset', 'limit', 'tab', 'q', 'contextType', 'contextId'],
    'GET /api/chat/rooms/{id}' => ['contextType', 'contextId'],
    'GET /api/chat/calls' => ['contextType', 'contextId'],
    'GET /api/chat/calls/{id}' => ['contextType', 'contextId'],
    'GET /api/chat/rooms/{id}/messages' => [
        'offset', 'limit', 'beforeSeq', 'afterSeq', 'aroundMessageId', 'contextType', 'contextId',
    ],
    'DELETE /api/chat/rooms/{id}/messages/{messageId}' => ['mode'],
];
foreach ($expectedQuery as $operation => $expected) {
    $parameters = [];
    foreach ($documented[$operation]['parameters'] ?? [] as $parameter) {
        if (isset($parameter['$ref']) && str_starts_with((string) $parameter['$ref'], '#/components/parameters/')) {
            $name = substr((string) $parameter['$ref'], strlen('#/components/parameters/'));
            $parameter = $chatDocument['components']['parameters'][$name] ?? [];
        }
        if (($parameter['in'] ?? '') === 'query') {
            $parameters[] = (string) ($parameter['name'] ?? '');
        }
    }
    sort($parameters);
    sort($expected);
    if ($parameters !== $expected) {
        throw new RuntimeException(
            'Chat OpenAPI query parameters diverged for ' . $operation . ': documented ['
            . implode(', ', $parameters) . '], expected [' . implode(', ', $expected) . '].',
        );
    }
}
echo 'Chat OpenAPI and route contract OK: ' . count($documented) . ' operations.' . PHP_EOL;
