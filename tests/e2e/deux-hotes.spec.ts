import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 8b-1 : Paramètres › Hôtes (nom affiché, sans adresse e-mail) ; second hôte fermé par défaut. */
test.use({ storageState: ADMIN_STATE });

test('hôtes : nom affiché modifiable, aucune adresse e-mail, second hôte non activé', async ({ page }) => {
  await page.goto('/gestion/parametres');
  const block = page.getByTestId('hotes');
  await expect(block.getByRole('heading', { name: 'Hôtes' })).toBeVisible();
  await expect(block).toContainText('propriétaire historique');
  await expect(block).toContainText('Second hôte : pas encore activé');
  await expect(block).not.toContainText('@');
  await block.getByLabel('Mon nom affiché').fill('Hôte fictif A');
  await block.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(block.getByRole('status')).toContainText('Nom affiché enregistré');
  await expect(block.locator('li').first()).toContainText('Hôte fictif A');
  // Remis à l'état neutre pour les autres tests.
  await block.getByLabel('Mon nom affiché').fill('');
  await block.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(block.locator('li').first()).toContainText('Hôte principal');
});
