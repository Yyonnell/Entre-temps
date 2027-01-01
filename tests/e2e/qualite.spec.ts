import { expect, test } from '@playwright/test';
import { ADMIN_STATE, openAddBottle, sectionLink, editorAction } from './support';

/** Lot 5b : contrôle qualité des fiches, sans IA, en lecture seule, accessible discrètement depuis Collection. */
test.use({ storageState: ADMIN_STATE });

test('contrôle qualité : bilan, filtre par point, fiche ouvrable', async ({ page }) => {
  await page.goto('/gestion');
  await page.getByRole('link', { name: 'Contrôle qualité' }).click();
  await expect(page.getByRole('heading', { name: 'Contrôle qualité', level: 1 })).toBeVisible();
  await expect(page.getByTestId('quality-summary')).toContainText('Sans anomalie');

  const items = page.getByTestId('quality-item');
  if (await items.count()) {
    await page.getByText('Filtres', { exact: true }).click();
    const select = page.getByLabel('Point signalé');
    const first = await select.locator('option').nth(1).getAttribute('value');
    await select.selectOption(first!);
    const label = (await select.locator('option').nth(1).innerText()).split(' (')[0];
    await expect(items.first()).toContainText(label);
    await page.screenshot({ path: `storage/e2e-results/qualite-${test.info().project.name}.png`, fullPage: true });
    const link = items.first().getByRole('link');
    const name = (await link.innerText()).trim();
    await link.click();
    await expect(page.getByRole('dialog')).toContainText(name);
    // Lot 5d : la fiche privée reprend le même point dans son bandeau qualité.
    await expect(page.getByTestId('fiche-quality')).toContainText(label);
  }
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('ajout réel : contrôle qualité affiché après « ajouter la suivante » et après fermeture, sans bloquer', async ({ page }, testInfo) => {
  const name = `E2E Qualité ${testInfo.project.name} ${Date.now()}`;
  await openAddBottle(page);
  const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
  await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/fixtures/gps-fictif.jpg');
  await editor.getByLabel('Catégorie *').selectOption('rhum');
  await editor.getByLabel('Nom *').fill(name);
  // Hors carte : les autres tests comptent les références publiées (lot 8a : visible par défaut à la création).
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editorAction(editor, 'Enregistrer et ajouter la suivante');

  // L'éditeur reste ouvert pour la suivante et montre le contrôle de la bouteille enregistrée.
  const inEditor = editor.getByTestId('fiche-quality');
  await expect(inEditor).toContainText(`Contrôle qualité de « ${name} »`);
  await expect(inEditor).toContainText('Identité incomplète');
  await expect(editor.getByLabel('Nom *')).toHaveValue('');

  // Après fermeture, la collection garde le contrôle, avec accès direct à la fiche.
  await editor.getByRole('button', { name: 'Fermer' }).click();
  const inCollection = page.getByTestId('fiche-quality');
  await expect(inCollection).toContainText(`Contrôle qualité de « ${name} »`);
  await expect(inCollection).toContainText('Identité incomplète');
  await inCollection.getByRole('button', { name: 'Ouvrir la fiche' }).click();
  await expect(page.getByTestId('private-panel').getByTestId('fiche-quality')).toContainText('Identité incomplète');
});

test('gestion : quatre rubriques, anciennes adresses conservées (lot 6b)', async ({ page }, testInfo) => {
  await page.goto('/gestion/collection');
  // Lot 8a : menu en tête sur ordinateur, barre fixe sur smartphone.
  if (testInfo.project.name === 'desktop')
    await expect(page.getByRole('navigation', { name: 'Gestion' }).getByRole('link')).toHaveText(['Ma carte', 'Dégustations', 'Mon sommelier', 'Paramètres']);
  else
    await expect(page.getByRole('navigation', { name: 'Navigation principale' }).getByRole('link')).toHaveText(['Accueil', 'Ma carte', 'Dégustations', 'Sommelier', 'Plus']);
  await (await sectionLink(page, 'Paramètres')).click();
  await expect(page.getByRole('heading', { name: 'Paramètres', level: 1 })).toBeVisible();
  // Réglages avancés sur leur propre page.
  await expect(page.getByRole('link', { name: /^Sauvegarde/ })).toHaveCount(0);
  // Mandat du 28.12 : « Accès et QR » quitte les Paramètres (menu principal) ; les rubriques reviennent à l'accueil.
  await expect(page.getByRole('link', { name: /^Accès et QR/ })).toHaveCount(0);
  for (const path of ['collection', 'statistiques', 'degustations', 'avis', 'acces', 'qualite', 'parametres']) {
    await page.goto(`/gestion/${path}`);
    await expect(page.locator('.admin-wrap a').filter({ hasText: /^‹ / })).toHaveText(['‹ Espace de gestion']);
  }
  await page.getByRole('link', { name: '‹ Espace de gestion' }).click();
  await expect(page).toHaveURL(/\/gestion$/);
  // Anciennes adresses : toujours servies, dans la bonne rubrique.
  await page.goto('/gestion/plus');
  await expect(page.getByRole('heading', { name: 'Paramètres', level: 1 })).toBeVisible();
  await expect(await sectionLink(page, 'Paramètres')).toHaveAttribute('aria-current', 'page');
  await page.goto('/gestion/conseils');
  await expect(page.getByRole('heading', { name: 'Mon sommelier', level: 1 })).toBeVisible();
  await page.goto('/gestion/qualite');
  await expect(await sectionLink(page, 'Ma carte')).toHaveAttribute('aria-current', 'page');
  await expect(page.getByRole('link', { name: '‹ Espace de gestion' })).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('gestion : accueil en cinq tuiles, l’ajout en tête et liens compacts, le logo y ramène, aucun accès perdu (mandats du 27.12)', async ({ page }) => {
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: 'L’Entre-Temps — Accueil' }).click();
  await expect(page).toHaveURL(/\/gestion$/);
  const home = page.locator('.home');
  // Mandat ergonomie du 27.12 (option B) : quatre grandes tuiles, puis des liens compacts dans l'ordre validé.
  const main = home.getByRole('navigation', { name: 'Accès principaux' }).getByRole('link');
  await expect(main).toHaveCount(5);
  for (const [i, name] of ['Ma carte', 'Gérer mes bouteilles', 'Mes dégustations', 'Dégustations organisées', 'Mon sommelier'].entries()) await expect(main.nth(i)).toContainText(name);
  const links = home.getByRole('navigation', { name: 'Autres rubriques' }).getByRole('link');
  await expect(links).toContainText(['Statistiques', 'Avis des invités', 'Accès à la carte invités', 'Contrôle qualité', 'Paramètres']);
  // Les fonctions techniques restent accessibles depuis Paramètres.
  await links.filter({ hasText: 'Paramètres' }).click();
  for (const href of ['/gestion/ia', '/gestion/invites', '/gestion/securite']) await expect(page.locator(`main a[href="${href}"]`).first()).toBeVisible();
  await page.getByRole('link', { name: /^Paramètres avancés/ }).click();
  for (const href of ['/gestion/imports', '/gestion/sauvegarde']) await expect(page.locator(`main a[href="${href}"]`).first()).toBeVisible();
  await page.goto('/gestion');
  // Deux colonnes sur smartphone, sans débordement.
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await page.screenshot({ path: `storage/e2e-results/accueil-${test.info().project.name}.png`, fullPage: true });
  // « Ajouter » ouvre directement la saisie d'une nouvelle bouteille.
  await home.getByRole('link', { name: '+ Ajouter une bouteille' }).click();
  await expect(page).toHaveURL(/\/gestion\/collection$/);
  await expect(page.getByRole('dialog', { name: 'Ajouter une bouteille' })).toBeVisible();
});

test('actions qualité (lot 6g) : estimation du coût avant validation, sans envoi', async ({ page }) => {
  await page.goto('/gestion');
  await page.getByRole('link', { name: 'Contrôle qualité' }).click();
  const items = page.getByTestId('quality-item');
  await expect(page.getByTestId('quality-summary')).toBeVisible();
  test.skip((await items.count()) === 0, 'aucune fiche signalée');
  await items.first().getByRole('checkbox').check();
  await page.getByRole('region', { name: 'Sélection' }).getByRole('button', { name: /^Choisir une action/ }).click();
  await page.getByRole('radio', { name: /^Vérifier/ }).check();
  const est = page.getByTestId('estimation');
  await expect(est).toContainText('Coût estimé · 1 fiche');
  await expect(est).toContainText('CHF');
  await page.getByRole('button', { name: '‹ Contrôle qualité' }).click();
  await expect(est).toHaveCount(0);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
