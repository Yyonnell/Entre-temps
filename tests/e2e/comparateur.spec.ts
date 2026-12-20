import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Mission 1b-C : comparateur de 2 à 4 références (R11). */

async function openCard(page: Page) {
  await page.goto(artisan('card:link', 'E2E comparateur').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
}

const card = (page: Page, name: string) => page.locator('article.bottle').filter({ hasText: name }).getByRole('button');

async function shot(page: Page, name: string) {
  await page.waitForFunction(() => [...document.images].every((i) => i.complete || i.loading === 'lazy'));
  await page.screenshot({ path: `storage/e2e-results/${name}-${test.info().project.name}.png` });
}

test('sélection sur la carte, 2 à 4 références, différences seulement, retour sans perte (R11)', async ({ page }) => {
  await openCard(page);
  await page.getByRole('button', { name: '⇄ Comparer' }).click();
  const tray = page.getByRole('region', { name: 'Sélection à comparer' });
  await expect(tray.getByRole('button', { name: 'Comparer (0)' })).toBeDisabled();

  await card(page, 'Glen d’Or').click();
  await card(page, 'Kumo Harmony').click();
  await expect(tray).toContainText('Glen d’Or 18 ans');
  await card(page, 'Port Royal').click();
  await card(page, 'Sylve Botanique').click();
  // Cinquième : refusée, avec explication.
  await card(page, 'Casa Azur').click();
  await expect(page.getByRole('status').filter({ hasText: '4 références au plus' })).toBeVisible();
  await tray.getByRole('button', { name: 'Retirer Sylve Botanique' }).click();
  await shot(page, 'comparateur-selection');

  await tray.getByRole('button', { name: 'Comparer (3)' }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 3 références/ });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('heading', { name: 'En un coup d’œil' })).toBeVisible();
  await expect(dialog.getByRole('heading', { name: 'Profil gustatif' })).toBeVisible();
  await shot(page, 'comparateur');

  // Différences seulement : moins de lignes, jamais plus.
  const lines = dialog.locator('.compare-line');
  const all = await lines.count();
  await dialog.getByLabel('Différences seulement').check();
  expect(await lines.count()).toBeLessThan(all);

  // Remplacer depuis le comparateur.
  await dialog.getByRole('button', { name: 'Remplacer Port Royal Réserve' }).click();
  await page.getByRole('dialog').getByRole('button', { name: /Maison d’Ambre XO/ }).click();
  await expect(page.getByRole('dialog', { name: /Comparaison · 3 références/ })).toContainText('Maison d’Ambre XO');

  // Fiche depuis la comparaison, puis retour sans perte.
  await page.getByRole('button', { name: 'Voir la fiche de Kumo Harmony' }).click();
  await expect(page.getByRole('heading', { name: 'Kumo Harmony', level: 2 })).toBeVisible();
  await page.getByRole('button', { name: '← Retour à la comparaison' }).click();
  await expect(page.getByRole('dialog', { name: /Comparaison · 3 références/ })).toContainText('Maison d’Ambre XO');

  // Retour à la carte : la sélection est conservée.
  await page.getByRole('button', { name: 'Retour à la carte' }).click();
  await expect(tray.getByRole('button', { name: 'Comparer (3)' })).toBeEnabled();

  // Sans défilement horizontal de la page sur téléphone.
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('depuis une fiche : choisir une seconde référence puis revenir à la fiche', async ({ page }) => {
  await openCard(page);
  await card(page, 'Canne des Îles').click();
  await page.getByRole('button', { name: '⇄ Comparer' }).last().click();
  const picker = page.getByRole('dialog', { name: 'Choisir une référence à comparer' });
  await expect(picker).toContainText('Comparer avec : Canne des Îles');
  await picker.getByRole('searchbox').fill('sierra');
  await picker.getByRole('button', { name: /Sierra de Niebla/ }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 2 références/ });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('button', { name: 'Retirer Sierra de Niebla' }).click();
  await expect(page.getByRole('dialog', { name: 'Choisir une référence à comparer' })).toBeVisible();
  await page.getByRole('button', { name: 'Retour à la fiche' }).click();
  await expect(page.getByRole('heading', { name: 'Canne des Îles', level: 2 })).toBeVisible();
});

test('depuis la collection de Lionel : comparer deux références sélectionnées', async ({ browser, baseURL, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  await page.goto('/gestion/collection');
  await page.getByLabel('Sélectionner Glen d’Or 18 ans').check();
  await page.getByLabel('Sélectionner Kumo Harmony').check();
  await page.getByRole('region', { name: 'Actions groupées' }).getByRole('button', { name: 'Comparer' }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 2 références/ });
  await expect(dialog).toContainText('Glen d’Or 18 ans');
  await dialog.getByRole('button', { name: 'Retour à la collection' }).click();
  await expect(dialog).toBeHidden();
  await context.close();
});
