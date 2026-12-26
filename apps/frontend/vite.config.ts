import { readFileSync } from 'node:fs';
import http from 'node:http';
import { fileURLToPath, URL } from 'node:url';
import { defineConfig, loadEnv, type ProxyOptions } from 'vite';
import vue from '@vitejs/plugin-vue';

// DevTools Kit 7 reads its timeline while Pinia is imported, before Vue can mount.
// Scope access to the kit itself. The app must still see the browser's actual policy.
const devtoolsStorage = `
  const localStorage = {
    getItem(key) {
      try { return globalThis.localStorage?.getItem(key) ?? null; }
      catch (error) {
        if (error?.name !== 'SecurityError') throw error;
        return null;
      }
    },
    setItem(key, value) {
      try { globalThis.localStorage?.setItem(key, value); }
      catch (error) {
        if (error?.name !== 'SecurityError' && error?.name !== 'QuotaExceededError') throw error;
      }
    },
  };
`;

export default defineConfig(({ mode, command }) => {
  const env = loadEnv(mode, process.cwd(), '');
  const platformRoot = fileURLToPath(new URL('../../', import.meta.url));
  const ports = loadEnv(mode, platformRoot, [
    'BACKEND_PORT',
    'CONTROL_PORT',
    'LIVEKIT_SIGNAL_PORT',
  ]);
  const coreTarget =
    env.VITE_CORE_PROXY_TARGET || `http://127.0.0.1:${ports.BACKEND_PORT || '8080'}`;
  const commercialTarget =
    env.VITE_COMMERCIAL_PROXY_TARGET || `http://127.0.0.1:${ports.CONTROL_PORT || '8090'}`;
  const httpsKey = process.env.VITE_HTTPS_KEY;
  const httpsCert = process.env.VITE_HTTPS_CERT;
  const allowedHosts = (process.env.VITE_ALLOWED_HOSTS || 'e2e.platform.test')
    .split(',')
    .map((host) => host.trim())
    .filter(Boolean);
  const proxyAgent = new http.Agent({ keepAlive: false });
  const configureProxy: NonNullable<ProxyOptions['configure']> = (proxy): void => {
    proxy.on('error', (_error, _request, response) => {
      const res = response as {
        headersSent?: boolean;
        writableEnded?: boolean;
        writeHead?: (status: number, headers: Record<string, string>) => void;
        end?: (body?: string) => void;
      };
      if (
        res.writeHead !== undefined &&
        res.end !== undefined &&
        res.headersSent !== true &&
        res.writableEnded !== true
      ) {
        res.writeHead(502, { 'Content-Type': 'application/json' });
        res.end(
          JSON.stringify({
            error: { code: 'proxy_unavailable', message: 'Proxy connection failed.' },
          }),
        );
      }
    });
  };
  const coreProxy: ProxyOptions = {
    target: coreTarget,
    changeOrigin: true,
    agent: proxyAgent,
    configure: configureProxy,
  };

  return {
    plugins: [vue()],
    optimizeDeps: {
      esbuildOptions: {
        plugins: [
          {
            name: 'vue-devtools-storage',
            setup(build) {
              const filter = /[\\/]@vue[\\/]devtools-kit[\\/]dist[\\/]index\.js$/;
              build.onLoad({ filter }, ({ path }) => ({
                contents: devtoolsStorage + readFileSync(path, 'utf8'),
              }));
            },
          },
        ],
      },
    },
    build: {
      rollupOptions: {
        output: {
          onlyExplicitManualChunks: true,
          manualChunks(id) {
            if (id.includes('/node_modules/@livekit/protocol/')) return 'livekit-protocol';
            if (id.includes('/node_modules/livekit-client/src/')) return 'livekit-client';
            if (/\/node_modules\/(?:@intlify\/|@vue\/|pinia\/|vue(?:-i18n|-router)?\/)/.test(id))
              return 'framework';
            if (/\/src\/shared\/i18n\/(?:messages\/|operator\.ts$|workbench\.ts$)/.test(id))
              return 'locale-messages';
          },
        },
      },
    },
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
        // The prebundled SDK is a single module. Use its pinned sources to split the lazy call graph.
        ...(command === 'build' && {
          'livekit-client': fileURLToPath(
            new URL('./node_modules/livekit-client/src/index.ts', import.meta.url),
          ),
        }),
      },
    },
    server: {
      port: 5173,
      allowedHosts,
      https:
        httpsKey && httpsCert
          ? {
              key: readFileSync(httpsKey),
              cert: readFileSync(httpsCert),
              // The development proxy consumes HTTP/1 streams. Avoid stalled HTTP/2
              // requests on the TLS frontend while keeping certificate checks intact.
              ALPNCallback: ({ protocols }: { protocols: string[] }) =>
                protocols.includes('http/1.1') ? 'http/1.1' : undefined,
            }
          : undefined,
      proxy: {
        '/ws': {
          target: env.VITE_REALTIME_PROXY_TARGET || coreTarget.replace(/^http/, 'ws'),
          ws: true,
          changeOrigin: true,
        },
        '/api/control': {
          target: commercialTarget,
          changeOrigin: true,
          agent: proxyAgent,
          configure: configureProxy,
        },
        '/api': { ...coreProxy },
        '^/livekit/rtc(?:/|\\?|$)': {
          target:
            env.VITE_LIVEKIT_PROXY_TARGET ||
            `http://127.0.0.1:${ports.LIVEKIT_SIGNAL_PORT || '7880'}`,
          ws: true,
          changeOrigin: true,
          rewrite: (path) => path.slice('/livekit'.length),
          configure: configureProxy,
        },
        '^/health/(live|ready|storage)(\\?|$)': { ...coreProxy },
      },
    },
  };
});
