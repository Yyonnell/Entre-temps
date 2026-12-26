import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 5b : contrôle qualité des fiches, sans IA, en lecture seule, accessible discrètement depuis Collection. */
test.use({ storageState: ADMIN_STATE });

test('contrôle qualité : bilan, filtre par point, fiche ouvrable', async ({ page }) => {
  await page.goto('/gestion');
  await page.getByRole('link', { name: 'Contrôle qualité' }).click();
  await expect(page.getByRole('heading', { name: 'Contrôle qualité', level: 1 })).toBeVisible();
  await expect(page.getByTestId('quality-summary')).toContainText(/fiche\(s\)/);

  const items = page.getByTestId('quality-item');
  if (await items.count()) {
    const select = page.getByLabel('Afficher');
    const first = await select.locator('option').nth(1).getAttribute('value');
    await select.selectOption(first!);
    const label = (await select.locator('option').nth(1).innerText()).split(' (')[0];
    await expect(items.first()).toContainText(label);
    const link = items.first().getByRole('link');
    const name = (await link.innerText()).trim();
    await link.click();
    await expect(page.getByRole('dialog')).toContainText(name);
  }
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('gestion : le logo ramène à la collection (mandat du 26.12)', async ({ page }) => {
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: 'L’Entre-Temps — Collection' }).click();
  await expect(page).toHaveURL(/\/gestion\/collection$/);
  await expect(page.getByRole('heading', { name: 'Collection', level: 1 })).toBeVisible();
});
