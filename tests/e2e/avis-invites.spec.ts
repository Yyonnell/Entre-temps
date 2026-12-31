import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 3e : Plus › Avis invités (administrateur, lecture seule, données fictives des essais). */
test.use({ storageState: ADMIN_STATE });

test('avis invités : accès depuis l’accueil, filtres, lecture seule, sans débordement', async ({ page }) => {
  // Mandat du 28.12 : plus de raccourci dans « Dégustations organisées », l'accueil suffit.
  await page.goto('/gestion/degustations');
  await expect(page.getByRole('heading', { name: 'Dégustations organisées', level: 1 })).toBeVisible();
  await expect(page.locator('main').getByRole('link', { name: /Mes dégustations|Avis/ })).toHaveCount(0);
  await page.goto('/gestion');
  await page.getByRole('link', { name: 'Avis des invités' }).click();
  await expect(page.getByRole('heading', { name: 'Avis des invités', level: 1 })).toBeVisible();
  for (const tab of [/^Avis anonymes/, /^Favoris/, /^Profils gustatifs/, /^Évaluations/]) {
    await page.getByRole('button', { name: tab }).click();
    await expect(page.getByRole('button', { name: tab })).toHaveAttribute('aria-pressed', 'true');
  }
  // Confidentialité : texte complet, à la demande.
  await page.getByText('Confidentialité de ces avis').click();
  await expect(page.getByText(/ne sont jamais montrés/)).toBeVisible();
  await page.getByText('Filtres', { exact: true }).click();

  // Filtre de dates incohérent : erreur lisible ; filtre corrigé : la liste revient.
  await page.getByLabel('Du', { exact: true }).fill('2026-12-21');
  await page.getByLabel('Au', { exact: true }).fill('2026-12-01');
  await expect(page.getByRole('alert')).toBeVisible();
  await page.getByLabel('Au', { exact: true }).fill('');
  await page.getByLabel('Du', { exact: true }).fill('');
  await expect(page.getByRole('group', { name: 'Regrouper' })).toBeVisible();

  // Seule écriture possible : retirer un avis anonyme abusif (décision 0056).
  await expect(page.locator('.reviews-admin .card-list').getByRole('button').filter({ hasNotText: 'Retirer cet avis' })).toHaveCount(0);
  await page.screenshot({ path: `storage/e2e-results/avis-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
