import { expect, test } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Lot 2a : saisie assistée avec le moteur simulé (aucune IA, aucun coût), propositions sans modification de la fiche. */
test.use({ storageState: ADMIN_STATE });

test.afterAll(() => {
  artisan('tinker', '--execute=App\\Models\\AiJob::query()->delete(); App\\Models\\Setting::query()->whereKey("ia")->delete();');
});

test('activer le moteur simulé, demander une proposition et la consulter', async ({ page }) => {
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: /^Saisie assistée/ }).click();
  await expect(page.getByRole('heading', { name: 'Saisie assistée (IA)', level: 1 })).toBeVisible();
  await expect(page.getByText(/Engagé : 0,00 CHF/)).toBeVisible();
  await expect(page.getByRole('button', { name: 'Lancer l’envoi' })).toBeDisabled();

  await page.getByLabel('Activer la saisie assistée').check();
  await page.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByRole('status')).toContainText('Réglages enregistrés');

  const select = page.getByLabel('Bouteille à analyser');
  const value = await select.locator('option').nth(1).getAttribute('value');
  await select.selectOption(value!);
  await page.getByRole('button', { name: 'Ajouter à la file' }).click();
  await expect(page.getByRole('status')).toContainText('ajoutée');
  await page.getByRole('button', { name: 'Lancer l’envoi' }).click();
  await expect(page.getByRole('status')).toContainText(/demande\(s\) envoyée\(s\)/);
  await expect(page.locator('.ia-jobs li').first()).toContainText('Terminée');
  await expect(page.locator('.ia-proposals').first()).toContainText('Moteur simulé');
  await expect(page.locator('.ia-proposals').first()).toContainText('estimation');
  await page.screenshot({ path: `storage/e2e-results/ia-${test.info().project.name}.png`, fullPage: true });

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
