import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 6d : synonymes et associations aromatiques, dans Paramètres › Avancé. */
test.use({ storageState: ADMIN_STATE });

test('une association se crée et se requalifie en synonyme, depuis Paramètres › Avancé', async ({ page }, testInfo) => {
  const term = `assoc${testInfo.project.name}${Date.now() % 100000}`;
  await page.goto('/gestion/parametres');
  await page.getByTestId('parametres-avances').locator('summary').first().click();
  await page.getByRole('heading', { name: 'Mots-clés, synonymes et associations' }).click();
  const item = page.getByTestId('tag-item').filter({ hasText: 'Vanille' }).first();
  await item.getByRole('textbox', { name: /^Nouvel équivalent pour/ }).fill(term);
  await item.getByRole('combobox', { name: /^Nature de l’équivalent/ }).selectOption('association');
  await item.getByRole('button', { name: 'Ajouter' }).click();
  const chip = item.locator(`[data-kind="association"]`, { hasText: term });
  await expect(chip).toBeVisible();
  await chip.getByRole('button', { name: `Faire de ${term} un synonyme` }).click();
  await expect(item.locator(`[data-kind="synonym"]`, { hasText: term })).toBeVisible();
  await item.getByRole('button', { name: `Retirer ${term}` }).click();
  await expect(item).not.toContainText(term);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
