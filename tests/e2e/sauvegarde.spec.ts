import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Sous-lot 1b-D : export complet chiffré depuis Plus › Sauvegarde. */
test.use({ storageState: ADMIN_STATE });

test('créer un export chiffré, le télécharger puis le supprimer', async ({ page, isMobile }) => {
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: 'Ouvrir la sauvegarde' }).click();
  await expect(page.getByRole('heading', { name: 'Sauvegarde', level: 1 })).toBeVisible();

  await page.getByLabel(/Mot de passe de l’export/).fill('phrase-e2e-export-2026');
  await page.getByLabel('Confirmer le mot de passe').fill('phrase-e2e-autre');
  await page.getByRole('button', { name: 'Créer l’export' }).click();
  await expect(page.getByRole('alert')).toContainText('diffèrent');

  await page.getByLabel('Confirmer le mot de passe').fill('phrase-e2e-export-2026');
  await page.getByRole('button', { name: 'Créer l’export' }).click();
  await expect(page.getByRole('status')).toContainText('Export vérifié', { timeout: 30_000 });

  const item = page.locator('.export-list li').first();
  await expect(item.getByRole('link', { name: 'Télécharger' })).toBeVisible();
  await page.screenshot({ path: `storage/e2e-results/sauvegarde-${test.info().project.name}.png`, fullPage: true });

  if (!isMobile) {
    const [download] = await Promise.all([page.waitForEvent('download'), item.getByRole('link', { name: 'Télécharger' }).click()]);
    expect(download.suggestedFilename()).toMatch(/^entretemps-export-\d{8}-\d{6}(-\d+)?\.zip$/);
  }

  const before = await page.locator('.export-list li').count();
  await item.getByRole('button', { name: /^Supprimer l’export/ }).click();
  await item.getByRole('button', { name: 'Confirmer la suppression' }).click();
  await expect(page.locator('.export-list li')).toHaveCount(before - 1);

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
