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

test('l’avis des hôtes : privé par défaut, publié par l’hôte lui-même, une évaluation exclue (lot 8b-2)', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  await page.goto('/gestion/parametres');
  const mine = page.getByTestId('mon-avis-carte');
  const scores = mine.getByLabel(/Afficher mes notes sur la carte/);
  await expect(scores).not.toBeChecked();
  await expect(mine.getByLabel(/Afficher mes favoris sur la carte/)).not.toBeChecked();

  // Aperçu invité : aucun avis tant que rien n'est publié.
  await page.getByRole('button', { name: 'Voir la carte comme un invité' }).click();
  await page.getByRole('button', { name: /Glen d’Or 18 ans/ }).first().click();
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'L’avis des hôtes' })).toHaveCount(0);
  await page.goto('/gestion/parametres');

  await scores.click();
  await expect(scores).toBeChecked();
  await page.getByRole('button', { name: 'Voir la carte comme un invité' }).click();
  await page.getByRole('button', { name: /Glen d’Or 18 ans/ }).first().click();
  const opinion = page.getByTestId('avis-hote');
  await expect(opinion).toHaveCount(1);
  await expect(opinion).toContainText('Ton hôte');
  await expect(opinion).toContainText('/ 100');

  // Remis à l'état privé pour les autres tests.
  await page.goto('/gestion/parametres');
  await scores.click();
  await expect(scores).not.toBeChecked();
});

test('une évaluation peut être exclue de la carte depuis la fiche', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  await page.goto('/gestion/collection');
  await page.getByRole('button', { name: /Glen d’Or 18 ans/ }).first().click();
  const exclude = page.getByRole('checkbox', { name: 'Exclure de la carte' }).first();
  await expect(exclude).not.toBeChecked();
  // Case contrôlée : son état suit la réponse du serveur.
  await exclude.click();
  await expect(exclude).toBeChecked();
  await exclude.click();
  await expect(exclude).not.toBeChecked();
});
