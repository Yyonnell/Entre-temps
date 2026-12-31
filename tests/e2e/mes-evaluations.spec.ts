import { expect, test } from '@playwright/test';
import { artisan } from './support';

/** « Mes évaluations » d'une bouteille (décision 0089), sans compte : par-dessus la fiche, qui reste telle quelle au retour. */
test('mes évaluations : synthèse, courbe, ajout, retour à la fiche', async ({ page }, testInfo) => {
  await page.goto(artisan('card:link', `E2E evaluations ${testInfo.project.name}`).replace(/^https?:\/\/[^/]+/, ''));
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  const fiche = page.getByRole('dialog', { name: /Glen d’Or/ });
  const zone = fiche.locator('.notebook-zone');
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByText('Coup de cœur').click();
  await zone.getByRole('button', { name: /^Enregistrer/ }).click();
  await zone.getByRole('button', { name: 'Mes évaluations (1)' }).click();

  const mine = page.getByTestId('mes-evaluations');
  const sum = mine.getByTestId('evaluations-synthese');
  await expect(sum).toContainText('5,0 / 5');
  await expect(sum).toContainText('une seule note : Coup de cœur');
  await expect(mine.getByRole('img', { name: /Tes notes dans le temps/ })).toHaveCount(0);

  // Une seconde dégustation, plus ancienne : moyenne des seules notes, courbe, liste de la plus récente à la plus ancienne.
  await mine.getByRole('button', { name: 'Ajouter une dégustation' }).click();
  await mine.getByLabel('Date').fill('2025-11-15');
  await mine.getByText('Très apprécié').first().click();
  await mine.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(sum).toContainText('2 dégustations · 2 avis · 2 notes');
  await expect(sum).toContainText('moyenne de 2 notes');
  await expect(mine.getByRole('img', { name: /Tes notes dans le temps/ })).toBeVisible();
  await expect(mine.getByTestId('carnet-tasting').last()).toContainText('15 novembre 2025');
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  await page.screenshot({ path: `storage/e2e-results/mes-evaluations-${testInfo.project.name}.png` });

  // Retour du navigateur, puis Échap : la fiche est toujours là, puis la carte.
  await page.goBack();
  await expect(mine).toHaveCount(0);
  await expect(zone.getByRole('button', { name: 'Mes évaluations (2)' })).toBeVisible();
  await zone.getByRole('button', { name: 'Mes évaluations (2)' }).click();
  await page.keyboard.press('Escape');
  await expect(mine).toHaveCount(0);
  await expect(fiche).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(fiche).toHaveCount(0);
});

test('mes évaluations ouvert pendant l’envoi aux hôtes : l’évaluation enregistrée n’est pas reproposée à saisir', async ({ page }, testInfo) => {
  let release = () => {};
  const held = new Promise<void>((resolve) => (release = resolve));
  await page.route('**/api/card/moi/avis-anonymes', async (route) => {
    await held;
    await route.continue();
  });
  await page.goto(artisan('card:link', `E2E envoi lent ${testInfo.project.name}`).replace(/^https?:\/\/[^/]+/, ''));
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  const zone = page.getByRole('dialog', { name: /Glen d’Or/ }).locator('.notebook-zone');
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByText('Coup de cœur').click();
  await zone.getByRole('button', { name: /^Enregistrer/ }).click();
  await zone.getByRole('button', { name: 'Mes évaluations (1)' }).click();

  const mine = page.getByTestId('mes-evaluations');
  await expect(mine.getByRole('button', { name: 'Ajouter une dégustation' })).toBeVisible();
  await expect(mine.getByLabel('Date')).toHaveCount(0);

  // Même cas depuis « Mes évaluations » : quitté pendant l'envoi, puis rouvert.
  await mine.getByRole('button', { name: 'Ajouter une dégustation' }).click();
  await mine.getByText('Très apprécié').first().click();
  await mine.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(mine.getByTestId('evaluations-synthese')).toContainText('2 dégustations');
  await page.keyboard.press('Escape');
  await zone.getByRole('button', { name: 'Mes évaluations (2)' }).click();
  await expect(mine.getByRole('button', { name: 'Ajouter une dégustation' })).toBeVisible();
  release();
  await expect(mine.getByTestId('evaluations-synthese')).toContainText('2 dégustations');
});
