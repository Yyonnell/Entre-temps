import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan, editorAction } from './support';

/** Lot 8a (mandat du 27.12) : formulaire Ajouter réorganisé, visibilité par défaut à la création seulement. */
test.use({ storageState: ADMIN_STATE });

async function openAdd(page: Page) {
  await page.goto('/gestion/collection?ajouter=1');
  const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
  await expect(editor).toBeVisible();
  return editor;
}

test('photo et identification en tête, le reste replié, sans doublon de champ', async ({ page }) => {
  const editor = await openAdd(page);
  await expect(editor.locator('legend')).toHaveText(['Photo', 'Analyse par l’IA (facultative)', 'Identification', 'Histoire ou anecdote']);
  for (const label of ['Nom *', 'Catégorie *', 'Marque', 'Distillerie', 'Pays', 'Région', 'Degré (% vol.)', 'Âge en années', /^Mention d’âge/])
    await expect(editor.getByLabel(label, { exact: typeof label === 'string' })).toBeVisible();
  await expect(editor.locator('details > summary')).toHaveText([
    'Description',
    'Nez, bouche, finale',
    'Signature et profil aromatique',
    'Détails techniques',
    'Sources et fiabilité',
  ]);
  await expect(editor.locator('details[open]')).toHaveCount(0);
  // Aucun champ en double (chaque identifiant de saisie est unique).
  const ids = await editor.locator('[id^="f-"]').evaluateAll((els) => els.map((e) => e.id));
  expect(new Set(ids).size).toBe(ids.length);
  // Toutes les données avancées restent saisissables.
  await editor.getByText('Détails techniques').click();
  for (const label of ['Producteur', 'Embouteilleur', 'Code pays (ISO, ex. FR)', 'Millésime', 'Contenance (ml)', 'Édition', 'Lot (batch)', 'Fût'])
    await expect(editor.getByLabel(label, { exact: true })).toBeVisible();
  // Création : visible sur la carte par défaut, modifiable avant l'enregistrement.
  const visible = editor.getByLabel(/Visible sur la carte/);
  await expect(visible).toBeChecked();
  await visible.uncheck();
  await expect(visible).not.toBeChecked();
});

test('code pays déduit sans écraser une saisie manuelle ; âge et mention cohérents, XO conservé', async ({ page }) => {
  const editor = await openAdd(page);
  await editor.getByText('Détails techniques').click();
  const code = editor.getByLabel('Code pays (ISO, ex. FR)');
  await editor.getByLabel('Pays', { exact: true }).fill('Écosse');
  await expect(code).toHaveValue('GB');
  await editor.getByLabel('Pays', { exact: true }).fill('Caraïbes');
  await expect(code).toHaveValue(''); // code déduit devenu obsolète : effacé, rien d'inventé
  await editor.getByLabel('Pays', { exact: true }).fill('Écosse');
  await expect(code).toHaveValue('GB');
  await code.fill('jp');
  await expect(code).toHaveValue('JP');
  await editor.getByLabel('Pays', { exact: true }).fill('France');
  await expect(code).toHaveValue('JP'); // saisie manuelle prioritaire

  const age = editor.getByLabel('Âge en années');
  const mention = editor.getByLabel(/^Mention d’âge/);
  // Frappe progressive : l'âge déduit suit la mention, puis disparaît avec NAS.
  await mention.pressSequentially('12 ans');
  await expect(age).toHaveValue('12');
  await mention.fill('');
  await mention.pressSequentially('NAS');
  await expect(age).toHaveValue('');
  await mention.fill('');
  await age.fill('12');
  await expect(mention).toHaveValue('12 ans');
  await mention.fill('XO');
  await age.fill('15');
  await expect(mention).toHaveValue('XO');
  await expect(editor.getByTestId('age-incoherent')).toHaveCount(0);
  await mention.fill('12 ans');
  await expect(editor.getByTestId('age-incoherent')).toContainText('ne concordent pas');
  await expect(age).toHaveValue('15'); // signalé, jamais corrigé d'office
});

test('saisie en série : la provenance des valeurs déduites repart à zéro', async ({ page }, testInfo) => {
  const editor = await openAdd(page);
  await editor.getByLabel('Catégorie *').selectOption('gin');
  await editor.getByLabel('Nom *').fill(`E2E Série ${testInfo.project.name} ${Date.now()}`);
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByText('Détails techniques').click();
  await editor.getByLabel('Code pays (ISO, ex. FR)').fill('JP');
  await editorAction(editor, 'Enregistrer et ajouter la suivante');
  await expect(editor.getByLabel('Nom *')).toHaveValue('');
  if (!(await editor.getByLabel('Code pays (ISO, ex. FR)').isVisible())) await editor.getByText('Détails techniques').click();
  await editor.getByLabel('Pays', { exact: true }).fill('France');
  await expect(editor.getByLabel('Code pays (ISO, ex. FR)')).toHaveValue('FR');
});

test('nouvelle bouteille visible après enregistrement réussi ; fiche existante jamais republiée', async ({ page }, testInfo) => {
  const name = `E2E Ajout visible ${testInfo.project.name} ${Date.now()}`;
  const editor = await openAdd(page);
  await editor.locator('input[type="file"]').setInputFiles('tests/fixtures/gps-fictif.jpg');
  await expect(editor.getByAltText('Aperçu de la photo choisie')).toBeVisible();
  await editor.getByLabel('Catégorie *').selectOption('gin');
  await editor.getByLabel('Nom *').fill(name);
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  // Avec une photo, l'enregistrement comprend le détourage calculé sur l'appareil.
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`, { timeout: 30_000 });
  const row = page.getByTestId('collection-row').filter({ hasText: name });
  await expect(row).toContainText('Sur la carte');

  // Une fiche existante retirée de la carte : une modification ultérieure ne la republie pas.
  const modify = async () => {
    if (!(await row.getByRole('button', { name: 'Modifier' }).isVisible())) await row.getByLabel(`Actions pour ${name}`).click();
    await row.getByRole('button', { name: 'Modifier' }).click();
    return page.getByRole('dialog', { name: /Modifier/ });
  };
  let edit = await modify();
  await expect(edit.getByLabel(/Visible sur la carte/)).toBeChecked();
  await edit.getByLabel(/Visible sur la carte/).uncheck();
  await edit.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(edit).toHaveCount(0);
  await expect(row).not.toContainText('Sur la carte');
  edit = await modify();
  await expect(edit.getByLabel(/Visible sur la carte/)).not.toBeChecked();
  await edit.getByLabel('Degré (% vol.)').fill('44');
  await edit.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
  await expect(row).not.toContainText('Sur la carte');

  // Rangement : la bouteille d'essai est marquée terminée (les autres tests comptent les références).
  if (!(await row.getByRole('button', { name: 'Marquer terminée' }).isVisible())) await row.getByLabel(`Actions pour ${name}`).click();
  await row.getByRole('button', { name: 'Marquer terminée' }).click();
  await expect(page.getByTestId('collection-row').filter({ hasText: name })).toHaveCount(0);
});

test('ajout enregistré sans attendre : le détourage local s’applique de lui-même, sans validation', async ({ page, baseURL, isMobile }, testInfo) => {
  test.skip(isMobile, 'Calcul du modèle vérifié sur ordinateur (comme detourage-local.spec.ts)');
  test.setTimeout(120_000);
  const outside: string[] = [];
  page.on('request', (r) => {
    if (/^https?:/.test(r.url()) && new URL(r.url()).host !== new URL(baseURL ?? '').host) outside.push(r.url());
  });
  const name = `E2E Ajout détouré ${testInfo.project.name} ${Date.now()}`;
  const editor = await openAdd(page);
  await editor.locator('input[type="file"]').setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await expect(editor.getByLabel(/Détourer automatiquement/)).toBeChecked();
  await expect(editor).not.toContainText('bouteille-fictive.jpg');
  await editor.getByLabel('Catégorie *').selectOption('rhum');
  await editor.getByLabel('Nom *').fill(name);
  await editor.getByLabel(/Visible sur la carte/).uncheck(); // hors carte : les autres tests comptent les références
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée et détourée`, { timeout: 90_000 });
  await page.getByTestId('collection-row').filter({ hasText: name }).getByRole('button', { name: new RegExp(`^(?!Évaluer ).*${name}`) }).click();
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  await expect(page.locator('.editor-backdrop').getByAltText('Détourage automatique à valider')).toHaveCount(0);
  expect(outside).toEqual([]);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo $b->media()->where("is_primary", true)->where("needs_owner_review", false)->where("has_alpha", true)->count() > 0 ? "detouree" : "non";`);
  expect(String(out)).toContain('detouree');
});
