import { expect, test, type Browser, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan, leaveEditor, openAddBottle } from './support';

const NAME = 'E2E Rhum fictif 10 ans';

async function adminPage(browser: Browser, baseURL: string): Promise<Page> {
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  page.on('dialog', (dialog) => void dialog.accept());
  await page.goto('/gestion/collection');
  await expect(page.getByRole('heading', { name: 'Gérer mes bouteilles' })).toBeVisible();
  return page;
}

async function shot(page: Page, name: string, fullPage = true) {
  // Une vignette « loading=lazy » hors écran peut ne jamais se charger (WebKit) : seules les images
  // visibles dans la fenêtre doivent être complètes avant la capture.
  await page.waitForFunction(() =>
    Array.from(document.images).every((i) => {
      if (i.complete) return true;
      if (i.loading !== 'lazy') return false;
      const r = i.getBoundingClientRect();
      return r.bottom < 0 || r.top > window.innerHeight;
    }),
  );
  await page.screenshot({ path: `storage/e2e-results/${name}.png`, fullPage });
}

test.describe('Collection de Lionel (1b-B)', () => {
  test.skip(({ isMobile }) => isMobile, 'Parcours admin vérifié sur ordinateur');

  test('ajouter, doublon, évaluer, aperçu invité, terminer avec annulation, supprimer', async ({ browser, baseURL }) => {
    const page = await adminPage(browser, baseURL!);
    const rows = page.getByTestId('collection-row');
    await expect(rows.first()).toBeVisible();
    const before = await rows.count();
    expect(before).toBeGreaterThan(0);
    await shot(page, 'admin-collection');

    // Saisie manuelle : photo d'abord, essentiel, informations avancées repliées.
    await openAddBottle(page);
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('rhum');
    await editor.getByLabel('Nom *').fill(NAME);
    await editor.getByLabel('Marque').fill('Anse fictive');
    await editor.getByLabel('Degré (% vol.)').fill('41.5');
    await editor.locator('summary', { hasText: 'Profil aromatique' }).click();
    await editor.locator('#ax-fruite').selectOption('3');
    await editor.locator('#ax-fume').selectOption('0');
    await editor.getByLabel(/Visible sur la carte/).check();
    await shot(page, 'admin-saisie');
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    // Avec une photo, l'enregistrement comprend le détourage calculé sur l'appareil.
    await expect(page.locator('.toast')).toContainText(`« ${NAME} » est enregistrée`, { timeout: 30_000 });
    await expect(rows).toHaveCount(before + 1);

    // Même référence : refusée sauf confirmation explicite.
    await openAddBottle(page);
    const again = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await again.getByLabel('Catégorie *').selectOption('rhum');
    await again.getByLabel('Nom *').fill(NAME.toUpperCase());
    await again.getByLabel('Marque').fill('Anse fictive');
    await again.getByLabel('Degré (% vol.)').fill('41.5');
    await again.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(again.getByTestId('duplicates')).toContainText('Référence identique déjà présente');
    await expect(again.getByRole('button', { name: 'Enregistrer quand même' })).toBeVisible();
    await leaveEditor(again, 'Annuler');
    await expect(rows).toHaveCount(before + 1);

    // Fiche invité enrichie : évaluation privée.
    await rows.filter({ hasText: NAME }).getByRole('button', { name: new RegExp(`^(?!Évaluer |Modifier ).*${NAME}`) }).click();
    const panel = page.getByTestId('private-panel');
    await expect(panel).toBeVisible();
    // Évaluation rapide (lot 7b) : bouton « Évaluer » près du titre, panneau dédié.
    await page.getByRole('button', { name: '★ Évaluer' }).first().click();
    const quick = page.getByTestId('evaluation-rapide');
    await quick.getByLabel('Plaisir global sur 100').fill('88');
    await quick.getByRole('group', { name: 'J’ai apprécié (facultatif)' }).getByRole('button', { name: 'Fruité' }).click();
    await quick.getByRole('group', { name: 'Racheter ?' }).getByRole('button', { name: 'Oui' }).click();
    await quick.getByLabel('Impressions (facultatif)').fill('Avis fictif E2E');
    await quick.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(quick).toHaveCount(0);
    const opinions = page.getByTestId('fiche-evaluations');
    await expect(opinions).toContainText('88/100');
    await expect(opinions.getByTestId('rating-signals')).toContainText('+ Fruité');
    await shot(page, 'admin-fiche-privee');
    await page.keyboard.press('Escape');

    // Aperçu invité : la référence est là, l'évaluation privée non (réglages masqués par défaut).
    await page.goto('/gestion/parametres/visibilite');
    await page.getByRole('button', { name: 'Aperçu de la carte invité' }).click();
    const preview = page.getByRole('dialog', { name: 'Aperçu de la carte' });
    await expect(preview.locator('article.bottle').filter({ hasText: NAME })).toHaveCount(1);
    await expect(preview).not.toContainText('Avis fictif E2E');
    await shot(page, 'admin-apercu');
    await preview.getByRole('button', { name: 'Fermer l’aperçu' }).click();
    await shot(page, 'admin-plus');

    // Terminer, annuler dans les 10 secondes, puis terminer pour de bon.
    await page.goto('/gestion/collection');
    const row = rows.filter({ hasText: NAME });
    await row.getByLabel(`Actions pour ${NAME}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'retirée de la carte' })).toBeVisible();
    await expect(rows.filter({ hasText: NAME })).toHaveCount(0);
    await page.getByRole('status').filter({ hasText: 'retirée de la carte' }).getByRole('button', { name: 'Annuler' }).click();
    await expect(rows.filter({ hasText: NAME })).toHaveCount(1);
    await row.getByLabel(`Actions pour ${NAME}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(rows.filter({ hasText: NAME })).toHaveCount(0);

    // Suppression définitive : depuis « Terminée », conséquences affichées, nom exact exigé.
    await page.getByRole('tab', { name: /Terminée/ }).click();
    await rows.filter({ hasText: NAME }).getByRole('button', { name: new RegExp(`^(?!Évaluer |Modifier ).*${NAME}`) }).click();
    await panel.getByRole('button', { name: 'Supprimer définitivement…' }).click();
    await expect(panel).toContainText('1 évaluation(s)');
    const confirm = panel.getByRole('button', { name: 'Supprimer définitivement', exact: true });
    await expect(confirm).toBeDisabled();
    await panel.getByLabel(/Pour confirmer/).fill(NAME);
    await confirm.click();
    await expect(page.getByTestId('private-panel')).toHaveCount(0);
    await expect(rows.filter({ hasText: NAME })).toHaveCount(0);
  });
});

/** Ce que voit un invité, par un lien de carte neuf (aucune session d'administration). */
async function guestCatalog(browser: Browser, baseURL: string): Promise<{ name: string; photo: { thumb: string | null } }[]> {
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(artisan('card:link', 'E2E recette photo').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  const catalog = await page.evaluate(async () => (await (await fetch('/api/card/bottles', { headers: { Accept: 'application/json' } })).json()) as { bottles: unknown[] });
  await context.close();
  return catalog.bottles as { name: string; photo: { thumb: string | null } }[];
}

test.describe('Échec d’envoi de la photo (recette 22.12)', () => {
  test.skip(({ isMobile }) => isMobile, 'Parcours admin vérifié sur ordinateur');

  test('nouvelle fiche : ni doublon ni publication avant la photo, absente puis présente sur la carte', async ({ browser, baseURL }) => {
    const name = 'E2E Photo en échec';
    const page = await adminPage(browser, baseURL!);
    const rows = page.getByTestId('collection-row');
    let failures = 1;
    await page.route('**/gestion/api/collection/bottles/*/photo', (route) => (failures-- > 0 ? route.fulfill({ status: 500, body: '{}' }) : route.continue()));

    await openAddBottle(page);
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('gin');
    await editor.getByLabel('Nom *').fill(name);
    await editor.getByLabel(/Visible sur la carte/).check();
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    // Le détourage occupe l'appareil pendant l'enregistrement : même délai que pour l'enregistrement réussi.
    await expect(editor).toContainText('sans publication', { timeout: 30_000 });
    expect((await guestCatalog(browser, baseURL!)).map((b) => b.name)).not.toContain(name);

    // Nouvelle tentative : la même fiche est complétée, puis publiée.
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`, { timeout: 30_000 });
    await expect(rows.filter({ hasText: name })).toHaveCount(1);
    const onCard = (await guestCatalog(browser, baseURL!)).find((b) => b.name === name);
    expect(onCard?.photo.thumb).toBeTruthy();

    const row = rows.filter({ hasText: name });
    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(rows.filter({ hasText: name })).toHaveCount(0);
  });

  test('fermeture après l’échec : fiche gardée non publiée, doublon détecté à la ressaisie', async ({ browser, baseURL }) => {
    const name = 'E2E Photo puis fermeture';
    const page = await adminPage(browser, baseURL!);
    const rows = page.getByTestId('collection-row');
    await page.route('**/gestion/api/collection/bottles/*/photo', (route) => route.fulfill({ status: 500, body: '{}' }));

    const add = async () => {
      await openAddBottle(page);
      const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
      await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
      await editor.getByLabel('Catégorie *').selectOption('gin');
      await editor.getByLabel('Nom *').fill(name);
      await editor.getByLabel(/Visible sur la carte/).check();
      await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
      return editor;
    };
    const editor = await add();
    await expect(editor).toContainText('reste dans la collection, non publiée', { timeout: 30_000 });
    await leaveEditor(editor, 'Fermer');

    // Après actualisation : la fiche est là, hors carte ; la ressaisir signale un doublon.
    await page.reload();
    const row = rows.filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row).not.toContainText('Sur la carte');
    expect((await guestCatalog(browser, baseURL!)).map((b) => b.name)).not.toContain(name);
    const again = await add();
    await expect(again.getByTestId('duplicates')).toContainText(name);
    await leaveEditor(again, 'Annuler');
    await expect(rows.filter({ hasText: name })).toHaveCount(1);

    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(rows.filter({ hasText: name })).toHaveCount(0);
  });

  test('remplacement sur une fiche publiée : elle reste sur la carte avec son ancienne photo', async ({ browser, baseURL }) => {
    test.setTimeout(60_000);
    const name = 'E2E Photo remplacée';
    const page = await adminPage(browser, baseURL!);
    const rows = page.getByTestId('collection-row');

    await openAddBottle(page);
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('gin');
    await editor.getByLabel('Nom *').fill(name);
    await editor.getByLabel(/Visible sur la carte/).check();
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`, { timeout: 30_000 });
    const before = (await guestCatalog(browser, baseURL!)).find((b) => b.name === name);
    expect(before?.photo.thumb).toBeTruthy();

    await page.route('**/gestion/api/collection/bottles/*/photo', (route) => route.fulfill({ status: 500, body: '{}' }));
    const row = rows.filter({ hasText: name });
    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Modifier' }).click();
    const edit = page.getByRole('dialog', { name: /Modifier/ });
    await edit.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await edit.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(edit).toContainText('toujours sur la carte, avec son ancienne photo');
    const after = (await guestCatalog(browser, baseURL!)).find((b) => b.name === name);
    expect(after?.photo.thumb).toBe(before?.photo.thumb);
    await leaveEditor(edit, 'Fermer');
    await page.reload();

    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(rows.filter({ hasText: name })).toHaveCount(0);
  });
});

test.describe('Collection de Lionel sur téléphone (1b-B)', () => {
  test.skip(({ isMobile }) => !isMobile, 'Parcours téléphone');
  test.use({ storageState: ADMIN_STATE });

  test('ajouter avec photo, modifier, évaluer, sans débordement horizontal', async ({ page }, testInfo) => {
    const name = `E2E Gin mobile ${testInfo.project.name}`;
    page.on('dialog', (dialog) => void dialog.accept());
    await page.goto('/gestion/collection');
    await expect(page.getByRole('heading', { name: 'Gérer mes bouteilles' })).toBeVisible();
    const rows = page.getByTestId('collection-row');
    await expect(rows.first()).toBeVisible();
    const noOverflow = async () =>
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    await noOverflow();

    // Ajout : photo, catégorie, nom suffisent.
    await openAddBottle(page);
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('gin');
    await editor.getByLabel('Nom *').fill(name);
    await noOverflow();
    await shot(page, `mobile-${testInfo.project.name}-saisie`, false);
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`, { timeout: 30_000 });
    const row = rows.filter({ hasText: name });
    await expect(row).toHaveCount(1);
    // Lot 8a (accord de Lionel du 27.12) : une nouvelle bouteille est visible sur la carte dès l'enregistrement réussi.
    await expect(row).toContainText('Sur la carte');

    // Modification : le degré est ajouté ensuite.
    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Modifier' }).click();
    const edit = page.getByRole('dialog', { name: /Modifier/ });
    await edit.getByLabel('Degré (% vol.)').fill('43');
    await edit.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`);

    // Évaluation depuis la fiche.
    await row.getByRole('button', { name: new RegExp(`^(?!Évaluer |Modifier ).*${name}`) }).click();
    const panel = page.getByTestId('private-panel');
    await expect(panel).toBeVisible();
    await expect(page.getByText('43 %').first()).toBeVisible();
    await page.getByRole('button', { name: '★ Évaluer' }).first().click();
    const quick = page.getByTestId('evaluation-rapide');
    await quick.getByLabel('Plaisir global sur 100').fill('84');
    await quick.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByTestId('fiche-evaluations')).toContainText('84/100');
    await noOverflow();
    await shot(page, `mobile-${testInfo.project.name}-fiche`, false);

    // Rangement : la bouteille d'essai quitte la carte (les autres tests comptent les références).
    await page.getByRole('button', { name: 'Fermer la fiche' }).click();
    await expect(panel).toHaveCount(0);
    const finish = row.getByRole('button', { name: 'Marquer terminée' });
    if (!(await finish.isVisible())) await row.getByLabel(`Actions pour ${name}`).click(); // menu resté ouvert après « Modifier »
    await finish.click();
    await expect(rows.filter({ hasText: name })).toHaveCount(0);
  });
});
