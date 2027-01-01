import { expect, test } from '@playwright/test';
import { artisan } from './support';

/** « Mes évaluations » d'une bouteille (décision 0089), sans compte : par-dessus la fiche, qui reste telle quelle au retour. */
test('mes évaluations : synthèse, courbe, ajout, retour à la fiche', async ({ page }, testInfo) => {
  await page.goto(artisan('card:link', `E2E evaluations ${testInfo.project.name}`).replace(/^https?:\/\/[^/]+/, ''));
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  const fiche = page.getByRole('dialog', { name: /Glen d’Or/ });
  const form = page.getByRole('dialog', { name: 'Ma dégustation' });
  await fiche.getByRole('button', { name: 'J’ai dégusté' }).click();
  await form.getByText('Coup de cœur').click();
  await form.getByRole('button', { name: /^Enregistrer/ }).click();
  await expect(form).toHaveCount(0);
  await fiche.getByRole('button', { name: 'Mes évaluations (1)' }).click();

  const mine = page.getByTestId('mes-evaluations');
  const sum = mine.getByTestId('evaluations-synthese');
  await expect(sum).toContainText('5,0 / 5');
  await expect(sum).toContainText('une seule note : Coup de cœur');
  await expect(mine.getByRole('img', { name: /Tes notes dans le temps/ })).toHaveCount(0);

  // Une seconde dégustation, plus ancienne : moyenne des seules notes, courbe, liste de la plus récente à la plus ancienne.
  await mine.getByRole('button', { name: 'Ajouter une dégustation' }).click();
  await form.getByLabel('Date de la dégustation').fill('2025-11-15');
  await form.getByText('Très apprécié').click();
  await form.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(sum).toContainText('2 dégustations · 2 avis · 2 notes');
  await expect(sum).toContainText('moyenne de 2 notes');
  await expect(mine.getByRole('img', { name: /Tes notes dans le temps/ })).toBeVisible();
  await expect(mine.getByTestId('carnet-tasting').last()).toContainText('15 novembre 2025');
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  await page.screenshot({ path: `storage/e2e-results/mes-evaluations-${testInfo.project.name}.png` });

  // Échap ferme la saisie seule, puis la fiche, sans rien enregistrer de plus.
  await mine.getByRole('button', { name: 'Ajouter une dégustation' }).click();
  await expect(form).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(form).toHaveCount(0);
  await expect(fiche.getByRole('button', { name: 'Mes évaluations (2)' })).toBeVisible();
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
  const fiche = page.getByRole('dialog', { name: /Glen d’Or/ });
  const form = page.getByRole('dialog', { name: 'Ma dégustation' });
  await fiche.getByRole('button', { name: 'J’ai dégusté' }).click();
  await form.getByText('Coup de cœur').click();
  await form.getByRole('button', { name: /^Enregistrer/ }).click();
  await expect(fiche.getByRole('button', { name: 'Mes évaluations (1)' })).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(form).toHaveCount(0);

  const mine = page.getByTestId('mes-evaluations');
  const add = mine.getByRole('button', { name: 'Ajouter une dégustation' });
  await expect(add).toBeVisible();
  await expect(mine.getByTestId('evaluations-synthese')).toContainText('1 dégustation');

  // Une fois l'envoi fini : une saisie neuve, jamais celle qui vient d'être gardée.
  release();
  await add.click();
  await expect(form.getByRole('radio', { checked: true })).toHaveCount(0);
  await page.keyboard.press('Escape');
  await expect(mine.getByTestId('evaluations-synthese')).toContainText('1 dégustation');
});
