import { readdirSync, readFileSync } from 'node:fs';
import http from 'node:http';
import { fileURLToPath, URL } from 'node:url';
import { defineConfig, loadEnv, type Plugin, type ProxyOptions } from 'vite';
import vue from '@vitejs/plugin-vue';

const licenseFile = 'licenses/dependencies.json';

const bundledLicenses: Plugin = {
  name: 'platform-bundled-licenses',
  apply: 'build',
  generateBundle: {
    order: 'post',
    handler(_, bundle) {
      const asset = bundle[licenseFile];
      if (asset?.type !== 'asset' || typeof asset.source !== 'string')
        this.error('Vite did not emit the dependency licenses');
      const entries: { name: string; version: string; identifier?: string; text?: string }[] =
        JSON.parse(asset.source);
      // These npm archives declare a license but omit its text.
      const supplements = new Map([
        ['@vue/devtools-api@6.6.4', 'vue-devtools-api-6.6.4.txt'],
        ['@bufbuild/protobuf@1.10.1', 'bufbuild-protobuf-1.10.1.txt'],
      ]);
      for (const entry of entries) {
        const key = `${entry.name}@${entry.version}`;
        const file = supplements.get(key);
        if (file && !entry.text)
          entry.text = readFileSync(new URL(`./licenses/${file}`, import.meta.url), 'utf8').trim();
        if (!entry.identifier || !entry.text?.trim()) this.error(`Missing license for ${key}`);
      }
      asset.source = JSON.stringify(entries, null, 2);

      // PDF.js ships separate terms alongside its character maps, fonts and decoder assets.
      const pdfNotices = ['cmaps', 'standard_fonts', 'wasm'].flatMap((folder) => {
        const directory = new URL(`./node_modules/pdfjs-dist/${folder}/`, import.meta.url);
        const files = readdirSync(directory).filter((file) => file.startsWith('LICENSE')).sort();
        if (!files.length) this.error(`Missing PDF.js notices for ${folder}`);
        return files.map((file) => {
          const text = readFileSync(new URL(file, directory), 'utf8');
          if (!text.trim()) this.error(`Empty PDF.js notice: ${folder}/${file}`);
          return `pdfjs-dist/${folder}/${file}\n\n${text}`;
        });
      });
      this.emitFile({
        type: 'asset',
        fileName: 'licenses/pdfjs-dist.txt',
        source: pdfNotices.join('\n\n'),
      });
    },
  },
};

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
    plugins: [vue(), bundledLicenses],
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
      license: { fileName: licenseFile },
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
