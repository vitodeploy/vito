# Documentation screenshots

Generates the light and dark screenshots under `docs/4.x/images/` from seeded mock data. This package is opt-in: Playwright and sharp
are installed here only, never in the root `package.json`.

## Setup

```bash
npm --prefix scripts/screenshots run setup
```

The capture uses the frontend assets you already have: run `npm run build` in the repo root first (or keep `npm run dev` running).

## Run

```bash
npm --prefix scripts/screenshots run capture                      # every shot, both themes
npm --prefix scripts/screenshots run capture -- --grep servers-list # one shot (or a doc page, e.g. servers/create)
npm --prefix scripts/screenshots run capture -- --project=dark      # one theme
```

Each run:

1. Recreates `storage/screenshots.sqlite` and seeds it with `ScreenshotsSeeder` (`APP_ENV=screenshots`, see `.env.screenshots`).
2. Starts `php artisan serve` on port 8799, captures every shot, then stops the server. Animations and the **DEV** badge on the logo
   are hidden.
3. Writes `docs/4.x/images/<section>/<id>.<light|dark>.webp`, the HTML contact sheet at `output/report/index.html` and the
   machine-readable report at `output/results.json`.

The run pins its own config cache path and database through real environment variables, so your app's database and SSH keys are
never touched, even with a cached config. `storage/` is shared with your app: the run adds `storage/screenshots.sqlite`,
`storage/screenshots-ssh-public.key`, file sessions and server-log files there. Windows is not supported.

## Adding a shot

Add an entry to `shots.ts` under the doc page it belongs to:

| Field      | Purpose                                                                                     |
|------------|---------------------------------------------------------------------------------------------|
| `id`       | File name of the image                                                                      |
| `route`    | Page to open after logging in                                                               |
| `alt`      | Alt text for the embed snippet                                                              |
| `crop`     | `{ selector, padding? }` to crop to an element, or `{ clip: { x, y, width, height } }`        |
| `viewport` | Browser size in CSS pixels (default 1440×900)                                               |
| `scale`    | Device scale factor (default 2)                                                             |
| `steps`    | Interactions before the shot: `{ click }`, `{ hover }`, `{ fill: [selector, value] }`, `{ waitFor }` |
| `themes`   | Limit to `light` or `dark` (default both)                                                   |
| `settle`   | Wait for chart animations (pages with Recharts)                                             |
| `status`   | `draft` until reviewed, then `approved`                                                     |

If a shot needs data the seed does not have, add it to `database/seeders/ScreenshotsSeeder.php`. Keep values fake and fixed:
`example.com` domains, `203.0.113.0/24` IPs, `demo@vitodeploy.com`.

## Review loop (for Claude or a human)

1. Run the capture (or `--grep` the shots you changed).
2. Read `output/results.json`: `warning` annotations flag visible toasts and files over the 300 KB budget; `embed` annotations hold
   the ready-to-paste `<picture>` snippet for each shot.
3. Open every generated image and check it:
    - the crop holds the intended element, without clipping or extra chrome
    - no skeletons, spinners, toasts or empty states
    - nothing real-looking: only the fake domains, IPs and email above, and the dummy `vito@example.com` SSH key
    - light and dark crops match, and text is legible
4. Fix `shots.ts` (crop, steps, viewport, settle) or `ScreenshotsSeeder` (data), then rerun with `--grep`.
5. Set the shot's `status` to `approved`. Only commit approved images.

## Embedding in the docs

Paste the `embed` snippet from the report. Paths are relative to the Markdown file:

```html
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/servers-list.dark.webp" />
  <img src="../images/servers/servers-list.light.webp" alt="The servers list" width="1024" height="489" loading="lazy" />
</picture>
```

Don't add classes or data attributes: GitHub strips them. This markup already works on GitHub (which honours
`prefers-color-scheme`), reads fine in `/plain`, and falls back to the OS theme without JavaScript.

## Contract for the docs site

The docs site is a separate repository. To render these images it must:

1. Allow raw `<picture>`, `<source>` and `<img>` in Markdown, with the attributes `srcset`, `media`, `src`, `alt`, `width`,
   `height` and `loading`.
2. Publish `docs/<version>/images/**` at `/docs/<version>/images/**` and resolve relative `src`/`srcset` against the page URL
   (`/docs/4.x/servers/create` + `../images/` = `/docs/4.x/images/`).
3. Theme: for every `<source media="(prefers-color-scheme: dark)" />` inside a `<picture>`, set `media` to `all` when the site is in
   dark mode and `not all` in light mode, and reapply on every theme toggle, so the site's theme (not only the OS) picks the image.
4. Lightbox: clicking such an `<img>`, or pressing Enter on it, opens an overlay that shows `img.currentSrc` at natural size with
   the `alt` text as caption. Esc, a backdrop click or a close button dismisses it. Make the image focusable from the site's JS
   (`tabindex="0"`, `role="button"`), trap focus while the overlay is open and restore it afterwards.
5. Optional: in `/plain`, rewrite relative image URLs to absolute ones.
