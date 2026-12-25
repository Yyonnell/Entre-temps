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

  // Liste d'envies (lot 4b) : l'analyse est conservée, datée, réanalysable, puis retirée.
  const name = `Envie ${test.info().project.name}`;
  await page.getByLabel('Nom (expression exacte si possible)').fill(name);
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).toContainText(name);
  // Modifier un critère après l'analyse l'invalide : on ne peut pas garder A sous le nom de B.
  await page.getByLabel('Nom (expression exacte si possible)').fill(`${name} B`);
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Garder dans ma liste d’envies' })).toHaveCount(0);
  await page.getByLabel('Nom (expression exacte si possible)').fill(name);
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).toContainText(name);
  await page.getByLabel('Note pour la liste d’envies (facultatif)').fill('Vue chez le caviste');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await expect(page.getByRole('button', { name: 'Gardée dans ma liste d’envies' })).toBeDisabled();
  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish).toContainText('Note : Vue chez le caviste');
  await expect(wish).toContainText('prix vu 89 CHF (non vérifié)');
  await wish.getByText(/Voir l’analyse du/).click();
  await expect(wish).toContainText('Par dimension');
  await expect(wish).toContainText('Affinité gustative');
  await wish.getByRole('button', { name: 'Refaire l’analyse' }).click();
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('réanalysée');
  await wish.getByLabel(`Statut de ${name}`).selectOption('achetee');
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('Statut mis à jour');
  await expect(wish).toHaveCount(0); // « Envies en cours » par défaut
  await page.getByRole('button', { name: 'Toutes' }).click();
  await expect(wish).toContainText('Achetée');
  page.once('dialog', (d) => void d.accept());
  await wish.getByRole('button', { name: 'Retirer' }).click();
  await expect(wish).toHaveCount(0);
  await page.screenshot({ path: `storage/e2e-results/conseils-achat-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
