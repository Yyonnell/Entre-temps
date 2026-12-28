import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 7b (mandat du 27.12) : « Mes dégustations », évaluation rapide par trois chemins. */
test.use({ storageState: ADMIN_STATE });

test('mes dégustations : rechercher, évaluer en quelques gestes, retrouver l’historique', async ({ page }) => {
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: /^Mes dégustations/ }).click();
  await expect(page.getByRole('heading', { name: 'Mes dégustations', level: 1 })).toBeVisible();
  await page.getByLabel('Évaluer une bouteille').fill('kumo');
  await page.getByTestId('recherche-evaluation').getByRole('button', { name: '★ Évaluer' }).first().click();

  const quick = page.getByTestId('evaluation-rapide');
  await expect(quick).toContainText('Kumo Harmony');
  await quick.getByLabel('Plaisir global sur 100').fill('86');
  await quick.getByRole('group', { name: 'J’ai apprécié (facultatif)' }).getByRole('button', { name: 'Équilibre' }).click();
  const minus = quick.getByRole('group', { name: 'J’ai moins aimé (facultatif)' }).getByRole('button', { name: 'Finale trop courte' });
  await minus.click();
  await expect(minus).toHaveAttribute('aria-pressed', 'true');
  await quick.getByLabel('Qualité-prix sur 10 (facultatif)').fill('8');
  await quick.getByText('Intensité perçue').click();
  await quick.getByRole('radiogroup', { name: 'Fumé' }).getByRole('radio', { name: 'Léger', exact: true }).check();
  await page.screenshot({ path: `storage/e2e-results/evaluation-rapide-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await quick.getByRole('button', { name: 'Enregistrer', exact: true }).click();

  await expect(page.getByRole('status')).toContainText('Kumo Harmony');
  const history = page.getByTestId('historique-evaluations');
  await expect(history.locator('li').first()).toContainText('86/100');
  await expect(history.locator('li').first()).toContainText('+ Équilibre');
  await expect(history.locator('li').first()).toContainText('− Finale trop courte');
  await expect(history.locator('li').first()).toContainText('Perçu : Fumé léger');
});

test('collection : évaluer depuis la liste, Échap ferme seulement le panneau', async ({ page }) => {
  await page.goto('/gestion/collection');
  await page.getByRole('button', { name: 'Évaluer Glen d’Or 18 ans' }).click();
  const quick = page.getByTestId('evaluation-rapide');
  await expect(quick).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(quick).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Collection', level: 1 })).toBeVisible();
});

test('fiche : les flèches dans le panneau d’évaluation ne changent pas de bouteille ni ne perdent la saisie', async ({ page }) => {
  await page.goto('/gestion/collection');
  await page.getByTestId('collection-row').filter({ hasText: 'Glen d’Or 18 ans' }).getByRole('button', { name: /^(?!Évaluer ).*Glen d’Or 18 ans/ }).click();
  const fiche = page.getByRole('dialog').filter({ has: page.getByRole('heading', { name: 'Glen d’Or 18 ans' }) });
  await expect(fiche.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  await page.getByRole('button', { name: '★ Évaluer' }).first().click();
  const quick = page.getByTestId('evaluation-rapide');
  await quick.getByLabel('Plaisir global sur 100').fill('83');
  const notes = quick.getByLabel('Impressions (facultatif)');
  await notes.fill('Note de test');
  for (const key of ['ArrowLeft', 'ArrowRight', 'ArrowLeft']) await notes.press(key);
  // Focus sur un tag (hors champ de saisie) : les flèches restent sans effet sur la fiche.
  const chip = quick.getByRole('button', { name: 'Boisé', exact: true });
  await chip.focus();
  for (const key of ['ArrowRight', 'ArrowLeft']) await page.keyboard.press(key);
  // Tab reste dans le panneau.
  for (let i = 0; i < 40; i++) await page.keyboard.press('Tab');
  expect(await quick.evaluate((el) => el.contains(document.activeElement))).toBe(true);
  await expect(quick).toContainText('Glen d’Or 18 ans');
  await expect(notes).toHaveValue('Note de test');
  await quick.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(quick).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  await expect(page.getByTestId('private-panel')).toContainText('83/100');
});
