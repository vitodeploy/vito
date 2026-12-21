import { defineConfig } from '@playwright/test';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const PORT = 8799;
const baseURL = `http://127.0.0.1:${PORT}`;

if (!existsSync(resolve(ROOT, 'public/hot')) && !existsSync(resolve(ROOT, 'public/build/manifest.json'))) {
  console.error('No frontend assets found. Run `npm run build` (or keep `npm run dev` running) in the repo root first.');
  process.exit(1);
}

export default defineConfig({
  testDir: '.',
  workers: 1,
  fullyParallel: false,
  retries: 0,
  outputDir: 'output/test-results',
  reporter: [['list'], ['html', { outputFolder: 'output/report', open: 'never' }], ['json', { outputFile: 'output/results.json' }]],
  use: {
    baseURL,
    locale: 'en-US',
    timezoneId: 'UTC',
  },
  projects: [
    { name: 'light', use: { colorScheme: 'light' } },
    { name: 'dark', use: { colorScheme: 'dark' } },
  ],
  webServer: {
    command: [
      'rm -f storage/screenshots.sqlite',
      'touch storage/screenshots.sqlite',
      'php artisan migrate --force --seed --seeder=ScreenshotsSeeder',
      `php artisan serve --host=127.0.0.1 --port=${PORT} --no-reload`,
    ].join(' && '),
    cwd: ROOT,
    env: {
      APP_ENV: 'screenshots',
      APP_DEMO: 'true',
      APP_CONFIG_CACHE: 'storage/framework/screenshots-config.php',
      DB_CONNECTION: 'sqlite',
      DB_DATABASE: 'screenshots.sqlite',
      CACHE_DRIVER: 'array',
      SESSION_DRIVER: 'file',
      QUEUE_CONNECTION: 'sync',
      SSH_PUBLIC_KEY_NAME: 'screenshots-ssh-public.key',
      APP_URL: baseURL,
    },
    url: `${baseURL}/login`,
    reuseExistingServer: false,
    timeout: 180_000,
  },
});
