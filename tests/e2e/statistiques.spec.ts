import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 4d : Plus › Statistiques, tableau de bord privé (lecture seule). */
test.use({ storageState: ADMIN_STATE });

test('statistiques privées : chiffres, valeur d’achat expliquée, fiches à compléter ouvrables', async ({ page }) => {
  // Lot 8a : tuile de l'accueil (le lien en tête de la Collection est retiré).
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: /^Statistiques/ }).click();
  await expect(page.getByRole('heading', { name: 'Statistiques', level: 1 })).toBeVisible();
  await expect(page.getByText(/disponible\(s\), dont/)).toBeVisible();
  await expect(page.getByRole('table', { name: 'Par catégorie' })).toBeVisible();
  await expect(page.getByText('et non une valeur de marché actuelle', { exact: false })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Fiches à compléter' })).toBeVisible();

  const todo = page.getByTestId('stats-todo').first();
  if (await todo.count()) {
    const name = (await todo.getByRole('link').innerText()).trim();
    await todo.getByRole('link').click();
    await expect(page.getByRole('dialog')).toContainText(name);
  }
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
