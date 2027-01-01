import { expect, test } from '@playwright/test';
import { ADMIN_STATE, expectWholeBottles } from './support';

/**
 * Demande du 24.12 : dans l'espace administratif, la bouteille est toujours
 * entière (bouchon et base), centrée, sur fond transparent, sans recadrage ni
 * déformation, avec une hauteur harmonisée qui n'agrandit pas les lignes.
 */
test.use({ storageState: ADMIN_STATE });

test('espace administratif : bouteilles entières, centrées, sans cadre (24.12)', async ({ page }, info) => {
  await page.goto('/gestion/collection');
  await expect(page.getByRole('heading', { name: 'Gérer mes bouteilles' })).toBeVisible();

  const rows = page.getByTestId('collection-row');
  const thumbs = rows.locator('.admin-thumb img');
  await expectWholeBottles(thumbs, 8);

  // Hauteur visuelle harmonisée (images 4:5) ; la vignette n'agrandit pas la ligne.
  const sizes = await thumbs.evaluateAll((imgs) =>
    imgs.map((i) => {
      const row = i.closest('.admin-row-open')!.getBoundingClientRect().height;
      const body = i.closest('.admin-row-open')!.querySelector('.admin-row-body')!.getBoundingClientRect().height;
      return { h: Math.round(i.getBoundingClientRect().height), row, body };
    }),
  );
  for (const s of sizes) expect(s.h).toBe(116);
  for (const s of sizes) expect(s.row).toBeLessThanOrEqual(Math.max(s.body, 118) + 24 + 1);
  await page.screenshot({ path: `storage/e2e-results/admin-vignettes-${info.project.name}.png` });

  // « Modifier » (mandat du 28.12) : image publiable entière, sans fond ni cadre.
  await rows.first().getByRole('button').first().click();
  await expect(page.getByTestId('private-panel')).toBeVisible();
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  const panel = page.locator('.editor-backdrop');
  await expect(panel).toBeVisible();
  await expectWholeBottles(panel.locator('.photo-pair img'), 1);
  await panel.locator('.photo-pair').scrollIntoViewIfNeeded();
  await page.screenshot({ path: `storage/e2e-results/admin-fiche-photo-${info.project.name}.png` });
});
