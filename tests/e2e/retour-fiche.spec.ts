import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

test.use({ storageState: ADMIN_STATE });

/** Décision 0091 : fermer une fiche ramène à la page d'où elle vient, telle qu'on l'a laissée. */
test('retour depuis une fiche : recherche, filtre et position retrouvés', async ({ page }) => {
  await page.goto('/gestion/mes-degustations');
  const search = page.getByLabel('Rechercher dans l’historique');
  await search.fill('glen');
  await page.getByRole('button', { name: 'Par bouteille' }).click();
  const link = page.getByRole('link', { name: /Glen d’Or 18 ans/ }).first();
  await link.scrollIntoViewIfNeeded();
  await page.evaluate(() => window.scrollBy(0, 60));
  const y = await page.evaluate(() => window.scrollY);
  await link.click();
  await expect(page).toHaveURL(/\/gestion\/collection/);
  await page.getByRole('dialog').getByRole('button', { name: /Fermer|Retour/ }).first().click();
  await expect(page).toHaveURL(/\/gestion\/mes-degustations$/);
  await expect(search).toHaveValue('glen');
  await expect(page.getByRole('button', { name: 'Par bouteille' })).toHaveAttribute('aria-pressed', 'true');
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(y);

  // Bouton « Retour » du navigateur : même résultat ; une fiche ouverte directement revient à la collection.
  await link.click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.goBack();
  await expect(search).toHaveValue('glen');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.goto((await link.getAttribute('href'))!);
  await page.getByRole('dialog').getByRole('button', { name: /Fermer|Retour/ }).first().click();
  await expect(page).toHaveURL(/\/gestion\/collection/);
});
