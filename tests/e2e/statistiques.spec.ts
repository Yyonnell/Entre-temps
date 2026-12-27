import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 8c : statistiques visuelles en quatre onglets, chiffres et barres cliquables, sans contrôle qualité. */
test.use({ storageState: ADMIN_STATE });

test('statistiques : quatre onglets, chiffres cliquables vers les fiches, aucune liste de fiches à compléter', async ({ page }) => {
  // Lot 8a : accès par la tuile de l'accueil (le lien en tête de la Collection est retiré).
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: /^Statistiques/ }).click();
  await expect(page.getByRole('heading', { name: 'Statistiques', level: 1 })).toBeVisible();
  const tabs = page.getByRole('tablist', { name: 'Rubriques des statistiques' }).getByRole('tab');
  await expect(tabs).toHaveText(['Collection', 'Mes goûts', 'Achats', 'Invités']);
  await expect(page.getByRole('heading', { name: 'Fiches à compléter' })).toHaveCount(0);
  await expect(page.getByText(/simulation/i)).toHaveCount(0);

  // Collection : une tuile ouvre la liste des références, puis une fiche.
  await page.getByRole('button', { name: /Disponibles/ }).first().click();
  const selection = page.getByTestId('stats-selection');
  await expect(selection).toBeVisible();
  const first = selection.getByRole('link').first();
  const name = (await first.innerText()).trim();
  await first.click();
  await expect(page.getByRole('dialog')).toContainText(name);

  await page.goto('/gestion/statistiques');
  await expect(page.getByRole('figure', { name: 'Par catégorie (disponibles)' })).toBeVisible();
  await page.getByRole('figure', { name: 'Par catégorie (disponibles)' }).getByRole('button').first().click();
  await expect(page.getByTestId('stats-selection')).toBeVisible();

  await page.getByRole('tab', { name: 'Mes goûts' }).click();
  await expect(page.getByRole('tab', { name: 'Mes goûts' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.getByText('Moyenne /100')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Vue couple' })).toHaveCount(0);

  await page.getByRole('tab', { name: 'Achats' }).click();
  await expect(page.getByText('et non une valeur de marché actuelle', { exact: false })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Historique des achats' })).toBeVisible();

  await page.getByRole('tab', { name: 'Invités' }).click();
  await expect(page.getByText('Dégustations d’invités')).toBeVisible();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
