import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 7b (mandat du 27.12) : « Mes dégustations », évaluation rapide par trois chemins. */
test.use({ storageState: ADMIN_STATE });

test('mes dégustations : rechercher, évaluer en quelques gestes, retrouver l’historique', async ({ page }) => {
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: /^Mes dégustations/ }).click();
  await expect(page.getByRole('heading', { name: 'Mes dégustations', level: 1 })).toBeVisible();
  await page.getByRole('button', { name: 'Évaluer une bouteille' }).click();
  await page.getByLabel('Bouteille de la collection').fill('kumo');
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
  await expect(page.getByRole('heading', { name: 'Gérer mes bouteilles', level: 1 })).toBeVisible();
});

test('fiche : les flèches dans le panneau d’évaluation ne changent pas de bouteille ni ne perdent la saisie', async ({ page }) => {
  await page.goto('/gestion/collection');
  await page.getByTestId('collection-row').filter({ hasText: 'Glen d’Or 18 ans' }).getByRole('button', { name: /^(?!Évaluer |Modifier ).*Glen d’Or 18 ans/ }).click();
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
  await expect(page.getByTestId('fiche-evaluations')).toContainText('83/100');
});

test('évaluation inachevée : gardée sans être enregistrée, reprise après rechargement, abandonnée sur « Annuler » (décision 0073)', async ({ page }) => {
  const quick = page.getByTestId('evaluation-rapide');
  const start = async () => {
    await page.getByRole('button', { name: 'Évaluer une bouteille' }).click();
  await page.getByLabel('Bouteille de la collection').fill('sylve');
    await page.getByTestId('recherche-evaluation').getByRole('button', { name: '★ Évaluer' }).first().click();
  };
  await page.goto('/gestion/mes-degustations');
  const history = page.getByTestId('historique-evaluations');
  await expect(history.locator('li').first()).toBeVisible();
  const count = await history.locator('li').count();
  await start();
  await quick.getByLabel('Plaisir global sur 100').fill('77');
  await quick.getByRole('group', { name: 'J’ai apprécié (facultatif)' }).getByRole('button', { name: 'Équilibre' }).click();
  await expect(quick).toContainText('Saisie gardée');
  // L'application est coupée au milieu de la saisie : rien n'est publié, tout se retrouve.
  await page.reload();
  const waiting = page.getByTestId('evaluations-inachevees').getByRole('listitem').filter({ hasText: 'Sylve Botanique' });
  await expect(waiting).toContainText('pas encore enregistrée');
  await expect(history.locator('li')).toHaveCount(count);
  await waiting.getByRole('button', { name: 'Reprendre' }).click();
  await expect(quick.getByLabel('Plaisir global sur 100')).toHaveValue('77');
  await expect(quick.getByRole('button', { name: 'Équilibre' }).first()).toHaveAttribute('aria-pressed', 'true');
  await expect(quick.getByRole('status')).toContainText('pas encore enregistrée');
  await page.screenshot({ path: `storage/e2e-results/evaluation-reprise-${test.info().project.name}.png` });

  // Coupure réseau : dit clairement, la saisie reste à l'écran.
  await page.route('**/brouillon', (r) => (r.request().method() === 'PUT' ? r.abort() : r.continue()));
  await quick.getByLabel('Plaisir global sur 100').fill('78');
  await expect(quick).toContainText('Saisie non gardée pour l’instant');
  await page.unroute('**/brouillon');
  await quick.getByLabel('Impressions (facultatif)').fill('Suite');
  await expect(quick).toContainText('Saisie gardée');

  await quick.getByRole('button', { name: 'Annuler' }).click();
  await expect(quick).toHaveCount(0);
  await expect(waiting).toHaveCount(0);
  await page.reload();
  await expect(history.locator('li')).toHaveCount(count);
  await expect(waiting).toHaveCount(0);
});

test('évaluation inachevée, réseau lent : fermer garde la saisie, « Annuler » supprime le brouillon, un échec est dit (décision 0073)', async ({ page }) => {
  const quick = page.getByTestId('evaluation-rapide');
  const waiting = page.getByTestId('evaluations-inachevees').getByRole('listitem').filter({ hasText: 'Sylve Botanique' });
  const score = quick.getByLabel('Plaisir global sur 100');
  // La lecture initiale du brouillon ne répond qu'à la demande de l'essai.
  let release: () => void = () => {};
  const slowRead = async () => {
    const held = new Promise<void>((r) => (release = r));
    await page.route('**/brouillon', async (r) => {
      if (r.request().method() === 'GET') await held;
      await r.continue().catch(() => undefined);
    });
  };
  const open = async () => {
    const asked = page.waitForRequest((r) => r.url().endsWith('/brouillon') && r.method() === 'GET');
    await page.getByRole('button', { name: 'Évaluer une bouteille' }).click();
  await page.getByLabel('Bouteille de la collection').fill('sylve');
    await page.getByTestId('recherche-evaluation').getByRole('button', { name: '★ Évaluer' }).first().click();
    await asked;
  };
  await page.goto('/gestion/mes-degustations');
  await expect(page.getByTestId('historique-evaluations').locator('li').first()).toBeVisible();
  await slowRead();
  await open();
  await score.fill('64');
  await quick.getByRole('button', { name: 'Fermer' }).click();
  await expect(quick).toHaveCount(0);
  release();
  await page.unroute('**/brouillon');
  await page.reload();
  await expect(waiting).toBeVisible();

  // Brouillon existant, lecture encore en attente : « Annuler » le supprime vraiment.
  await slowRead();
  await open();
  await quick.getByRole('button', { name: 'Annuler' }).click();
  await expect(quick).toHaveCount(0);
  release();
  await page.unroute('**/brouillon');
  await page.reload();
  await expect(page.getByTestId('historique-evaluations').locator('li').first()).toBeVisible();
  await expect(waiting).toHaveCount(0);

  // Réseau coupé : ni la fermeture ni l'abandon ne passent sous silence.
  // La lecture demandée à l'ouverture répond « aucun brouillon » après l'échec : elle ne vaut pas confirmation.
  const late = new Promise<void>((r) => (release = r));
  await page.route('**/brouillon', async (r) => {
    if (r.request().method() !== 'GET') return r.abort();
    await late;
    await r.continue().catch(() => undefined);
  });
  await open();
  await score.fill('65');
  await quick.getByRole('button', { name: 'Fermer' }).click();
  await expect(quick.getByRole('alert')).toContainText('n’a pas pu être gardée');
  const read = page.waitForResponse((r) => r.url().endsWith('/brouillon') && r.request().method() === 'GET');
  release();
  await (await read).finished();
  await quick.getByRole('button', { name: 'Annuler' }).click();
  await expect(quick.getByRole('alert')).toContainText('n’a pas pu être confirmé');
  await expect(score).toHaveValue('65');
  await page.unroute('**/brouillon');
  await quick.getByRole('button', { name: 'Annuler' }).click();
  await expect(quick).toHaveCount(0);
  await page.reload();
  await expect(page.getByTestId('historique-evaluations').locator('li').first()).toBeVisible();
  await expect(waiting).toHaveCount(0);
});
