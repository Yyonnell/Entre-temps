import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 6e-1 : dégustations organisées, côté gestion. */
test.use({ storageState: ADMIN_STATE });

test('créer une dégustation à révélation progressive, ordonner, dévoiler puis terminer', async ({ page }, testInfo) => {
  const title = `Soirée ${testInfo.project.name} ${Date.now() % 100000}`;
  await page.goto('/gestion/degustations');
  const panel = page.getByTestId('degustations-organisees');
  await panel.getByLabel('Titre').fill(title);
  await panel.getByLabel('Mode').selectOption('progressive');
  await panel.getByRole('button', { name: 'Créer' }).click();

  const editor = page.getByTestId('degustation-editeur');
  await expect(editor.getByRole('heading', { name: title })).toBeVisible();
  for (const name of ['Glen d’Or 18 ans', 'Kumo Harmony']) {
    await editor.getByLabel('Référence').selectOption({ label: `${name} (Whisky)` });
    await editor.getByRole('button', { name: 'Ajouter au parcours' }).click();
    await expect(editor.getByTestId('degustation-reference').filter({ hasText: name })).toBeVisible();
  }
  const refs = editor.getByTestId('degustation-reference');
  await expect(refs).toHaveCount(2);
  await expect(refs.first()).toHaveAttribute('data-revealed', 'non');

  // Ordre : Kumo passe en premier.
  await editor.getByRole('button', { name: 'Monter Kumo Harmony' }).click();
  await expect(refs.first()).toContainText('Kumo Harmony');

  // Révélation progressive, dans l'ordre.
  await editor.getByRole('button', { name: 'Dévoiler la suivante' }).click();
  await expect(refs.first()).toHaveAttribute('data-revealed', 'oui');
  await expect(refs.nth(1)).toHaveAttribute('data-revealed', 'non');

  // Terminer : tout est dévoilé, la sélection est figée.
  await editor.getByLabel('État').selectOption('terminee');
  await editor.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(refs.nth(1)).toHaveAttribute('data-revealed', 'oui');
  await expect(editor.getByRole('button', { name: 'Ajouter au parcours' })).toHaveCount(0);

  await editor.getByRole('button', { name: '← Toutes les dégustations' }).click();
  await expect(panel.getByRole('button', { name: title })).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
