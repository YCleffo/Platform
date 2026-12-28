import assert from 'node:assert/strict';
import { test } from 'node:test';
import { redactBrowserFailure } from './e2e-support.mjs';

test('browser diagnostics hide WebSocket tickets without losing the failed route or status', () => {
  const error = "WebSocket connection to 'wss://platform.test/ws?ticket=fixture-1%3D' failed: 502";
  assert.equal(
    redactBrowserFailure(error, ''),
    "WebSocket connection to 'wss://platform.test/ws?ticket=[redacted]' failed: 502",
  );
});

test('browser diagnostics hide repeated credentials and preserve unrelated query values', () => {
  assert.equal(
    redactBrowserFailure(
      'failed p$ss /verify?lang=en&TOKEN=fixture-2&mode=email#token=fixture-3 /ws?ticket=fixture-4 p$ss',
      'p$ss',
    ),
    'failed [redacted] /verify?lang=en&TOKEN=[redacted]&mode=email#token=[redacted] /ws?ticket=[redacted] [redacted]',
  );
  assert.equal(redactBrowserFailure('HTTP 403 /api/control/me', ''), 'HTTP 403 /api/control/me');
});
