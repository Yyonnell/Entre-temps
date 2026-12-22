import { expect, test, type Browser, type Page } from '@playwright/test';
import { ADMIN_STATE } from './support';

const NAME = 'E2E Rhum fictif 10 ans';

async function adminPage(browser: Browser, baseURL: string): Promise<Page> {
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  page.on('dialog', (dialog) => void dialog.accept());
  await page.goto('/gestion/collection');
  await expect(page.getByRole('heading', { name: 'Collection' })).toBeVisible();
  return page;
}

async function shot(page: Page, name: string, fullPage = true) {
  await page.waitForFunction(() => Array.from(document.images).every((i) => i.complete));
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
    await page.getByRole('button', { name: '+ Ajouter' }).click();
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('rhum');
    await editor.getByLabel('Nom *').fill(NAME);
    await editor.getByLabel('Marque').fill('Anse fictive');
    await editor.getByLabel('Degré (% vol.)').fill('41.5');
    await editor.getByText('Informations avancées').click();
    await editor.locator('#ax-fruite').selectOption('3');
    await editor.locator('#ax-fume').selectOption('0');
    await editor.getByLabel(/Publier sur la carte/).check();
    await shot(page, 'admin-saisie');
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByRole('status')).toContainText(`« ${NAME} » est enregistrée`);
    await expect(rows).toHaveCount(before + 1);

    // Même référence : refusée sauf confirmation explicite.
    await page.getByRole('button', { name: '+ Ajouter' }).click();
    const again = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await again.getByLabel('Catégorie *').selectOption('rhum');
    await again.getByLabel('Nom *').fill(NAME.toUpperCase());
    await again.getByLabel('Marque').fill('Anse fictive');
    await again.getByLabel('Degré (% vol.)').fill('41.5');
    await again.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(again.getByTestId('duplicates')).toContainText('Référence identique déjà présente');
    await expect(again.getByRole('button', { name: 'Enregistrer quand même' })).toBeVisible();
    await again.getByRole('button', { name: 'Annuler' }).click();
    await expect(rows).toHaveCount(before + 1);

    // Fiche invité enrichie : évaluation privée.
    await rows.filter({ hasText: NAME }).getByRole('button', { name: new RegExp(NAME) }).click();
    const panel = page.getByTestId('private-panel');
    await expect(panel).toBeVisible();
    await panel.getByLabel('Note sur 100').fill('88');
    await panel.getByLabel('Commentaire').fill('Avis fictif E2E');
    await panel.getByRole('button', { name: 'Enregistrer l’évaluation' }).click();
    await expect(panel).toContainText('88/100');
    await shot(page, 'admin-fiche-privee');
    await page.keyboard.press('Escape');

    // Aperçu invité : la référence est là, l'évaluation privée non (réglages masqués par défaut).
    await page.getByRole('link', { name: 'Plus' }).click();
    await page.getByRole('button', { name: 'Voir la carte comme un invité' }).click();
    const preview = page.getByRole('dialog', { name: 'Aperçu de la carte' });
    await expect(preview.locator('article.bottle').filter({ hasText: NAME })).toHaveCount(1);
    await expect(preview).not.toContainText('Avis fictif E2E');
    await shot(page, 'admin-apercu');
    await preview.getByRole('button', { name: 'Fermer l’aperçu' }).click();
    await shot(page, 'admin-plus');

    // Terminer, annuler dans les 10 secondes, puis terminer pour de bon.
    await page.getByRole('link', { name: 'Collection' }).click();
    const row = rows.filter({ hasText: NAME });
    await row.getByLabel(`Actions pour ${NAME}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(page.getByRole('status')).toContainText('retirée de la carte');
    await expect(rows.filter({ hasText: NAME })).toHaveCount(0);
    await page.getByRole('status').getByRole('button', { name: 'Annuler' }).click();
    await expect(rows.filter({ hasText: NAME })).toHaveCount(1);
    await row.getByLabel(`Actions pour ${NAME}`).click();
    await row.getByRole('button', { name: 'Marquer terminée' }).click();
    await expect(rows.filter({ hasText: NAME })).toHaveCount(0);

    // Suppression définitive : depuis « Terminée », conséquences affichées, nom exact exigé.
    await page.getByRole('tab', { name: /Terminée/ }).click();
    await rows.filter({ hasText: NAME }).getByRole('button', { name: new RegExp(NAME) }).click();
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

test('échec d’envoi de la photo : ni doublon ni publication involontaire (recette 22.12)', async ({ browser, baseURL, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  const name = 'E2E Photo en échec';
  const page = await adminPage(browser, baseURL!);
  const rows = page.getByTestId('collection-row');
  let failures = 1;
  await page.route('**/gestion/api/collection/bottles/*/photo', (route) => (failures-- > 0 ? route.fulfill({ status: 500, body: '{}' }) : route.continue()));

  await page.getByRole('button', { name: '+ Ajouter' }).click();
  const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
  await editor.locator('input[type="file"]').setInputFiles('tests/fixtures/gps-fictif.jpg');
  await editor.getByLabel('Catégorie *').selectOption('gin');
  await editor.getByLabel('Nom *').fill(name);
  await editor.getByLabel(/Publier sur la carte/).check();
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(editor).toContainText('sans publication');

  // Nouvelle tentative : la même fiche est complétée, puis publiée.
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
  await expect(rows.filter({ hasText: name })).toHaveCount(1);

  const row = rows.filter({ hasText: name });
  await row.getByLabel(`Actions pour ${name}`).click();
  await row.getByRole('button', { name: 'Marquer terminée' }).click();
  await expect(rows.filter({ hasText: name })).toHaveCount(0);
});

test.describe('Collection de Lionel sur téléphone (1b-B)', () => {
  test.skip(({ isMobile }) => !isMobile, 'Parcours téléphone');
  test.use({ storageState: ADMIN_STATE });

  test('ajouter avec photo, modifier, évaluer, sans débordement horizontal', async ({ page }, testInfo) => {
    const name = `E2E Gin mobile ${testInfo.project.name}`;
    page.on('dialog', (dialog) => void dialog.accept());
    await page.goto('/gestion/collection');
    await expect(page.getByRole('heading', { name: 'Collection' })).toBeVisible();
    const rows = page.getByTestId('collection-row');
    await expect(rows.first()).toBeVisible();
    const noOverflow = async () =>
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
    await noOverflow();

    // Ajout : photo, catégorie, nom suffisent.
    await page.getByRole('button', { name: '+ Ajouter' }).click();
    const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
    await editor.locator('input[type="file"]').setInputFiles('tests/fixtures/gps-fictif.jpg');
    await editor.getByLabel('Catégorie *').selectOption('gin');
    await editor.getByLabel('Nom *').fill(name);
    await noOverflow();
    await shot(page, `mobile-${testInfo.project.name}-saisie`, false);
    await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
    const row = rows.filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row).not.toContainText('Sur la carte'); // fiche incomplète : jamais publiée automatiquement

    // Modification : le degré est ajouté ensuite.
    await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Modifier' }).click();
    const edit = page.getByRole('dialog', { name: /Modifier/ });
    await edit.getByLabel('Degré (% vol.)').fill('43');
    await edit.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);

    // Évaluation depuis la fiche.
    await row.getByRole('button', { name: new RegExp(name) }).click();
    const panel = page.getByTestId('private-panel');
    await expect(panel).toBeVisible();
    await expect(page.getByText('43 %').first()).toBeVisible();
    await panel.getByLabel('Note sur 100').fill('84');
    await panel.getByRole('button', { name: 'Enregistrer l’évaluation' }).click();
    await expect(panel).toContainText('84/100');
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
