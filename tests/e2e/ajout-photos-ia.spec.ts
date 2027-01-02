import { expect, test, type Locator, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Décision 0078 : ajout par deux photos. Le moteur est toujours intercepté : aucun appel réel, photos fictives. */
test.use({ storageState: ADMIN_STATE });

const READING = {
  fields: [
    { field: 'name', value: 'Rhum Fictif Lu', origin: 'etiquette', confidence: 0.9, passage: 'RHUM FICTIF LU', certain: false },
    { field: 'abv', value: 43.5, origin: 'etiquette', confidence: 0.95, passage: '43,5 % vol', certain: true },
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

/** Rubrique de la fiche prête : repliée tant qu'on ne l'ouvre pas. */
const unfold = (editor: Locator, title: string) => editor.locator('summary', { hasText: title }).click();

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
  const run = assist.getByRole('button', { name: 'Identifier et compléter' });
  await expect(run).toBeDisabled();
  await expect(assist).toContainText('elle ne cherche pas sur Internet');
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  await assist.locator('input[type="file"]:not([capture])').last().setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await expect(assist.getByAltText('Aperçu de la contre-étiquette')).toBeVisible();
  // Une seule photo à l'écran, sans nom de fichier ; une saisie déjà commencée survit à l'analyse.
  await expect(editor).not.toContainText('gps-fictif.jpg');
  await expect(editor.getByAltText('Aperçu de la photo choisie')).toHaveCount(1);
  await assist.locator('summary', { hasText: 'Options de recherche' }).click();
  await assist.getByLabel(/Page du producteur/).fill('https://exemple-fictif.ch/rhum');
  await page.screenshot({ path: `storage/e2e-results/ajout-etape1-${testInfo.project.name}.png` });
  await run.click();
  const result = assist.getByTestId('lecture-resultat');
  await expect(editor.getByTestId('fiche-prete')).toContainText(name);
  await expect(editor.getByTestId('fiche-prete')).toContainText('43,5 %');
  await assist.locator('summary', { hasText: 'Origine de chaque valeur' }).click();
  // Écrit en toutes lettres : confirmé. Lu avec hésitation : à vérifier. Jamais « estimé ».
  await expect(result).toContainText('Confirmé par l’étiquette : Degré (% vol.).');
  await expect(result).toContainText('Lu sur l’étiquette, à vérifier : Nom.');
  await expect(editor.getByTestId('identite-lue')).toContainText('Confirmé par l’étiquette');
  await expect(result).toContainText('« 43,5 % vol » votre étiquette');
  await expect(result).toContainText('lu sur exemple-fictif.ch');
  expect(posts).toHaveLength(1);
  for (const part of ['name="face"', 'name="dos"', 'name="lien"']) expect(posts[0]).toContain(part);

  await expect(editor.getByLabel('Nom *')).toHaveValue(name);
  await expect(editor.getByLabel('Catégorie *')).toHaveValue('rhum');
  await expect(editor.locator('.editor-fold > summary')).toContainText([/identité/i, 'Description et histoire', 'Profil aromatique', 'Détails techniques', 'Classement, mots-clés et sources']);
  await expect(editor.locator('.editor-fold[open]')).toHaveCount(0);
  await unfold(editor, 'Identité');
  await editor.getByLabel('Degré (% vol.)').fill('46');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('La distillerie fictive a rouvert en 1987.');
  await expect(editor.getByLabel(/J’ai vérifié cette histoire/)).not.toBeChecked();
  await page.screenshot({ path: `storage/e2e-results/ajout-ia-${testInfo.project.name}.png`, fullPage: true });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer la bouteille' }).click();
  await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->orderBy("field")->pluck("certainty", "field"), $b->media()->where("kind", "original")->count(), $b->media()->where("kind", "back_label")->where("guest_visible", false)->count(), $b->story_validated_at]); $b->delete();`);
  // Le degré saisi à la main n'a pas d'origine IA ; la contre-étiquette reste privée.
  expect(String(out)).toContain('[{"identity.cask":"sourced","identity.country":"estimated","identity.name":"estimated","story.text":"sourced"},1,1,null]');
});

test('identité ambiguë : l’hôte choisit ; IA absente ou en panne : la saisie manuelle reste entière', async ({ page }) => {
  let status = 200;
  await page.route('**/ia-directe/etiquettes', (r) =>
    r.fulfill(status === 200 ? { json: { ...READING, fields: READING.fields.slice(1), candidates: ['Rhum Fictif A', 'Rhum Fictif B'], story: null, page: null } } : { status, json: { message: 'Server Error' } }),
  );
  const editor = await open(page);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  await expect(assist).toContainText('Plusieurs bouteilles sont possibles');
  await expect(assist).not.toContainText('gps-fictif.jpg');
  await assist.getByRole('button', { name: 'Rhum Fictif B' }).click();
  await expect(editor.getByLabel('Nom *')).toHaveValue('Rhum Fictif B');

  status = 500;
  await editor.getByRole('button', { name: 'Changer la photo ou relancer' }).click();
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  await expect(assist.getByRole('alert')).toBeVisible();
  await expect(assist).not.toContainText('Server Error');
  await assist.getByRole('button', { name: 'Saisir à la main' }).click();
  await expect(editor.getByLabel('Nom *')).toHaveValue('Rhum Fictif B');

  const other = await page.context().newPage();
  const manual = await open(other, false);
  await expect(manual).toContainText('L’IA est fermée pour vous');
  await expect(manual.getByRole('button', { name: 'Identifier et compléter' })).toHaveCount(0);
  await manual.getByLabel('Nom *').fill('Saisie à la main');
  await expect(manual.getByRole('button', { name: 'Enregistrer', exact: true })).toBeEnabled();
  await other.close();
});

test('analyse arrêtée puis reprise : une seule demande ; photo changée, les suggestions partent et la saisie reste', async ({ page }) => {
  const release: (() => void)[] = [];
  await page.route('**/ia-directe/etiquettes', async (r) => {
    await new Promise<void>((done) => release.push(done));
    await r.fulfill({ json: READING });
  });
  const editor = await open(page);
  const face = editor.locator('input[type="file"]').first();
  await face.setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  const run = assist.getByRole('button', { name: 'Identifier et compléter' });
  await run.click();
  await expect(assist.getByTestId('recherche-etapes')).toContainText('Reconnaissance d’après les photos en cours');
  await expect.poll(() => release.length).toBe(1);
  await page.screenshot({ path: `storage/e2e-results/ajout-etape2-${test.info().project.name}.png` });
  await assist.getByRole('button', { name: 'Arrêter' }).click();
  await expect(assist).toContainText('Recherche arrêtée');

  // Reprise avant la réponse : la demande déjà partie est attendue, aucune seconde n'est payée.
  await run.click();
  await expect(assist.getByTestId('recherche-etapes')).toContainText('Reconnaissance d’après les photos en cours');
  expect(release).toHaveLength(1);
  release[0]!();
  await expect(editor.getByTestId('fiche-prete')).toContainText('Rhum Fictif Lu');
  await unfold(editor, 'Identité');
  await editor.getByLabel('Nom *').fill('Nom corrigé');
  await editor.getByLabel('Degré (% vol.)').fill('51');
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('Fût de tokay');

  await editor.getByRole('button', { name: 'Changer la photo ou relancer' }).click();
  await face.setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await expect(assist).toContainText('les suggestions de l’analyse précédente sont retirées');
  await assist.getByRole('button', { name: 'Saisir à la main' }).click();
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('');
  await expect(editor.getByLabel('Nom *')).toHaveValue('Nom corrigé');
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
  await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée et détourée.`, { timeout: 60_000 });
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([$b->media()->where("is_primary", true)->where("needs_owner_review", false)->where("has_alpha", true)->count() > 0, $b->media()->where("kind", "original")->count(), $b->media()->where("needs_owner_review", true)->count()]); $b->delete();`);
  expect(String(out)).toContain('[true,1,0]');
});

test('recherche sur plusieurs sites : la bouteille reconnue est complétée, sources citées et gardées', async ({ page }, testInfo) => {
  const name = `Rhum Fictif Web ${testInfo.project.name} ${Date.now()}`;
  await page.route('**/ia-directe/etiquettes', (r) => r.fulfill({ json: { ...READING, fields: [{ ...READING.fields[0], value: name }, READING.fields[1]], story: null, page: null } }));
  let asked: Record<string, unknown> = {};
  let calls = 0;
  await page.route('**/ia-directe/recherche', (r) => {
    const sent = r.request().postDataJSON() as Record<string, unknown>;
    calls++;
    // Seconde recherche automatique : elle ne porte que sur ce qui manque.
    if (sent.seulement) return r.fulfill({ json: { fields: [], story: null, sources: [], message: null } });
    asked = sent;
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
  await assist.locator('summary', { hasText: 'Options de recherche' }).click();
  await expect(assist.getByLabel(/Chercher aussi la bouteille sur plusieurs sites/)).toBeChecked();
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  await expect(assist.getByTestId('sources-trouvees')).toContainText('Sites lus : un-fictif.ch, deux-fictif.ch.');
  expect(asked).toMatchObject({ name, category: 'rhum', known: { abv: 43.5 } });
  // L'étiquette l'emporte sur un site qui dit autre chose, et le désaccord est montré.
  await expect(assist.getByTestId('bilan-recherche')).toContainText('Degré (% vol.) : un site contredit l’étiquette. 43.5 (votre étiquette) ; 40 (un-fictif.ch). La valeur de l’étiquette est gardée.');
  expect(calls).toBe(2); // jamais plus d'une seconde recherche
  await expect(editor.getByLabel('Degré (% vol.)')).toHaveValue('43.5');
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toHaveValue('La distillerie fictive a rouvert en 1987.');
  await assist.screenshot({ path: `storage/e2e-results/ajout-recherche-${testInfo.project.name}.png` });

  // Degré corrigé : peut-être une autre édition. Ce qu'Internet avait apporté est retiré, puis cherché de nouveau.
  await unfold(editor, 'Identité');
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
  await editor.getByRole('button', { name: 'Enregistrer la bouteille' }).click();
  await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`);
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
    // La seconde recherche, automatique, ne ramène rien : l'hôte peut la relancer.
    if (asked.length === 2) return r.fulfill({ json: { fields: [], story: null, sites: [], sources: [], message: null } });
    return r.fulfill({
      json:
        asked.length === 1
          ? {
              fields: [found('country', 'Écosse', 'Scotland', 'deduit'), found('nose', 'Fruits secs et cacao.', 'dried fruit and cocoa')],
              story: { title: 'Un chai en bord de mer', text: 'Le whisky repose dans un chai de pierre.', origin: 'page', url, passage: 'rests in a stone warehouse' },
              offer: { axes: { fruite: { value: 3, url, passage: 'dried fruit' } } },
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
  await assist.locator('summary', { hasText: 'Options de recherche' }).click();
  await assist.getByLabel(/Page du producteur/).fill('https://un-fictif.ch/whisky');
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  const report = assist.getByTestId('bilan-recherche');
  await expect(report).toContainText('Fût : les sites se contredisent. Fût de sherry (un-fictif.ch) ; Fût de bourbon (deux-fictif.ch)');
  await expect(report).toContainText('Tourbe : les sites se contredisent. Non tourbé (un-fictif.ch) ; Tourbé (deux-fictif.ch)');
  await expect(report).toContainText('Bouche, Finale');
  await expect(report).toContainText(/Détails propres au type \([^)]*Non filtré à froid/);
  await expect(assist.getByTestId('passages-lus')).toContainText('trois-fictif.ch (lecture refusée par le site)');
  expect(asked[0]).toMatchObject({ lien: 'https://un-fictif.ch/whisky' });
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Titre')).toHaveValue('Un chai en bord de mer');
  await expect(editor.getByLabel(/J’ai vérifié cette histoire/)).not.toBeChecked();
  await page.screenshot({ path: `storage/e2e-results/ajout-fiche-prete-${testInfo.project.name}.png` });
  await unfold(editor, 'Profil aromatique');
  await expect(editor.locator('#ax-fruite')).toHaveValue('3');
  await expect(editor.getByLabel('Gourmand', { exact: true })).toBeChecked();
  await assist.locator('summary', { hasText: 'Origine de chaque valeur' }).click();
  await expect(assist.getByTestId('passages-lus')).toContainText('Familles aromatiques, Gourmand : « cocoa » deux-fictif.ch');
  await assist.screenshot({ path: `storage/e2e-results/ajout-complet-${testInfo.project.name}.png` });

  await report.getByRole('button', { name: 'Compléter les infos manquantes' }).click();
  await expect(assist.getByTestId('sources-trouvees')).toContainText('un-fictif.ch, quatre-fictif.ch');
  expect(asked[1]).toMatchObject({ deja: ['un-fictif.ch', 'trois-fictif.ch'] });
  expect(asked[2].seulement).toEqual(expect.arrayContaining(['finish', 'palate']));
  expect(asked[2].seulement).not.toContain('nose');
  expect(asked[2].seulement).not.toContain('cask');
  expect(asked[2].deja).toEqual(['un-fictif.ch', 'trois-fictif.ch']);
  await expect(report).not.toContainText('Finale');
  // Le second site contredit le premier : la valeur est retirée ; le désaccord précédent n'est pas tranché en silence.
  await expect(report).toContainText('Brut de fût : les sites se contredisent. Oui (un-fictif.ch) ; Non (quatre-fictif.ch)');
  await expect(report).toContainText('Tourbe : les sites se contredisent.');
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer la bouteille' }).click();
  await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([$b->aromaFamilies()->count(), $b->type_details, App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->where("field", "aromas.families")->value("certainty")]); $b->delete();`);
  expect(String(out)).toContain('[2,{"whisky_style":"single_malt","non_chill_filtered":true},"estimated"]');
});

test('fiche existante : la recherche complète le vide, sans remplacer ce qui est écrit', async ({ page }, testInfo) => {
  const name = `Rhum Fictif Existant ${testInfo.project.name} ${Date.now()}`;
  await page.goto('/gestion/collection');
  const id = await page.evaluate(async (n) => {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
    const r = await fetch('/gestion/api/collection/bottles', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ category: 'rhum', name: n, cask: 'Mon fût' }),
    });
    return ((await r.json()) as { bottle: { id: string } }).bottle.id;
  }, name);
  await page.route('**/ia-directe/recherche', (r) =>
    r.fulfill({
      json: {
        fields: [
          { field: 'cask', value: 'Fût de tokay', origin: 'page', confidence: 0.9, url: 'https://un-fictif.ch/rhum', passage: 'fût de tokay' },
          { field: 'nose', value: 'Vanille et poire.', origin: 'page', confidence: 0.9, url: 'https://un-fictif.ch/rhum', passage: 'vanille et poire' },
        ],
        story: null,
        sites: [{ site: 'un-fictif.ch', state: 'lu' }],
        sources: [{ url: 'https://un-fictif.ch/rhum', site: 'un-fictif.ch' }],
        message: null,
      },
    }),
  );
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, web: true, status: 'disponible', message: 'Prêt.', remaining_chf: 4.5 } }));
  await page.goto(`/gestion/collection?fiche=${id}`);
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  const editor = page.locator('.editor-backdrop');
  await editor.getByRole('button', { name: 'Compléter ce qui manque' }).click();
  await expect(editor.getByTestId('sources-trouvees')).toContainText('un-fictif.ch');
  await expect(editor.getByLabel('Nez', { exact: true })).toHaveValue('Vanille et poire.');
  await expect(editor.getByLabel('Fût', { exact: true })).toHaveValue('Mon fût');
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(editor).toHaveCount(0);
  const saved = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("uuid", "${id}")->sole(); echo json_encode([$b->cask, $b->nose, App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->where("field", "tasting.nose")->value("certainty"), App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->where("field", "identity.cask")->where("certainty", "sourced")->count()]); $b->delete();`);
  expect(String(saved)).toContain('["Mon f\\u00fbt","Vanille et poire.","sourced",0]');
});

test('étiquette incomplète : le nom est demandé avant toute recherche, le type et l’âge viennent des sites, la fiche rouverte les garde', async ({ page }, testInfo) => {
  const name = `Équinoxe Fictive ${testInfo.project.name} ${Date.now()}`;
  const url = 'https://boreale-fictif.ch/equinoxe';
  await page.route('**/ia-directe/etiquettes', (r) =>
    r.fulfill({ json: { ...READING, fields: [{ field: 'abv', value: 57, origin: 'etiquette', confidence: 0.9 }, { field: 'volume_ml', value: 500, origin: 'etiquette', confidence: 0.9 }], category: null, story: null, page: null, unsure: true } }),
  );
  const asked: Record<string, unknown>[] = [];
  const found = (field: string, value: string | number, passage: string) => ({ field, value, origin: 'page', confidence: 0.9, url, passage });
  await page.route('**/ia-directe/recherche', (r) => {
    asked.push(r.request().postDataJSON() as Record<string, unknown>);
    return r.fulfill({
      json:
        asked.length === 1
          ? { fields: [], read: { category: { slug: 'rhum', name: 'Rhum', url, site: 'boreale-fictif.ch', passage: 'Rhum de la Distillerie Boréale' }, abv: { value: 57, url, passage: '57 %' } }, story: null, sites: [{ site: 'boreale-fictif.ch', state: 'lu' }], sources: [{ url, site: 'boreale-fictif.ch' }], refused: ['nose'], outcome: 'rien', message: 'Les pages lues n’ont rien donné.' }
          : { fields: [found('age_years', 19, 'Équinoxe 19 years'), found('finish', 'Longue et épicée.', 'long and spicy')], story: { title: null, text: 'La distillerie fictive domine un fjord.', origin: 'page', url, passage: 'above a fjord' }, sites: [{ site: 'deux-fictif.ch', state: 'lu' }], sources: [{ url: 'https://deux-fictif.ch/a', site: 'deux-fictif.ch' }], refused: [], outcome: 'trouve', message: null },
    });
  });
  const editor = await open(page, true, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  await expect(assist).toContainText('Bouteille non reconnue avec certitude');
  expect(asked).toHaveLength(0);
  await assist.getByLabel('Nom écrit sur l’étiquette').fill(name);
  await assist.getByRole('button', { name: 'Continuer' }).click();
  const report = assist.getByTestId('bilan-recherche');
  await expect(assist.getByTestId('sources-trouvees')).toContainText('boreale-fictif.ch, deux-fictif.ch');
  // Aucun type envoyé tant qu'il n'est pas établi ; une réponse vide laisse sa chance à la seconde recherche, une seule.
  expect(asked).toHaveLength(2);
  expect(asked[0]).toMatchObject({ name, category: null, known: { abv: 57, volume_ml: 500 } });
  expect(asked[1]).toMatchObject({ category: 'rhum' });
  expect(asked[1]!.seulement).toEqual(expect.arrayContaining(['nose', 'age_years', 'vintage']));
  await expect(editor.getByLabel('Catégorie *')).toHaveValue('rhum');
  await expect(report).toContainText('Proposé sans preuve suffisante, donc écarté : Nez');
  await expect(report).not.toContainText('Type à confirmer');
  await expect(assist).not.toContainText('n’ont rien donné');
  await assist.screenshot({ path: `storage/e2e-results/ajout-equinoxe-${testInfo.project.name}.png` });
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer la bouteille' }).click();
  await expect(page.locator('.toast')).toContainText(`« ${name} » est enregistrée`);
  const id = String(artisan('tinker', `--execute=echo App\\Models\\Bottle::query()->where("name", "${name}")->sole()->uuid;`)).trim();
  await page.goto(`/gestion/collection?fiche=${id}`);
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  const again = page.locator('.editor-backdrop');
  await expect(again.getByLabel('Finale', { exact: true })).toHaveValue('Longue et épicée.');
  await expect(again.getByLabel('Catégorie *')).toHaveValue('rhum');
  await expect(again.getByLabel(/J’ai vérifié cette histoire/)).not.toBeChecked();
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("uuid", "${id}")->sole(); echo json_encode([$b->age_years, $b->volume_ml, App\\Models\\FieldProvenance::query()->where("bottle_id", $b->id)->whereIn("field", ["identity.category", "tasting.finish"])->orderBy("field")->pluck("certainty", "field")]); $b->delete();`);
  expect(String(out)).toContain('[19,500,{"identity.category":"sourced","tasting.finish":"sourced"}]');
});

test('réponses plus rapides que l’affichage : la seconde recherche garde ce que la première a rempli', async ({ page }) => {
  // Les suites d'un affichage sont retardées, comme sur un appareil chargé : les réponses arrivent avant elles.
  await page.addInitScript(() => {
    const send = MessagePort.prototype.postMessage;
    MessagePort.prototype.postMessage = function (this: MessagePort, ...args: unknown[]) {
      setTimeout(() => (send as (...a: unknown[]) => void).apply(this, args), 400);
    } as typeof send;
  });
  await page.route('**/ia-directe/etiquettes', (r) => r.fulfill({ json: { ...READING, story: null, page: null } }));
  const url = 'https://un-fictif.ch/whisky';
  let searches = 0;
  await page.route('**/ia-directe/recherche', async (r) => {
    searches++;
    const again = searches > 1;
    // Chaque réponse tombe entre un affichage et ses suites.
    await new Promise((done) => setTimeout(done, again ? 400 : 600));
    if (again) return r.fulfill({ json: { fields: [], story: null, sites: [], sources: [], message: null } });
    return r.fulfill({
      json: {
        fields: [{ field: 'nose', value: 'Fruits secs et cacao.', origin: 'page', confidence: 0.9, url, passage: 'dried fruit' }],
        story: { title: 'Un chai en bord de mer', text: 'Le whisky repose dans un chai de pierre.', origin: 'page', url, passage: 'rests in a stone warehouse' },
        sites: [{ site: 'un-fictif.ch', state: 'lu' }],
        sources: [{ url, site: 'un-fictif.ch' }],
        message: null,
      },
    });
  });
  const editor = await open(page, true, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/fixtures/gps-fictif.jpg');
  await editor.getByTestId('lecture-photos').getByRole('button', { name: 'Identifier et compléter' }).click();
  await expect(editor.getByTestId('bilan-recherche')).toBeVisible();
  await expect.poll(() => searches).toBe(2);
  await expect(editor.getByRole('button', { name: 'Enregistrer la bouteille' })).toBeVisible();
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Titre')).toHaveValue('Un chai en bord de mer');
  await expect(editor.getByLabel('Nez')).toHaveValue('Fruits secs et cacao.');
});

test('photo du producteur : montrée à côté de la mienne, confirmée en cas de doute, et la mienne reste si elle échoue', async ({ page }, testInfo) => {
  const name = `Rhum Fictif Producteur ${testInfo.project.name} ${Date.now()}`;
  const url = 'https://maison-fictive.ch/rhum';
  await page.route('**/ia-directe/etiquettes', (r) => r.fulfill({ json: { ...READING, fields: [{ ...READING.fields[0], value: name }, READING.fields[1]], story: null, page: null } }));
  await page.route('**/conseils/offre/image/**', (r) => r.fulfill({ path: 'tests/e2e/fixtures/bouteille-fictive.jpg' }));
  await page.route('**/ia-directe/recherche', (r) =>
    r.fulfill({
      json: {
        fields: [], story: null, sites: [{ site: 'maison-fictive.ch', state: 'lu' }], sources: [{ url, site: 'maison-fictive.ch' }], message: null, outcome: 'trouve',
        photos: [{ token: 'a'.repeat(40), preview: '/gestion/api/conseils/offre/image/fictif', site: 'maison-fictive.ch', page: url, name, unsure: ['contenance'], rights: null, sure: false }],
      },
    }),
  );
  const asked: unknown[] = [];
  await page.route('**/photo/source', (r) => {
    asked.push(r.request().postDataJSON());
    return r.fulfill({ status: 422, json: { errors: { token: ['La photo de ce site n’a pas pu être lue : la vôtre est gardée.'] } } });
  });
  const editor = await open(page, true, true);
  await editor.locator('input[type="file"]').first().setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  const assist = editor.getByTestId('lecture-photos');
  await assist.getByRole('button', { name: 'Identifier et compléter' }).click();
  const offer = assist.getByTestId('photo-source');
  await offer.locator('summary').click();
  await expect(offer).toContainText('À comparer vous-même : contenance. Le site ne publie pas de droit de réutilisation.');
  // Rien ne se choisit seul dans le doute.
  const use = offer.getByRole('checkbox', { name: /Utiliser cette photo/ });
  await expect(use).not.toBeChecked();
  await use.check();
  await offer.screenshot({ path: `storage/e2e-results/ajout-photo-source-${testInfo.project.name}.png` });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer la bouteille' }).click();
  await expect(page.locator('.toast')).toContainText('la vôtre reste en place');
  expect(asked).toEqual([{ token: 'a'.repeat(40), confirmed: true }]);
  const out = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("name", "${name}")->sole(); echo json_encode([$b->media()->where("is_primary", true)->count(), $b->media()->where("is_reference", true)->count()]); $b->delete();`);
  expect(String(out)).toContain('[3,0]');
});
