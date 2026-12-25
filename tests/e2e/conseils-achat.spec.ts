import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 4 : conseils d'achat (socle local, administrateur). */
test.use({ storageState: ADMIN_STATE });

test('profil expliqué puis analyse critique sans prix inventé', async ({ page }) => {
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: /^Conseils d’achat/ }).click();
  await expect(page.getByRole('heading', { name: 'Conseils d’achat', level: 1 })).toBeVisible();
  await expect(page.getByText(/ne compte pas comme un avis négatif/)).toBeVisible();

  await page.getByLabel('Nom (expression exacte si possible)').fill('Bouteille envisagée');
  await page.getByRole('button', { name: 'Analyser' }).click();
  const result = page.getByRole('status');
  await expect(result).toContainText('Informations insuffisantes');
  await expect(result).toContainText('Aucun prix : pas de verdict financier.');

  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Boisé' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Fumé' }).selectOption('0');
  await page.getByLabel('Prix vu (CHF, facultatif, non vérifié)').fill('89');
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).not.toContainText('Informations insuffisantes');
  await expect(result).toContainText('pas de conclusion sur le rapport qualité-prix');
  await expect(result).toContainText('La décision vous appartient.');
  await page.screenshot({ path: `storage/e2e-results/conseils-achat-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
