import { expect, test, type Page } from '@playwright/test';
import { artisan } from './support';

/** Barre fixe des invités, propositions discrètes et installation de la carte (décision 0057). */
const cardUrl = (name: string) => artisan('card:link', `E2E ${name} ${test.info().project.name}`).replace(/^https?:\/\/[^/]+/, '');
const bar = (page: Page) => page.getByRole('navigation', { name: 'Rubriques' });
const noOverflow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

test('barre des invités : quatre entrées, recherche et position conservées, retour du navigateur', async ({ page, isMobile }) => {
  await page.goto(cardUrl('barre'));
  await expect(page.locator('article.bottle')).toHaveCount(8);
  await expect(bar(page).getByRole('button')).toHaveText(['La carte', 'Comparer', 'Me conseiller', 'Mon carnet']);
  if (isMobile) {
    const box = (await bar(page).boundingBox())!;
    expect(Math.round(box.y + box.height)).toBe(await page.evaluate(() => window.innerHeight));
  }
  await noOverflow(page);
  await page.screenshot({ path: `storage/e2e-results/invite-accueil-${test.info().project.name}.png` });

  // Recherche retrouvée après un passage par une autre rubrique, page ouverte en haut (demande du 02.01).
  await page.getByLabel('Type d’alcool').selectOption({ index: 1 });
  const shown = await page.locator('article.bottle').count();
  await page.getByLabel('Type d’alcool').selectOption('');
  await page.getByRole('searchbox', { name: 'Rechercher' }).fill('e');
  await page.evaluate(() => window.scrollTo(0, 300));
  await expect(page.locator('.card-top')).toBeInViewport();
  await bar(page).getByRole('button', { name: 'Me conseiller' }).click();
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
  await bar(page).getByRole('button', { name: 'La carte' }).click();
  await expect(page.getByRole('searchbox', { name: 'Rechercher' })).toHaveValue('e');
  expect(await page.evaluate(() => window.scrollY)).toBe(0);
  expect(shown).toBeGreaterThan(0);

  // Comparer est un mode de la carte ; la sélection se pose au-dessus de la barre.
  await bar(page).getByRole('button', { name: 'Comparer' }).click();
  await expect(bar(page).getByRole('button', { name: 'Comparer' })).toHaveAttribute('aria-current', 'page');
  const tray = page.getByRole('region', { name: 'Sélection à comparer' });
  await expect(tray).toBeVisible();
  if (isMobile) {
    const [t, b] = [(await tray.boundingBox())!, (await bar(page).boundingBox())!];
    expect(t.y + t.height).toBeLessThanOrEqual(b.y + 1);
  }
  await page.screenshot({ path: `storage/e2e-results/invite-comparer-${test.info().project.name}.png` });
  await bar(page).getByRole('button', { name: 'La carte' }).click();
  await expect(tray).toHaveCount(0);

  // Page du carnet, puis retour du navigateur : accueil du carnet, sans quitter la carte.
  await bar(page).getByRole('button', { name: 'Mon carnet' }).click();
  await page.locator('.carnet').getByRole('button', { name: 'Mes paramètres' }).click();
  await expect(page.getByRole('heading', { name: 'Mes paramètres', level: 1 })).toBeFocused();
  await page.goBack();
  await expect(page.getByRole('heading', { name: 'Mon carnet', level: 1 })).toBeVisible();
});

test('page du carnet, logo, retour au carnet : la page et l’historique restent accordés', async ({ page }) => {
  await page.goto(cardUrl('logo'));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await bar(page).getByRole('button', { name: 'Mon carnet' }).click();
  await page.locator('.carnet').getByRole('button', { name: 'Mes paramètres' }).click();
  await page.getByRole('button', { name: 'L’Entre-Temps — retour à l’accueil' }).click();
  await expect(bar(page).getByRole('button', { name: 'La carte' })).toHaveAttribute('aria-current', 'page');
  expect(await page.evaluate(() => history.state)).toEqual({ carnet: 'reglages' });
  const steps = await page.evaluate(() => history.length);

  // Une fiche ouverte puis fermée entre-temps ne dérègle rien non plus.
  await page.locator('article.bottle').first().getByRole('button').click();
  await page.getByRole('button', { name: 'Fermer la fiche' }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);

  await bar(page).getByRole('button', { name: 'Mon carnet' }).click();
  // Toujours l'accueil personnel, jamais les réglages quittés plus tôt (décision 0066).
  await expect(page.getByRole('heading', { name: 'Mon carnet', level: 1 })).toBeVisible();
  await expect.poll(() => page.evaluate(() => history.state)).toBeNull();
  expect(await page.evaluate(() => history.length)).toBeLessThanOrEqual(steps + 1);
});

test('bandeau compte : facultatif, mène au bon formulaire, fermé une fois pour toutes', async ({ page }) => {
  await page.goto(cardUrl('bandeau'));
  const banner = page.getByTestId('bandeau-compte');
  await banner.getByRole('button', { name: 'Me connecter' }).click();
  await expect(page.getByLabel('Mot de passe', { exact: true })).toBeVisible();
  await bar(page).getByRole('button', { name: 'La carte' }).click();
  await banner.getByRole('button', { name: 'Créer mon compte' }).click();
  await expect(page.getByRole('form', { name: 'Créer mon carnet' })).toBeVisible();
  await bar(page).getByRole('button', { name: 'La carte' }).click();
  await banner.getByRole('button', { name: 'Masquer cette proposition' }).click();
  await expect(banner).toHaveCount(0);
  await page.reload();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await expect(banner).toHaveCount(0);
});

test('évaluation commencée puis fiche fermée : la saisie est retrouvée, « Annuler » l’oublie', async ({ page }) => {
  await page.goto(cardUrl('saisie'));
  const open = () => page.locator('article.bottle').filter({ hasText: 'Kumo' }).getByRole('button').click();
  const zone = page.getByRole('dialog', { name: /Kumo/ });
  const form = page.getByRole('dialog', { name: 'Ma dégustation' });
  await open();
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await form.getByLabel('Commentaire (facultatif)').fill('Fleuri, à finir');
  await form.getByRole('button', { name: /^‹/ }).click();
  await page.getByRole('button', { name: 'Fermer la fiche' }).click();
  await open();
  await expect(form.getByLabel('Commentaire (facultatif)')).toHaveValue('Fleuri, à finir');
  await form.getByRole('button', { name: 'Annuler' }).click();
  await page.getByRole('button', { name: 'Fermer la fiche' }).click();
  await open();
  await expect(zone.getByRole('button', { name: 'J’ai dégusté' })).toBeVisible();
});

test('installer la carte : proposition refermable, bouton du navigateur, aucun jeton ni cache', async ({ page, request }) => {
  await page.goto(cardUrl('installation'));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  const offer = () =>
    page.evaluate(() => {
      const e = Object.assign(new Event('beforeinstallprompt', { cancelable: true }), {
        prompt: async () => undefined,
        userChoice: Promise.resolve({ outcome: 'dismissed' as const }),
      });
      window.dispatchEvent(e);
      return e.defaultPrevented;
    });
  expect(await offer()).toBe(true);
  const banner = page.getByTestId('bandeau-installation');
  await banner.getByRole('button', { name: 'Installer l’application' }).click();
  await expect(banner).toHaveCount(0);
  await page.reload();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await offer();
  await expect(banner).toHaveCount(0);
  // Toujours possible plus tard, dans les réglages.
  await bar(page).getByRole('button', { name: 'Mon carnet' }).click();
  await page.locator('.carnet').getByRole('button', { name: 'Mes paramètres' }).click();
  await page.getByText('Ajouter à l’écran d’accueil').click();
  await expect(page.getByRole('button', { name: 'Installer l’application' })).toBeVisible();

  expect(await page.evaluate(async () => (await navigator.serviceWorker?.getRegistrations())?.length ?? 0)).toBe(0);
  const manifest = await (await request.get('/carte.webmanifest')).json();
  expect(manifest.start_url).toBe('/');
});

test('application installée sans accès : le lien reçu, collé, ouvre la carte ; un autre site est refusé', async ({ browser, baseURL }) => {
  const url = cardUrl('reprise');
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.addInitScript(() => Object.defineProperty(navigator, 'standalone', { value: true }));
  await page.goto('/');
  const field = page.getByLabel('Lien reçu de ton hôte');
  await field.fill(`https://ailleurs.invalid${url}`);
  await page.getByRole('button', { name: 'Ouvrir la carte' }).click();
  await expect(page.getByText('Ce texte n’est pas un lien de la carte.')).toBeVisible();
  await field.fill(new URL(url, baseURL).href);
  await page.getByRole('button', { name: 'Ouvrir la carte' }).click();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  expect(page.url()).not.toContain('acces=');
  await expect(page.getByTestId('bandeau-installation')).toHaveCount(0);
  await context.close();
});
