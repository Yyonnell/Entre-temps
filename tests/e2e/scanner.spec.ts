import { expect, test, type Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { artisan, carnetPage } from './support';

/** Lecteur de QR intégré (décision 0059) : caméra simulée, refus, mauvais QR, jeton jamais dans l'adresse. */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');
const svgOf = (text: string) => artisan('tinker', `--execute=echo app(App\\Services\\QrCode::class)->svg('${text}');`).replace(/^[\s\S]*?(?=<svg)/, '');

/** Caméra factice : montre le QR courant, comme un téléphone qui le vise. */
async function fakeCamera(page: Page, svg: string) {
  await page.addInitScript((first) => {
    const w = window as unknown as { showQr: (svg: string) => void; cameraTracks: MediaStreamTrack[] };
    const canvas = document.createElement('canvas');
    canvas.width = 640;
    canvas.height = 480;
    const image = new Image();
    w.showQr = (s) => (image.src = `data:image/svg+xml;base64,${btoa(unescape(encodeURIComponent(s)))}`);
    w.showQr(first);
    w.cameraTracks = [];
    const draw = () => {
      const c = canvas.getContext('2d')!;
      c.fillStyle = '#ddd';
      c.fillRect(0, 0, 640, 480);
      if (image.complete && image.naturalWidth) c.drawImage(image, 140, 60, 360, 360);
    };
    Object.defineProperty(navigator, 'mediaDevices', {
      value: {
        getUserMedia: async () => {
          window.setInterval(draw, 60);
          draw();
          const stream = canvas.captureStream(15);
          w.cameraTracks.push(...stream.getTracks());
          return stream;
        },
      },
    });
  }, svg);
}

test('rejoindre une dégustation avec la caméra : mauvais QR signalé, bon QR suivi, caméra arrêtée', async ({ browser, baseURL, browserName }, testInfo) => {
  test.skip(browserName === 'webkit', 'flux vidéo simulé non disponible dans ce WebKit ; à vérifier sur un vrai iPhone');
  const token = randomBytes(32).toString('base64url');
  const title = `Caméra ${testInfo.project.name} ${Date.now() % 100000}`;
  const email = `camera-${testInfo.project.name}@exemple.invalid`;
  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'classique', 'status' => 'en_cours']);` +
      ` $b = App\\Models\\Bottle::where('name', 'Kumo Harmony')->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => 1]);` +
      ` $e->links()->create(['token_hash' => App\\Services\\CardAccess::hash('${token}')]);` +
      ` $g = App\\Models\\Guest::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'email' => '${email}', 'first_name' => 'Camille']);` +
      ` $g->credential()->create(['password' => Illuminate\\Support\\Facades\\Hash::make('secret-de-test-e2e')]);`,
  );
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await fakeCamera(page, svgOf('https://ailleurs.invalid/#degustation=' + token));
  await page.goto(path(artisan('card:link', `E2E caméra ${testInfo.project.name}`)));
  await page.getByTestId('bandeau-compte').getByRole('button', { name: 'Me connecter' }).click();
  await page.getByLabel('Ton adresse e-mail').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill('secret-de-test-e2e');
  await page.locator('.carnet').getByRole('button', { name: 'Me connecter' }).click();
  await expect(page.locator('.carnet-who')).toContainText('Bonjour Camille');

  // Accueil du carnet sans doublon : le scan est dans « Mes dégustations organisées » (décision 0066).
  await expect(page.getByRole('button', { name: 'Rejoindre une dégustation' })).toHaveCount(0);
  await page.locator('.carnet').getByRole('button', { name: /^Mes dégustations organisées/ }).click();
  await page.getByRole('button', { name: 'Rejoindre une dégustation' }).click();
  const scanner = page.getByRole('dialog', { name: 'Rejoindre une dégustation' });
  await expect(scanner.getByRole('status')).toHaveText('Ce QR code n’est pas celui d’une dégustation.');
  await page.screenshot({ path: `storage/e2e-results/scanner-${testInfo.project.name}.png` });
  await page.evaluate((s) => (window as unknown as { showQr: (s: string) => void }).showQr(s), svgOf(`${baseURL}/#degustation=${token}`));
  await expect(scanner).toHaveCount(0);
  await expect(page.getByTestId('evenement').getByRole('heading', { name: title })).toBeVisible();
  expect(page.url()).not.toContain(token);
  expect(await page.evaluate(() => (window as unknown as { cameraTracks: MediaStreamTrack[] }).cameraTracks.every((t) => t.readyState === 'ended'))).toBe(true);

  await carnetPage(page, 'Mes dégustations organisées');
  await expect(page.getByTestId('degustations-organisees')).toContainText(title);
  await context.close();
  // Fin de la dégustation : ses références redeviennent proposées aux autres essais de « Me conseiller ».
  artisan('tinker', `--execute=App\\Models\\TastingEvent::where('title', '${title}')->update(['status' => 'terminee']);`);
});

test('caméra refusée ou absente : explication et autre solution, sans blocage', async ({ page }) => {
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: { getUserMedia: () => Promise.reject(new DOMException('', 'NotAllowedError')) } });
  });
  await page.goto(path(artisan('card:link', `E2E caméra refusée ${test.info().project.name}`)));
  await page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'Mon carnet' }).click();
  await page.locator('.carnet').getByRole('button', { name: /^Mes dégustations organisées/ }).click();
  await page.getByRole('button', { name: 'Rejoindre une dégustation' }).click();
  const scanner = page.getByRole('dialog');
  await expect(scanner.getByRole('alert')).toContainText('La caméra n’est pas autorisée.');
  await expect(scanner.getByRole('alert')).toContainText('appareil photo de ton téléphone');
  await expect(scanner.getByRole('button', { name: 'Réessayer' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(scanner).toHaveCount(0);

  await page.evaluate(() => Object.defineProperty(navigator, 'mediaDevices', { value: undefined }));
  await page.getByRole('button', { name: 'Rejoindre une dégustation' }).click();
  await expect(scanner.getByRole('alert')).toContainText('La caméra n’est pas disponible ici.');
});

for (const cas of ['lecteur non chargé', 'fermeture'] as const) {
  test(`caméra accordée trop tard (${cas}) : éteinte aussitôt`, async ({ page }) => {
    await page.addInitScript(() => {
      const w = window as unknown as { grant: () => void; stopped: number };
      w.stopped = 0;
      const stream = { getTracks: () => [{ stop: () => w.stopped++ }] };
      Object.defineProperty(navigator, 'mediaDevices', { value: { getUserMedia: () => new Promise((ok) => (w.grant = () => ok(stream))) } });
    });
    if (cas === 'lecteur non chargé') await page.route(/jsqr/i, (r) => r.abort());
    await page.goto(path(artisan('card:link', `E2E caméra tardive ${test.info().project.name}`)));
    await page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'Mon carnet' }).click();
    await page.locator('.carnet').getByRole('button', { name: /^Mes dégustations organisées/ }).click();
    await page.getByRole('button', { name: 'Rejoindre une dégustation' }).click();
    const scanner = page.getByRole('dialog');
    if (cas === 'fermeture') {
      await expect(scanner).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(scanner).toHaveCount(0);
    } else {
      await expect(scanner.getByRole('alert')).toContainText('La caméra ne répond pas');
    }
    expect(await page.evaluate(() => (window as unknown as { stopped: number }).stopped)).toBe(0);
    await page.evaluate(() => (window as unknown as { grant: () => void }).grant());
    await expect.poll(() => page.evaluate(() => (window as unknown as { stopped: number }).stopped)).toBeGreaterThan(0);
  });
}
