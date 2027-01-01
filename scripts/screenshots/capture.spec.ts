import { expect, test, type Page } from '@playwright/test';
import { mkdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { parseEnv } from 'node:util';
import sharp from 'sharp';
import { ROOT } from './playwright.config';
import { pages, type Shot, type Step, type Theme } from './shots';

const SCREENSHOTS_NOW = parseEnv(readFileSync(resolve(ROOT, '.env.screenshots'), 'utf8')).SCREENSHOTS_NOW as string;
const SIZE_BUDGET = 300 * 1024;
const NO_MOTION = '*,*::before,*::after{animation:none!important;transition:none!important}';
const NO_DEV_BADGE = '.aspect-square>.bg-yellow-400{display:none!important}';

async function runStep(page: Page, step: Step): Promise<void> {
  if ('click' in step) {
    await page.locator(step.click).click();
  } else if ('hover' in step) {
    await page.locator(step.hover).hover();
  } else if ('fill' in step) {
    await page.locator(step.fill[0]).fill(step.fill[1]);
  } else {
    await page.locator(step.waitFor).first().waitFor();
  }
}

async function clipFor(page: Page, shot: Shot, viewport: { width: number; height: number }) {
  if ('clip' in shot.crop) {
    return shot.crop.clip;
  }

  const padding = shot.crop.padding ?? 0;
  let box = await page.locator(shot.crop.selector).first().boundingBox();
  if (box && box.y + box.height + padding > viewport.height) {
    viewport = { width: viewport.width, height: Math.ceil(box.y + box.height + padding) };
    await page.setViewportSize(viewport);
    box = await page.locator(shot.crop.selector).first().boundingBox();
  }
  if (!box) {
    throw new Error(`Crop selector "${shot.crop.selector}" is not visible`);
  }

  const x = Math.max(0, box.x - padding);
  const y = Math.max(0, box.y - padding);

  return {
    x,
    y,
    width: Math.min(viewport.width, box.x + box.width + padding) - x,
    height: Math.min(viewport.height, box.y + box.height + padding) - y,
  };
}

for (const docPage of pages) {
  for (const shot of docPage.shots) {
    const viewport = shot.viewport ?? { width: 1440, height: 900 };
    const scale = shot.scale ?? 2;

    test.describe(`${docPage.doc} › ${shot.id}`, () => {
      test.use({ viewport, deviceScaleFactor: scale });

      test('capture', async ({ page }, testInfo) => {
        const theme = testInfo.project.name as Theme;
        test.skip(!(shot.themes ?? ['light', 'dark']).includes(theme), `${shot.id} has no ${theme} variant`);

        await page.clock.setFixedTime(new Date(SCREENSHOTS_NOW.replace(' ', 'T') + 'Z'));
        await page.routeWebSocket(/\/ws\/events/, (ws) => {
          ws.send(JSON.stringify({ type: 'connected', project_id: 1 }));
        });
        await page.addInitScript(
          ([appearance, css]) => {
            localStorage.setItem('appearance', appearance);
            document.addEventListener('DOMContentLoaded', () => {
              const style = document.createElement('style');
              style.textContent = css;
              document.head.appendChild(style);
            });
          },
          [theme, NO_MOTION + NO_DEV_BADGE],
        );

        for (const mock of shot.mocks ?? []) {
          await page.route(mock.url, (route) => route.fulfill({ json: mock.json }));
        }

        await page.goto('/login');
        await page.locator('#email').fill('demo@vitodeploy.com');
        await page.locator('#password').fill('password');
        await page.locator('button[type=submit]').click();
        await page.waitForURL((url) => url.pathname !== '/login');

        await page.goto(shot.route, { waitUntil: 'networkidle' });
        await page.evaluate(() => document.fonts.ready);

        for (const step of shot.steps ?? []) {
          await runStep(page, step);
        }

        await expect(page.locator('[data-slot="skeleton"], .animate-spin')).toHaveCount(0);

        if (shot.settle) {
          await page.locator('.recharts-area-curve').first().waitFor();
          await page.waitForTimeout(2000);
        }

        if (await page.locator('[data-sonner-toast]').first().isVisible()) {
          testInfo.annotations.push({ type: 'warning', description: 'A toast is visible in the shot' });
        }

        const clip = await clipFor(page, shot, viewport);
        const png = await page.screenshot({ clip, animations: 'disabled', caret: 'hide', type: 'png' });

        const section = docPage.doc.split('/')[0];
        const path = resolve(ROOT, `docs/4.x/images/${section}/${shot.id}.${theme}.webp`);
        mkdirSync(dirname(path), { recursive: true });
        await sharp(png).webp({ quality: 90, effort: 6 }).toFile(path);

        if (statSync(path).size > SIZE_BUDGET) {
          testInfo.annotations.push({ type: 'warning', description: `${statSync(path).size} bytes exceeds the 300 KB budget` });
        }

        await testInfo.attach(theme, { path, contentType: 'image/webp' });

        if (theme === 'light') {
          const base = `${'../'.repeat(docPage.doc.split('/').length - 1)}images/${section}/${shot.id}`;
          testInfo.annotations.push({
            type: 'embed',
            description: [
              '<picture>',
              `  <source media="(prefers-color-scheme: dark)" srcset="${base}.dark.webp" />`,
              `  <img src="${base}.light.webp" alt="${shot.alt}" width="${Math.round(clip.width)}" height="${Math.round(clip.height)}" loading="lazy" />`,
              '</picture>',
            ].join('\n'),
          });
        }
      });
    });
  }
}
