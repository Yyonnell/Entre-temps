import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Décision 0078 : ajout par deux photos. Le moteur est toujours intercepté : aucun appel réel, photos fictives. */
test.use({ storageState: ADMIN_STATE });

const READING = {
  fields: [
    { field: 'name', value: 'Rhum Fictif Lu', origin: 'etiquette', confidence: 0.9 },
    { field: 'abv', value: 43.5, origin: 'etiquette', confidence: 0.9 },
    { field: 'cask', value: 'Fût de tokay', origin: 'page', confidence: 0.9 },
    { field: 'country', value: 'France', origin: 'deduit', confidence: 0.5 },
  ],
  category: 'rhum',
  subcategory: null,
  candidates: [] as string[],
  story: { title: null, text: 'La distillerie fictive a rouvert en 1987.', origin: 'page' },
  page: { url: 'https://exemple-fictif.ch/rhum', site: 'exemple-fictif.ch' },
  page_message: null as string | null,
  message: null as string | null,
};

async function open(page: Page, active = true, web = false, cutout = false) {
  // Détourage refusé sur cet appareil : le modèle n'est pas téléchargé pendant ces essais.
  if (!cutout) await page.addInitScript(() => localStorage.setItem('et.gestion.detourage-auto', '0'));
  await page.route('**/gestion/api/ia-directe', (r) =>
    r.fulfill({ json: active ? { active: true, web, status: 'disponible', message: 'Prêt.', remaining_chf: 4.5 } : { active: false, status: 'recette', message: 'L’IA est fermée pour vous.', remaining_chf: 4.5 } }),
  );
  await page.goto('/gestion/collection?ajouter=1');
  const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
  await expect(editor).toBeVisible();
  return editor;
}

test('deux photos et une page : une analyse préremplit la fiche, sans toucher à la saisie, puis l’enregistre avec ses origines', async ({ page }, testInfo) => {
  const name = `Rhum Fictif Lu ${testInfo.project.name} ${Date.now()}`;
  const posts: string[] = [];
  await page.route('**/ia-directe/etiquettes', async (r) => {
    posts.push(r.request().postDataBuffer()?.toString('latin1') ?? '');
    await r.fulfill({ json: { ...READING, fields: READING.fields.map((f) => (f.field === 'name' ? { ...f, value: name } : f)) } });
  });
  const editor = await open(page);
  const assist = editor.getByTestId('lecture-photos');
  const run = assist.getByRole('button', { name: 'Analyser avec l’IA' });
  await expect(run).toBeDisabled();
  await expect(assist).toContainText('elle ne cherche pas sur Internet');
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  await assist.locator('input[type="file"]').setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await expect(assist.getByAltText('Aperçu de la contre-étiquette')).toBeVisible();
  await assist.getByLabel(/Page du producteur/).fill('https://exemple-fictif.ch/rhum');
  await editor.getByLabel('Degré (% vol.)').fill('46');
  await run.click();
  const result = assist.getByTestId('lecture-resultat');
  await expect(result).toContainText('Nom : lu sur l’étiquette');
  await expect(result).toContainText('lu sur exemple-fictif.ch');
  await expect(result).toContainText('Votre saisie est gardée : Degré');
  expect(posts).toHaveLength(1);
  for (const part of ['name="face"', 'name="dos"', 'name="lien"']) expect(posts[0]).toContain(part);

  await expect(editor.getByLabel('Nom *')).toHaveValue(name);
  await expect(editor.getByLabel('Catégorie *')).toHaveValue('rhum');
  await expect(editor.getByLabel('Degré (% vol.)')).toHaveValue('46');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('La distillerie fictive a rouvert en 1987.');
  await expect(editor.getByLabel(/J’ai vérifié cette histoire/)).not.toBeChecked();
  await page.screenshot({ path: `storage/e2e-results/ajout-ia-${testInfo.project.name}.png`, fullPage: true });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->orderBy("field")->pluck("certainty", "field"), $b->media()->where("kind", "original")->count(), $b->story_validated_at]); $b->delete();`);
  // Le degré saisi à la main n'a pas d'origine IA ; la contre-étiquette n'est pas gardée.
  expect(String(out)).toContain('[{"identity.cask":"sourced","identity.country":"estimated","identity.name":"estimated","story.text":"sourced"},1,null]');
});

test('identité ambiguë : l’hôte choisit ; IA absente ou en panne : la saisie manuelle reste entière', async ({ page }) => {
  let status = 200;
  await page.route('**/ia-directe/etiquettes', (r) =>
    r.fulfill(status === 200 ? { json: { ...READING, fields: READING.fields.slice(1), candidates: ['Rhum Fictif A', 'Rhum Fictif B'], story: null, page: null } } : { status, json: { message: 'Server Error' } }),
  );
  const editor = await open(page);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByRole('button', { name: 'Analyser avec l’IA' }).click();
  await expect(assist).toContainText('Plusieurs bouteilles sont possibles');
  await expect(assist).toContainText('aucun fait écrit à citer');
  await expect(assist).not.toContainText('gps-fictif.jpg');
  await expect(editor.getByLabel('Nom *')).toHaveValue('');
  await assist.getByRole('button', { name: 'Rhum Fictif B' }).click();
  await expect(editor.getByLabel('Nom *')).toHaveValue('Rhum Fictif B');

  status = 500;
  await assist.getByRole('button', { name: 'Relancer l’analyse' }).click();
  await expect(assist.getByRole('alert')).toContainText('votre saisie est gardée');
  await expect(editor.getByLabel('Nom *')).toHaveValue('Rhum Fictif B');

  const other = await page.context().newPage();
  const manual = await open(other, false);
  await expect(manual.getByTestId('lecture-photos')).toContainText('L’IA est fermée pour vous');
  await expect(manual.getByRole('button', { name: 'Analyser avec l’IA' })).toHaveCount(0);
  await manual.getByLabel('Nom *').fill('Saisie à la main');
  await expect(manual.getByRole('button', { name: 'Enregistrer', exact: true })).toBeEnabled();
  await other.close();
});

test('analyse lente : ce que l’hôte saisit pendant l’attente est gardé ; photo changée, réponse ignorée', async ({ page }) => {
  let release = () => {};
  let calls = 0;
  await page.route('**/ia-directe/etiquettes', async (r) => {
    calls++;
    await new Promise<void>((done) => (release = done));
    await r.fulfill({ json: READING });
  });
  const editor = await open(page);
  const face = editor.locator('input[type="file"]').first();
  await face.setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByRole('button', { name: 'Analyser avec l’IA' }).click();
  await expect.poll(() => calls).toBe(1);
  await face.setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  release();
  await expect(assist.getByRole('alert')).toContainText('Une photo a changé pendant l’analyse');
  await expect(editor.getByLabel('Nom *')).toHaveValue('');

  await assist.getByRole('button', { name: 'Analyser avec l’IA' }).click();
  await expect.poll(() => calls).toBe(2);
  await editor.getByLabel('Nom *').fill('Nom saisi pendant l’attente');
  await editor.getByLabel('Degré (% vol.)').fill('51');
  release();
  await expect(assist.getByTestId('lecture-resultat')).toContainText('Votre saisie est gardée');
  await expect(editor.getByLabel('Nom *')).toHaveValue('Nom saisi pendant l’attente');
  await expect(editor.getByLabel('Degré (% vol.)')).toHaveValue('51');
  await expect(editor.getByLabel('Catégorie *')).toHaveValue('rhum');

  // Photo changée après l'analyse : les suggestions partent, la saisie reste.
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('Fût de tokay');
  await face.setInputFiles('tests/fixtures/gps-fictif.jpg');
  await expect(assist).toContainText('les suggestions de l’analyse précédente sont retirées');
  await expect(assist.getByTestId('lecture-resultat')).toHaveCount(0);
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('');
  await expect(editor.getByLabel('Nom *')).toHaveValue('Nom saisi pendant l’attente');
  await expect(editor.getByLabel('Degré (% vol.)')).toHaveValue('51');
});

test('détourage : la bouteille détourée remplace la photo et s’enregistre avec la fiche, sans confirmation', async ({ page, isMobile }, testInfo) => {
  test.skip(isMobile, 'Calcul du modèle vérifié sur ordinateur (comme detourage-local.spec.ts)');
  test.setTimeout(120_000);
  const name = `E2E Aperçu détouré ${Date.now()}`;
  const editor = await open(page, false, false, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  // La photo choisie est réellement affichée en attendant (elle était refusée par la politique de sécurité de la page).
  await expect.poll(() => editor.getByAltText('Aperçu de la photo choisie').evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
  const cut = editor.getByAltText('Bouteille détourée');
  await expect(cut).toBeVisible({ timeout: 90_000 });
  await expect(editor.getByTestId('etat-photo')).toContainText('bouteille détourée');
  // Rognée au cadre de la bouteille : plus étroite que la photo.
  const ratio = () => cut.evaluate((i: HTMLImageElement) => i.naturalWidth / i.naturalHeight);
  await expect.poll(ratio).toBeLessThan(0.6);
  await editor.locator('fieldset').first().screenshot({ path: `storage/e2e-results/apercu-detourage-${testInfo.project.name}.png` });
  await editor.getByLabel('Nom *').fill(name);
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée et détourée.`, { timeout: 60_000 });
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([$b->media()->where("is_primary", true)->where("needs_owner_review", false)->where("has_alpha", true)->count() > 0, $b->media()->where("kind", "original")->count(), $b->media()->where("needs_owner_review", true)->count()]); $b->delete();`);
  expect(String(out)).toContain('[true,1,0]');
});

test('recherche sur plusieurs sites : la bouteille reconnue est complétée, sources citées et gardées', async ({ page }, testInfo) => {
  const name = `Rhum Fictif Web ${testInfo.project.name} ${Date.now()}`;
  await page.route('**/ia-directe/etiquettes', (r) => r.fulfill({ json: { ...READING, fields: [{ ...READING.fields[0], value: name }, READING.fields[1]], story: null, page: null } }));
  let asked: Record<string, unknown> = {};
  await page.route('**/ia-directe/recherche', (r) => {
    asked = r.request().postDataJSON() as Record<string, unknown>;
    return r.fulfill({
      json: {
        fields: [
          { field: 'cask', value: 'Fût de tokay', origin: 'page', confidence: 0.9, url: 'https://un-fictif.ch/rhum' },
          { field: 'abv', value: 40, origin: 'page', confidence: 0.9, url: 'https://un-fictif.ch/rhum' },
          { field: 'nose', value: 'Vanille et poire.', origin: 'page', confidence: 0.9, url: 'https://deux-fictif.ch/rhum' },
        ],
        story: { title: null, text: 'La distillerie fictive a rouvert en 1987.', origin: 'page', url: 'https://deux-fictif.ch/rhum' },
        sources: [
          { url: 'https://un-fictif.ch/rhum', site: 'un-fictif.ch' },
          { url: 'https://deux-fictif.ch/rhum', site: 'deux-fictif.ch' },
        ],
        message: null,
      },
    });
  });
  const editor = await open(page, true, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await expect(assist.getByLabel(/Chercher aussi la bouteille sur plusieurs sites/)).toBeChecked();
  await assist.getByRole('button', { name: 'Analyser avec l’IA' }).click();
  await expect(assist.getByTestId('sources-trouvees')).toContainText('Sites lus : un-fictif.ch, deux-fictif.ch.');
  expect(asked).toMatchObject({ name, category: 'rhum', known: { abv: 43.5 } });
  await expect(editor.getByLabel('Degré (% vol.)')).toHaveValue('43.5');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('La distillerie fictive a rouvert en 1987.');
  await assist.screenshot({ path: `storage/e2e-results/ajout-recherche-${testInfo.project.name}.png` });

  // Degré corrigé : peut-être une autre édition. Ce qu'Internet avait apporté est retiré, puis cherché de nouveau.
  await editor.getByLabel('Degré (% vol.)').fill('46');
  await expect(assist).toContainText('La bouteille a changé depuis la recherche');
  await expect(assist.getByTestId('sources-trouvees')).toHaveCount(0);
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('');
  await expect(editor.getByLabel('Nom *')).toHaveValue(name);
  await assist.getByRole('button', { name: 'Compléter avec Internet' }).click();
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('Fût de tokay');
  expect(asked).toMatchObject({ name, known: { abv: 46 } });
  // Même règle pour un repère inconnu au départ : la saisie reste, le reste d'Internet part, la relance en tient compte.
  await editor.locator('summary', { hasText: 'Détails techniques' }).click();
  await editor.getByLabel('Lot (batch)').fill('L2');
  await expect(assist).toContainText('La bouteille a changé depuis la recherche');
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('');
  await expect(editor.getByLabel('Lot (batch)')).toHaveValue('L2');
  await assist.getByRole('button', { name: 'Compléter avec Internet' }).click();
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('Fût de tokay');
  expect(asked).toMatchObject({ known: { abv: 46, batch: 'L2' } });

  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode($b->sources()->orderBy("url")->pluck("title")); $b->delete();`);
  expect(String(out)).toContain('["\\u00c9tiquette de la bouteille","deux-fictif.ch","un-fictif.ch"]');
});

test('fiche complète d’après les sites : classement, désaccords, manques, et relance ciblée', async ({ page }, testInfo) => {
  const name = `Whisky Fictif Complet ${testInfo.project.name} ${Date.now()}`;
  await page.route('**/ia-directe/etiquettes', (r) => r.fulfill({ json: { ...READING, category: 'whisky', fields: [{ ...READING.fields[0], value: name }, READING.fields[1]], story: null, page: null } }));
  const url = 'https://un-fictif.ch/whisky';
  const asked: Record<string, unknown>[] = [];
  const proof = (key: string, value: string, passage: string, site = 'un-fictif.ch', label = value) => ({ key, label, value, url: `https://${site}/a`, site, passage });
  const found = (field: string, value: string, passage: string, origin = 'page') => ({ field, value, origin, confidence: 0.9, url, passage });
  await page.route('**/ia-directe/recherche', (r) => {
    asked.push(r.request().postDataJSON() as Record<string, unknown>);
    return r.fulfill({
      json:
        asked.length === 1
          ? {
              fields: [found('country', 'Écosse', 'Scotland', 'deduit'), found('nose', 'Fruits secs et cacao.', 'dried fruit and cocoa')],
              story: { title: 'Un chai en bord de mer', text: 'Le whisky repose dans un chai de pierre.', origin: 'page', url, passage: 'rests in a stone warehouse' },
              classification: { 
                families: { value: ['fruite', 'gourmand'], proofs: [proof('fruite', 'Fruité', 'dried fruit'), proof('gourmand', 'Gourmand', 'cocoa', 'deux-fictif.ch')] },
                type_details: { value: { whisky_style: 'single_malt', cask_strength: true }, proofs: [proof('whisky_style', 'Single malt', 'single malt', 'un-fictif.ch', 'Style'), proof('cask_strength', 'Oui', 'cask strength', 'un-fictif.ch', 'Brut de fût')] },
              },
              conflicts: [
                { field: 'cask', values: [{ value: 'Fût de sherry', site: 'un-fictif.ch', url }, { value: 'Fût de bourbon', site: 'deux-fictif.ch', url }] },
                { field: 'type_details', detail: 'peat_level', label: 'Tourbe', values: [{ value: 'Non tourbé', site: 'un-fictif.ch', url }, { value: 'Tourbé', site: 'deux-fictif.ch', url }] },
              ],
              sites: [{ site: 'un-fictif.ch', state: 'lu' }, { site: 'trois-fictif.ch', state: 'refuse' }],
              sources: [{ url, site: 'un-fictif.ch' }],
              message: null,
            }
          : { fields: [found('finish', 'Longue et sèche.', 'long dry finish')], story: null, classification: { type_details: { value: { cask_strength: false, peat_level: 'heavy', non_chill_filtered: true }, proofs: [proof('cask_strength', 'Non', 'reduced', 'quatre-fictif.ch', 'Brut de fût'), proof('peat_level', 'Forte', 'peated', 'quatre-fictif.ch', 'Tourbe'), proof('non_chill_filtered', 'Oui', 'unchillfiltered', 'quatre-fictif.ch', 'Non filtré à froid')] } }, conflicts: [], sites: [{ site: 'quatre-fictif.ch', state: 'lu' }], sources: [{ url: 'https://quatre-fictif.ch/a', site: 'quatre-fictif.ch' }], message: null },
    });
  });
  const editor = await open(page, true, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByLabel(/Page du producteur/).fill('https://un-fictif.ch/whisky');
  await assist.getByRole('button', { name: 'Analyser avec l’IA' }).click();
  const report = assist.getByTestId('bilan-recherche');
  await expect(report).toContainText('Fût : les sites se contredisent. Fût de sherry (un-fictif.ch) ; Fût de bourbon (deux-fictif.ch)');
  await expect(report).toContainText('Tourbe : les sites se contredisent. Non tourbé (un-fictif.ch) ; Tourbé (deux-fictif.ch)');
  await expect(report).toContainText('Bouche, Finale');
  await expect(report).toContainText(/Détails propres au type \([^)]*Non filtré à froid/);
  await expect(report).toContainText('trois-fictif.ch (lecture refusée par le site)');
  expect(asked[0]).toMatchObject({ lien: 'https://un-fictif.ch/whisky' });
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Titre')).toHaveValue('Un chai en bord de mer');
  await expect(editor.getByLabel(/J’ai vérifié cette histoire/)).not.toBeChecked();
  await editor.locator('summary', { hasText: 'Signature et profil aromatique' }).click();
  await expect(editor.getByLabel('Gourmand', { exact: true })).toBeChecked();
  await assist.locator('summary', { hasText: 'Passages lus' }).click();
  await expect(assist.getByTestId('passages-lus')).toContainText('Familles aromatiques, Gourmand : « cocoa » deux-fictif.ch');
  await assist.screenshot({ path: `storage/e2e-results/ajout-complet-${testInfo.project.name}.png` });

  await report.getByRole('button', { name: /Chercher ce qui manque/ }).click();
  await expect(assist.getByTestId('sources-trouvees')).toContainText('un-fictif.ch, quatre-fictif.ch');
  expect(asked[1].seulement).toEqual(expect.arrayContaining(['finish', 'palate']));
  expect(asked[1].seulement).not.toContain('nose');
  expect(asked[1].seulement).not.toContain('cask');
  expect(asked[1].deja).toEqual(['un-fictif.ch', 'trois-fictif.ch']);
  await expect(report).not.toContainText('Finale');
  // Le second site contredit le premier : la valeur est retirée ; le désaccord précédent n'est pas tranché en silence.
  await expect(report).toContainText('Brut de fût : les sites se contredisent. Oui (un-fictif.ch) ; Non (quatre-fictif.ch)');
  await expect(report).toContainText('Tourbe : les sites se contredisent.');
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status')).toContainText(`« ${name} » est enregistrée`);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([$b->aromaFamilies()->count(), $b->type_details, App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->where("field", "aromas.families")->value("certainty")]); $b->delete();`);
  expect(String(out)).toContain('[2,{"whisky_style":"single_malt","non_chill_filtered":true},"estimated"]');
});
