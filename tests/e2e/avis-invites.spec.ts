import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 3e : Plus › Avis invités (administrateur, lecture seule, données fictives des essais). */
test.use({ storageState: ADMIN_STATE });

test('avis invités : accès depuis Plus, filtres, lecture seule, sans débordement', async ({ page }) => {
  // Lot 6b : rubrique « Dégustations ».
  await page.goto('/gestion/collection');
  await page.getByRole('navigation', { name: 'Gestion' }).getByRole('link', { name: 'Dégustations' }).click();
  await page.getByRole('link', { name: /^Avis invités/ }).click();
  await expect(page.getByRole('heading', { name: 'Avis invités', level: 1 })).toBeVisible();
  await expect(page.getByRole('heading', { name: /^Dégustations/ })).toBeVisible();
  await expect(page.getByRole('heading', { name: /^Profils gustatifs activés/ })).toBeVisible();

  // Filtre de dates incohérent : erreur lisible ; filtre corrigé : la liste revient.
  await page.getByLabel('Du', { exact: true }).fill('2026-12-21');
  await page.getByLabel('Au', { exact: true }).fill('2026-12-01');
  await expect(page.getByRole('alert')).toBeVisible();
  await page.getByLabel('Au', { exact: true }).fill('');
  await page.getByLabel('Du', { exact: true }).fill('');
  await expect(page.getByRole('heading', { name: /^Dégustations/ })).toBeVisible();

  // Aucune action d'écriture sur cette page.
  await expect(page.locator('.reviews-admin').getByRole('button')).toHaveCount(0);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
