import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, sectionLink } from './support';

const OFFER = 'Nom de la bouteille ou lien marchand';
/** Une offre analysée se replie en résumé (direction artistique du 01.01) : rouverte avant toute retouche. */
async function unfold(page: Page) {
  const edit = page.getByTestId('offre-resume').getByRole('button', { name: 'Modifier' });
  if (await edit.isVisible()) await edit.click();
}
async function fillOffer(page: Page, value: string) {
  await unfold(page);
  await page.getByLabel(OFFER).fill(value);
}
async function fillPrice(page: Page, value: string) {
  await unfold(page);
  await page.getByLabel('Prix proposé (CHF, facultatif)').fill(value);
}
async function precise(page: Page) {
  await unfold(page);
  const more = page.getByTestId('offre-avancee');
  if ((await more.getAttribute('open')) === null) await more.locator('> summary').click();
}
async function analyse(page: Page) {
  await unfold(page);
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
}
/** Liste d'envies : une carte mène au détail, où tout se fait (décision 0098). */
async function openWish(page: Page, name: string) {
  await page.getByRole('link', { name: `Ouvrir ${name}` }).click();
  return page.getByTestId('envie-detail');
}
/** Retrait depuis la liste ou le détail, confirmé. */
async function dropWish(page: Page, name: string) {
  page.once('dialog', (d) => void d.accept());
  await page.getByRole('button', { name: `Autres actions : ${name}` }).click();
  await page.getByRole('button', { name: 'Retirer', exact: true }).click();
  await expect(page).toHaveURL(/\/envies$/);
  await expect(page.getByTestId('wish').filter({ hasText: name })).toHaveCount(0);
}

async function fillName(page: Page, value: string) {
  await unfold(page);
  await page.getByLabel('Nom de la bouteille', { exact: true }).fill(value);
}
/** Une demande envoyée se replie aussi ; un objectif se choisit dans le formulaire rouvert. */
async function approach(page: Page, name: string) {
  const edit = page.getByTestId('suggestion-resume').getByRole('button', { name: 'Modifier ma demande' });
  // Le repli peut survenir juste après la lecture : rouvrir, puis réessayer.
  await expect(async () => {
    if (await edit.isVisible()) await edit.click({ timeout: 1000 });
    await page.getByTestId('suggestion').getByRole('radio', { name: new RegExp(`^${name}`) }).check({ timeout: 1500 });
  }).toPass({ timeout: 10_000 });
}

/** Lot 4 : conseils d'achat (socle local, administrateur). */
test.use({ storageState: ADMIN_STATE });

test('profil expliqué puis analyse critique sans prix inventé', async ({ page }) => {
  // Lot 6b : rubrique « Mon sommelier ».
  await page.goto('/gestion/collection');
  await (await sectionLink(page, 'Mon sommelier')).click();
  await expect(page).toHaveURL(/\/gestion\/sommelier$/);
  await expect(page.getByRole('heading', { name: 'Mon sommelier', level: 1 })).toBeVisible();
  // Mandat du 27.12 : trois entrées visuelles.
  const entries = page.getByRole('navigation', { name: 'Entrées de Mon sommelier' });
  await expect(entries.locator('.entry-text strong')).toHaveText(['Mes goûts', 'Conseils d’achat', 'Ma liste d’envies']);
  await entries.getByRole('link', { name: /Conseils d’achat/ }).click();
  await expect(page).toHaveURL(/\/gestion\/sommelier\/conseils$/);
  await expect(page.getByRole('button', { name: 'Analyser une offre' })).toHaveAttribute('aria-pressed', 'true');

  await fillOffer(page, 'Bouteille envisagée');
  await analyse(page);
  const result = page.getByRole('status');
  await expect(result).toContainText('Analyse insuffisante');
  await expect(result).toContainText('Analyse partielle');
  // Décision 0085 : un seul résultat ; ce qui n'est pas connu est dit, et le prix est jugé à part du goût.
  await expect(result.getByTestId('analyse-synthese')).toContainText('aucun avis sur le prix');
  await expect(result.getByTestId('offre-prix').locator('dt')).toHaveText(['Votre prix', 'Prix relevés', 'Écart']);
  await expect(result.getByTestId('offre-prix')).toContainText('pas ouverte');
  await expect(result.getByTestId('offre-gouts')).toContainText('Le goût de cette bouteille n’est pas connu.');
  await expect(result).not.toContainText('élevée');

  await precise(page);
  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Boisé' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Fumé' }).selectOption('0');
  await fillPrice(page, '89');
  await analyse(page);
  await expect(result).not.toContainText('Analyse insuffisante');
  await expect(result.getByTestId('offre-gouts').locator('.mark-bottle')).toHaveCount(4); // trois axes et la légende
  await expect(result).toContainText('pas de conclusion, faute de prix comparable');

  // Liste d'envies (lot 4b) : l'analyse est conservée, datée, réanalysable, puis retirée.
  const name = `Envie ${test.info().project.name}`;
  await fillOffer(page, name);
  // Autre nom : rien ne passe à la nouvelle bouteille, sauf si l'hôte dit que c'est la même.
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('');
  await page.getByRole('button', { name: 'C’est la même bouteille : les reprendre' }).click();
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('89');
  await expect(page.getByRole('combobox', { name: 'Fruité' })).toHaveValue('4');
  await analyse(page);
  await expect(result).toContainText(name);
  // Modifier un critère après l'analyse l'invalide : on ne peut pas garder A sous le nom de B.
  await fillOffer(page, `${name} B`);
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Garder dans ma liste d’envies' })).toHaveCount(0);
  await fillOffer(page, name);
  await analyse(page);
  await expect(result).toContainText(name);
  await page.getByText('Note et lien de référence', { exact: true }).click();
  await page.getByLabel('Note pour la liste d’envies (facultatif)').fill('Vue chez le caviste');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await expect(page.getByRole('button', { name: 'Gardée dans ma liste d’envies' })).toBeDisabled();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();
  await expect(page.getByRole('heading', { name: 'Ma liste d’envies', level: 1 })).toBeVisible();
  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish).toContainText('89.00 CHF · prix vu');
  const detail = await openWish(page, name);
  await expect(detail.getByRole('region', { name: 'Ma note' })).toContainText('Vue chez le caviste');
  await expect(detail).toContainText('Prix vu · non vérifié');
  await expect(detail.getByRole('region', { name: 'L’avis de Charles' })).toContainText('Analyse conservée');
  const said = page.locator('.wishlist > [role="status"]');
  await detail.getByRole('button', { name: 'Actualiser l’analyse (sans IA)' }).click();
  await expect(said).toContainText('réanalysée');
  await detail.getByLabel(`Statut de ${name}`).selectOption('achetee');
  await expect(said).toContainText('Statut mis à jour');
  await page.goto('/gestion/sommelier/envies');
  await expect(page.getByRole('button', { name: 'En cours' })).toBeVisible();
  await expect(wish).toHaveCount(0); // « Envies en cours » par défaut
  await page.getByRole('button', { name: 'Toutes' }).click();
  await expect(wish).toContainText('Achetée');
  await dropWish(page, name);
  await page.screenshot({ path: `storage/e2e-results/conseils-achat-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('offre par lien : lue si le marchand est autorisé, sinon saisie immédiate, lien gardé (décision 0071)', async ({ page }) => {
  const outside: string[] = [];
  page.on('request', (r) => {
    if (/^https?:/.test(r.url()) && !['localhost', '127.0.0.1'].includes(new URL(r.url()).hostname)) outside.push(r.url());
  });
  await page.goto('/gestion/sommelier/conseils');
  // Les deux parcours sont côte à côte, téléphone compris.
  await expect(page.getByRole('button', { name: 'Une suggestion' })).toBeVisible();
  const tops = await page.getByRole('group', { name: 'Parcours' }).getByRole('button').evaluateAll((els) => els.map((e) => Math.round(e.getBoundingClientRect().top)));
  expect(tops).toHaveLength(2);
  expect(tops[0]).toBe(tops[1]);
  // Site non lu : le vrai serveur refuse sans requête, et la saisie prend le relais.
  await fillOffer(page, 'https://caviste.exemple.invalid/bouteille-fictive');
  await analyse(page);
  await expect(page.getByTestId('offre-adresse')).toContainText('site public');
  // Nom écrit dans l'adresse : proposé, jamais analysé d'office.
  await expect(page.getByLabel('Nom de la bouteille', { exact: true })).toHaveValue('Bouteille fictive');
  await expect(page.getByTestId('offre-a-confirmer')).toContainText('à vérifier');
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await fillName(page, 'Bouteille fictive du caviste');
  await analyse(page);
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Bouteille fictive du caviste');
  await expect(page.getByLabel(/Lien de référence/)).toHaveValue('https://caviste.exemple.invalid/bouteille-fictive');

  // Offre lue (réponse fictive) : deux bouteilles, l'hôte choisit ; prix, format et degré repris et modifiables.
  const item = (name: string, price: number | null) => ({ name, price_chf: price, volume_cl: 70, abv: 46.5, bundle: false });
  await page.route('**/gestion/api/conseils/offre/lien', (r) =>
    r.fulfill({ json: { offer: { seller: 'QoQa', url: 'https://www.qoqa.ch/fr/offers/4242', title: 'Offre fictive', status: 'en vente', read_at: '2026-12-29T09:00:00+01:00', more: 0, items: [item('Rhum Fictif Rokaj Cask Finish', 1234.5), item('Gin fictif', null)] } } }),
  );
  await fillOffer(page, 'https://www.qoqa.ch/fr/offers/4242');
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await analyse(page);
  const read = page.getByTestId('offre-lue');
  await expect(read).toContainText('Lu sur QoQa');
  await read.getByRole('button', { name: /Rhum Fictif/ }).click();
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Rokaj Cask Finish');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('1234.5');
  await precise(page);
  await expect(page.getByText('lu sur l’offre').first()).toBeVisible();
  await expect(page.getByLabel('Catégorie')).toHaveValue('rhum');
  await expect(page.getByText('écrit dans le nom')).toBeVisible();
  // Coquille proposée, jamais corrigée d'office.
  await page.getByRole('button', { name: 'Utiliser « Tokaj »' }).click();
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Tokaj Cask Finish');
  // Autre bouteille : rien de la précédente ne reste.
  await fillOffer(page, 'Bouteille sans rapport');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('');
  await expect(page.getByLabel('Catégorie')).toHaveValue('');
  // Panne du serveur : dite en clair, sans code brut, et la saisie continue.
  await page.unroute('**/gestion/api/conseils/offre/lien');
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ status: 500, json: { message: 'Server Error' } }));
  await fillOffer(page, 'https://boutique.exemple.invalid/x');
  await analyse(page);
  await expect(page.getByTestId('offre-adresse')).toContainText('Le serveur a rencontré un problème');
  await expect(page.getByTestId('offre-adresse')).not.toContainText('500');
  await fillName(page, 'Rhum fictif de secours');
  await analyse(page);
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Rhum fictif de secours');
  expect(outside).toEqual([]);
  await page.screenshot({ path: `storage/e2e-results/offre-lien-${test.info().project.name}.png`, fullPage: true });
});

test('deux offres de suite et un lot : aucun prix, format ou profil ne passe d’une bouteille à l’autre (décision 0071)', async ({ page }) => {
  const lien = 'https://www.qoqa.ch/fr/offers/4343';
  const items = [
    { name: 'Rhum Fictif Alpha', price_chf: 80, volume_cl: 70, abv: 40, bundle: false },
    { name: 'Gin Fictif Beta', price_chf: 45, volume_cl: 50, abv: null, bundle: false },
    { name: 'Lot de 6 Rhum Fictif Gamma', price_chf: 300, volume_cl: 70, abv: 42, bundle: true },
  ];
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { seller: 'QoQa', url: lien, title: 'Offre fictive', status: null, read_at: '2026-12-29T09:00:00+01:00', more: 0, items } } }));
  const sent: Record<string, unknown>[] = [];
  page.on('request', (r) => {
    if (r.method() === 'POST' && /conseils\/(analyse|envies)$/.test(r.url())) sent.push(r.postDataJSON() as Record<string, unknown>);
  });
  await page.goto('/gestion/sommelier/conseils');
  await fillOffer(page, lien);
  await analyse(page);
  const read = page.getByTestId('offre-lue');
  const title = page.locator('.advice-result').getByRole('heading', { level: 3 });
  const price = page.getByLabel('Prix proposé (CHF, facultatif)');
  const volume = page.getByLabel('Format de ce prix (cl, facultatif)');
  const abv = page.getByLabel('Degré (% vol., facultatif)');
  await read.getByRole('button', { name: /Alpha/ }).click();
  await expect(title).toHaveText('Rhum Fictif Alpha');
  await precise(page);
  await price.fill('75');
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('5');
  await analyse(page);
  await expect(title).toHaveText('Rhum Fictif Alpha');
  expect(sent.at(-1)).toMatchObject({ price_chf: 75, price_volume_cl: 70, axes: { fruite: 5 } });

  // Saisie de la première jamais reprise pour la seconde.
  await read.getByRole('button', { name: /Beta/ }).click();
  await expect(title).toHaveText('Gin Fictif Beta');
  await expect(price).toHaveValue('45');
  await expect(volume).toHaveValue('50');
  await expect(abv).toHaveValue('');
  await expect(page.getByRole('combobox', { name: 'Fruité', includeHidden: true })).toHaveValue('');
  expect(sent.at(-1)).toMatchObject({ name: 'Gin Fictif Beta', price_chf: 45, price_volume_cl: 50, abv: null, axes: {} });

  // Lot : son montant reste à part, dans l'analyse comme dans la liste d'envies.
  await read.getByRole('button', { name: /Gamma/ }).click();
  await expect(title).toHaveText('Lot de 6 Rhum Fictif Gamma');
  await expect(page.getByTestId('offre-lot')).toContainText('300');
  await expect(price).toHaveValue('');
  expect(sent.at(-1)).toMatchObject({ price_chf: null, price_volume_cl: null });
  const saved = page.waitForResponse((r) => r.url().endsWith('/conseils/envies') && r.request().method() === 'POST');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  // L'identifiant, tiré au hasard, peut contenir ces chiffres : il est écarté de la comparaison.
  const { id: ideaId, ...idea } = ((await (await saved).json()) as { idea: { id: string } }).idea;
  expect(JSON.stringify(idea).replaceAll(ideaId, '')).not.toContain('300');
  expect(sent.at(-1)).toMatchObject({ name: 'Lot de 6 Rhum Fictif Gamma', price_chf: null, price_volume_cl: null });

  // Lot lu sur une capture : même règle.
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, status: 'disponible', message: 'Moteur réel prêt.', remaining_chf: 4.5 } }));
  await page.route('**/gestion/api/ia-directe/capture', (r) => r.fulfill({ json: { source: 'Lu sur la capture', seller: null, message: null, item: { ...items[2], name: 'Lot de 3 Gin Fictif Delta', price_chf: 120 } } }));
  await page.reload();
  await page.getByLabel('Lire une capture ou une photo').setInputFiles({ name: 'offre.png', mimeType: 'image/png', buffer: Buffer.from('fictif') });
  await expect(title).toHaveText('Lot de 3 Gin Fictif Delta');
  await expect(page.getByTestId('offre-lot')).toContainText('120');
  expect(sent.at(-1)).toMatchObject({ name: 'Lot de 3 Gin Fictif Delta', price_chf: null, price_volume_cl: null });

  await page.goto('/gestion/sommelier/envies');
  await dropWish(page, 'Lot de 6 Rhum Fictif Gamma');
});

test('nom ou lien avec l’IA : un geste, un appel, bouteille confirmée par l’hôte, profil dit estimé, idées de bouteilles sans prix (réponses fictives)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, status: 'disponible', message: 'Moteur réel prêt.', remaining_chf: 4.5 } }));
  let asked = 0;
  let sure = false;
  await page.route('**/gestion/api/ia-directe/identification', (r) => {
    asked++;
    return r.fulfill({ json: { source: 'Estimé par IA (Gemini) de mémoire, sans source : à confirmer', message: null, candidates: [{ name: 'Rhum Fictif Tokaj Cask Finish', category: { slug: 'rhum', name: 'Rhum' }, country: 'Martinique', abv: 46.2, families: ['fruite'], axes: { fruite: 4, boise: 3, douceur: 3 }, confidence: sure ? 'forte' : 'moyenne', about: 'Rhum agricole affiné en fût de Tokaj.', qualities: ['Fruité net'], cautions: ['Édition à vérifier'] }] } });
  });
  await page.goto('/gestion/sommelier/conseils');
  await page.getByLabel(OFFER).pressSequentially('Rhum Fictif Rokaj');
  expect(asked).toBe(0);
  await analyse(page);
  // Doute : l'hôte choisit avant l'avis.
  await expect(page.getByTestId('offre-candidats')).toContainText('certitude moyenne');
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await page.getByRole('button', { name: 'C’est Rhum Fictif Tokaj Cask Finish' }).click();
  const result = page.locator('.advice-result');
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Tokaj Cask Finish');
  await expect(result).not.toContainText('À préciser');
  await expect(result.getByTestId('offre-caracteristiques')).toContainText('affiné en fût de Tokaj');
  await expect(result.getByTestId('offre-avis')).toContainText('certitude moyenne');
  await expect(result).toContainText('Édition à vérifier');
  await expect(result.getByTestId('offre-avis')).toContainText('sans source : à confirmer · certitude moyenne');
  await expect(result.getByTestId('offre-gouts')).toContainText('profil de la bouteille estimé');
  await precise(page);
  await expect(page.getByText('estimé, à confirmer').first()).toBeVisible();
  await expect(page.getByLabel('Degré (% vol., facultatif)')).toHaveValue('46.2');
  // Un prix ajouté ensuite : même bouteille, aucun nouvel appel.
  await fillPrice(page, '70');
  await analyse(page);
  await expect(result.getByTestId('offre-avis')).toBeVisible();
  expect(asked).toBe(1);
  // Lien d'un marchand quelconque, bouteille sûre : avis immédiat, prix du lien gardé.
  sure = true;
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { seller: 'Boutique fictive', url: 'https://boutique.exemple.invalid/x', title: 'x', status: 'en vente', read_at: '2026-12-29T09:00:00+01:00', more: 0, about: 'Un rhum fictif.', sure: true, items: [{ name: 'Rhum Fictif Tokaj', price_chf: 59.9, volume_cl: 70, abv: null, bundle: false }] } } }));
  await fillOffer(page, 'https://boutique.exemple.invalid/x');
  await analyse(page);
  await expect(result.getByTestId('offre-avis')).toContainText('reconnue par l’IA');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('59.9');
  expect(asked).toBe(2);
  // IA en panne : l'analyse locale continue.
  await page.unroute('**/gestion/api/ia-directe/identification');
  await page.route('**/gestion/api/ia-directe/identification', (r) => r.fulfill({ status: 500, json: { message: 'Server Error' } }));
  await fillOffer(page, 'Autre rhum fictif');
  await analyse(page);
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Autre rhum fictif');
  await expect(page.getByTestId('offre-candidats')).toContainText('n’a pas pu reconnaître');
  await page.screenshot({ path: `storage/e2e-results/offre-nom-${test.info().project.name}.png`, fullPage: true });

  await page.route('**/gestion/api/ia-directe/suggestion', (r) => r.fulfill({ json: { source: 'Idées de l’IA (Gemini) de mémoire, à vérifier : ni prix ni disponibilité', message: null, ideas: [{ name: 'Rhum Fictif Rare', why: 'Fruité comme vous aimez.', check: 'Le millésime.', owned: false }] } }));
  await page.getByRole('button', { name: 'Une suggestion' }).click();
  await page.getByLabel('Ce que vous cherchez (facultatif)').fill('Rhum rare');
  await approach(page, 'Découvrir autre chose');
  const demand = page.waitForRequest('**/gestion/api/ia-directe/suggestion');
  await page.getByRole('button', { name: 'Trouver des bouteilles' }).click();
  expect((await demand).postDataJSON()).toMatchObject({ approche: 'decouvrir', request: 'Rhum rare' });
  await expect(page.getByTestId('idees-ia')).toContainText('Rhum Fictif Rare');
  await expect(page.getByTestId('idees-ia')).toContainText('ni prix ni disponibilité');
  // Pas de pistes locales quand des bouteilles sont proposées ; « Analyser » reprend la référence exacte sans rien lancer.
  await expect(page.getByTestId('pistes')).toHaveCount(0);
  const launched: string[] = [];
  page.on('request', (r) => r.method() === 'POST' && launched.push(r.url()));
  await page.getByRole('button', { name: 'Analyser Rhum Fictif Rare' }).click();
  await expect(page.getByTestId('offre-reprise')).toBeVisible();
  await expect(page.getByLabel(OFFER)).toHaveValue('Rhum Fictif Rare');
  expect(launched).toEqual([]);
  await page.getByRole('button', { name: 'Une suggestion' }).click();
  await expect(page.getByTestId('idees-ia')).toContainText('Rhum Fictif Rare');
  expect(launched).toEqual([]);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

/** IA et recherche ouvertes, réponses fictives. */
const live = { active: true, web: true, web_message: null, status: 'disponible', message: 'Moteur réel prêt.', remaining_chf: 4.5 };
const shop = (merchant: string, amount: number, cl: number, more: Record<string, unknown> = {}) => ({
  amount_chf: amount, volume_cl: cl, per_70cl: Math.round((amount * 7000) / cl) / 100, merchant, source_url: `https://${merchant}/x`, observed_on: '2026-12-30', status: 'en vente', delivery_chf: null, abv: 40, comparable: true, ...more,
});

test('offre pauvre : pages lues, prix comparés au même format, prix saisi prioritaire, un seul résultat (décision 0085)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: live }));
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { seller: 'Boutique fictive', url: 'https://boutique.exemple.invalid/x', title: 'x', status: 'en vente', read_at: '2026-12-30T09:00:00+01:00', more: 0, about: null, sure: true, items: [{ name: 'Fictif Grande Réserve 12 ans', price_chf: 65, volume_cl: null, abv: null, bundle: false, mixed: true }] } } }));
  const web: Record<string, unknown>[] = [];
  let memory = 0;
  await page.route('**/gestion/api/ia-directe/identification', (r) => (memory++, r.fulfill({ json: { source: '', candidates: [], message: 'x' } })));
  await page.route('**/gestion/api/ia-directe/offre', (r) => {
    web.push(r.request().postDataJSON() as Record<string, unknown>);
    const f = (field: string, value: string | number, passage: string) => ({ field, value, origin: 'page', confidence: 0.9, url: 'https://avis.exemple.invalid/x', passage });
    return r.fulfill({ json: {
      fields: [f('country', 'Martinique', 'from Martinique'), f('age_years', 12, 'aged 12 years'), f('abv', '46.2', '46.2%'), f('description', 'Rhum agricole longuement vieilli.', 'long aged')],
      story: null, conflicts: [], message: null, sites: [{ site: 'avis.exemple.invalid', state: 'lu' }], sources: [{ url: 'https://avis.exemple.invalid/x', site: 'avis.exemple.invalid' }],
      classification: { families: { value: ['fruite'], url: 'https://avis.exemple.invalid/x', passage: 'ripe fruit' } },
      offer: { axes: { fruite: { value: 4, url: 'https://avis.exemple.invalid/x', passage: 'ripe fruit' }, boise: { value: 4, url: 'https://avis.exemple.invalid/x', passage: 'very woody' } }, category: { slug: 'rhum', name: 'Rhum' }, points: [{ side: 'qualite', text: 'Longue maturation.', url: 'https://avis.exemple.invalid/x', site: 'avis.exemple.invalid' }, { side: 'vigilance', text: 'Finale sèche.', url: 'https://avis.exemple.invalid/x', site: 'avis.exemple.invalid' }] },
    } });
  });
  const asked: Record<string, unknown>[] = [];
  await page.route('**/gestion/api/conseils/offre/prix', (r) => {
    const b = r.request().postDataJSON() as { price_chf: number | null; price_volume_cl: number | null };
    asked.push(b);
    const seen = b.price_chf !== null && b.price_volume_cl === 70 ? b.price_chf : null;
    return r.fulfill({ json: { searched: true, sites: [], message: null, observations: [shop('cave-une.exemple.invalid', 70, 70, { delivery_chf: 9 }), shop('cave-deux.exemple.invalid', 110, 100), shop('cave-trois.exemple.invalid', 60, 70, { status: 'épuisée', comparable: false, abv: null, doubt: 'degré non précisé' })], range: { min: 70, max: 77, sources: 2, latest: '2026-12-30' }, position: seen === null ? null : 'sous la fourchette relevée', summary: null, notes: [], caveat: '',
      comparison: { reference: 'moyenne des 2 prix relevés', reference_chf: 73.5, seen_chf: seen, gap_chf: seen === null ? null : -13.5, gap_percent: seen === null ? null : -18.4, sources: 2, unit: 'pour 70 cl' } } });
  });
  await page.goto('/gestion/sommelier/conseils');
  // Prix saisi avant la lecture : il prime sur celui de la page, et les deux sont dits.
  await fillPrice(page, '60');
  await fillOffer(page, 'https://boutique.exemple.invalid/x');
  await analyse(page);
  const result = page.locator('.advice-result');
  await expect(result).toHaveCount(1);
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Fictif Grande Réserve 12 ans');
  const price = result.getByTestId('offre-prix');
  await expect(price).toContainText('format à préciser');
  await expect(price.getByTestId('offre-prix-lu')).toContainText('65.00');
  await price.getByRole('button', { name: 'C’est une bouteille de 70 cl' }).click();
  await expect(price).toContainText('−18.4 %');
  await expect(price).toContainText('à la moyenne des 2 prix relevés');
  await expect(result.getByTestId('analyse-synthese')).toContainText('favorable, sous les prix relevés');
  const shops = price.getByTestId('offre-marchands').getByRole('listitem');
  await price.getByText('Voir les prix relevés (3)').click();
  await expect(shops).toHaveCount(2);
  await expect(shops.nth(0)).toContainText('en plus');
  await expect(shops.nth(1)).toContainText('les 100 cl');
  await expect(shops.nth(1)).toContainText('frais de livraison non précisés');
  // Une offre qui ne se compare pas reste à part, et le dit.
  const aside = price.getByTestId('offre-non-comparables').getByRole('listitem');
  await expect(aside).toHaveCount(1);
  await expect(aside).toContainText('degré non précisé');
  await expect(aside).toContainText('non compté : édition à confirmer');
  await expect(page.getByTestId('offre-lue')).toContainText('plusieurs offres aux conditions différentes');
  await expect(shops.nth(0).getByRole('link')).toHaveAttribute('rel', /noopener/);
  // La bouteille : faits lus et sourcés, sans avis de mémoire ni second résultat.
  const bottle = result.getByTestId('offre-avis');
  for (const t of ['Rhum', 'Martinique', '12 ans', '46.2 %', 'un seul site lu']) await expect(bottle).toContainText(t);
  await expect(result).toContainText('Longue maturation.');
  await expect(result).toContainText('Finale sèche.');
  await result.getByText('Sources et points de vigilance').click();
  await expect(result).toContainText('« aged 12 years »');
  await page.screenshot({ path: `storage/e2e-results/offre-complete-${test.info().project.name}.png`, fullPage: true });
  expect(memory).toBe(0);
  expect(web).toEqual([{ name: 'Fictif Grande Réserve 12 ans', category: null, abv: null, volume_cl: null, lien: 'https://boutique.exemple.invalid/x' }]);
  expect(asked.at(-1)).toMatchObject({ name: 'Fictif Grande Réserve 12 ans', category: 'rhum', price_chf: 60, price_volume_cl: 70 });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('un lien, un geste : quantités en options, photo de l’offre, éditions différentes au choix (mandat du 31.12)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: live }));
  const packs = [{ quantity: 1, price_chf: 80, unit_chf: 80 }, { quantity: 2, price_chf: 150, unit_chf: 75 }, { quantity: 3, price_chf: 210, unit_chf: 70 }];
  const item = (name: string, price: number, more = {}) => ({ name, bottle: name, price_chf: price, volume_cl: 70, abv: 46, bundle: false, packs: [], ...more });
  let items: object[] = [item('Whisky Fictif Équinoxe 14 ans', 80, { packs })];
  const picture = '/gestion/api/conseils/offre/image/' + 'a'.repeat(40);
  await page.route('**/conseils/offre/image/**', (r) => r.fulfill({ path: 'database/seeders/demo/bottle-1.webp', contentType: 'image/webp' }));
  // Titre seul, mais précis : aucune confirmation demandée.
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { seller: 'Boutique fictive', url: 'https://boutique.exemple.invalid/x', title: 'x', status: 'en vente', read_at: '2026-12-31T09:00:00+01:00', more: 0, about: null, sure: false, image: picture, items } } }));
  const asked: Record<string, unknown>[] = [];
  await page.route('**/gestion/api/ia-directe/offre', (r) => {
    asked.push(r.request().postDataJSON() as Record<string, unknown>);
    return r.fulfill({ json: { fields: [{ field: 'country', value: 'Écosse', origin: 'page', confidence: 0.9, url: 'https://avis.exemple.invalid/x', passage: 'Scotland' }], story: null, classification: null, offer: null, conflicts: [], sources: [{ url: 'https://avis.exemple.invalid/x', site: 'avis.exemple.invalid' }], sites: [{ site: 'avis.exemple.invalid', state: 'lu' }, { site: 'autre.exemple.invalid', state: 'autre' }], message: null, billed: true } });
  });
  await page.route('**/gestion/api/conseils/offre/prix', (r) => r.fulfill({ json: { searched: true, sites: [], observations: [], range: null, position: null, comparison: null, message: null } }));
  await page.goto('/gestion/sommelier/conseils');
  // Une photo se choisit juste au-dessus du prix, une seule fois dans la page.
  const capture = page.getByText('Lire une capture ou une photo');
  await expect(capture).toHaveCount(1);
  const [above, below, go] = await Promise.all([capture, page.getByText('Prix proposé (CHF, facultatif)'), page.getByRole('button', { name: 'Analyser', exact: true })].map((l) => l.evaluate((e) => e.getBoundingClientRect().top)));
  expect(above).toBeLessThan(below!);
  expect(below).toBeLessThan(go!);
  await expect(page.getByText('rend l’analyse plus juste')).toHaveCount(0);
  await fillOffer(page, 'https://boutique.exemple.invalid/x');
  await analyse(page);
  const result = page.locator('.advice-result');
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Whisky Fictif Équinoxe 14 ans');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('80');
  await expect(page.getByTestId('offre-lots')).toContainText('2 bouteilles à 150.00');
  await expect(page.getByTestId('offre-lots')).toContainText('75.00');
  expect(asked).toEqual([{ name: 'Whisky Fictif Équinoxe 14 ans', category: 'whisky', abv: 46, volume_cl: 70, lien: 'https://boutique.exemple.invalid/x' }]);
  const photo = result.getByTestId('offre-avis').locator('img').first();
  await expect.poll(() => photo.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
  expect(await photo.evaluate((i) => getComputedStyle(i).objectFit)).toBe('contain');
  // Entière : l'image ne dépasse pas du cadre qui la masque.
  expect(await photo.evaluate((i) => i.getBoundingClientRect().height - i.parentElement!.getBoundingClientRect().height)).toBeLessThanOrEqual(1);
  await result.getByText('Caractéristiques et dégustation').click();
  await expect(result).toContainText('Non trouvé sur les sites lus : l’âge, le fût, les notes de dégustation.');
  await result.getByText('Sources et points de vigilance').click();
  await expect(result).toContainText('autre.exemple.invalid (autre bouteille ou autre édition)');
  await page.screenshot({ path: `storage/e2e-results/offre-lots-${test.info().project.name}.png`, fullPage: true });

  // Vendue seulement par deux : le total reste affiché, et l'avis porte d'emblée sur le prix d'une bouteille.
  items = [item('2 bouteilles Whisky Fictif Solstice', 150, { bottle: 'Whisky Fictif Solstice', bundle: true, packs: [packs[1]] })];
  await fillOffer(page, 'https://boutique.exemple.invalid/y');
  await analyse(page);
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Whisky Fictif Solstice');
  await expect(page.getByTestId('offre-lot')).toContainText('150.00');
  await expect(page.getByTestId('offre-lot')).toContainText('L’avis porte sur une bouteille, à 75.00 CHF');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('75');
  await expect(page.getByRole('button', { name: /Comparer à/ })).toHaveCount(0);

  // Deux éditions : un seul choix, et la suite part toute seule.
  items = [item('Whisky Fictif Équinoxe 14 ans', 80), item('Whisky Fictif Équinoxe 18 ans', 120)];
  await fillOffer(page, 'https://boutique.exemple.invalid/z');
  await analyse(page);
  await page.getByTestId('offre-lue').getByRole('button', { name: /18 ans/ }).click();
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Whisky Fictif Équinoxe 18 ans');
  // Photo absente ou refusée : un dessin neutre, jamais une image cassée.
  await expect(result.getByTestId('offre-avis').locator('img')).toHaveCount(0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
});

test('nom seul et douteux : choix demandé, puis recherche du nom exact ; recherche vaine dite, jamais inventée (décision 0085)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: live }));
  const web: string[] = [];
  await page.route('**/gestion/api/ia-directe/offre', (r) => {
    web.push((r.request().postDataJSON() as { name: string }).name);
    return r.fulfill({ json: { fields: [], story: null, classification: null, offer: null, conflicts: [], sources: [], sites: [], message: 'Aucun site lisible ne parle de cette bouteille.' } });
  });
  const c = (name: string) => ({ name, category: { slug: 'rhum', name: 'Rhum' }, country: 'Martinique', abv: 46, families: ['fruite'], axes: { fruite: 4 }, confidence: 'moyenne', about: null, qualities: [], cautions: [] });
  await page.route('**/gestion/api/ia-directe/identification', (r) => r.fulfill({ json: { source: 'Estimé par IA (Gemini) de mémoire, sans source : à confirmer', message: null, candidates: [c('Rhum Fictif XO'), c('Rhum Fictif VSOP')] } }));
  await page.route('**/gestion/api/conseils/offre/prix', (r) => r.fulfill({ json: { searched: true, sites: [], observations: [], range: null, position: null, comparison: null, message: 'Aucun prix en francs suisses trouvé pour cette bouteille précise.' } }));
  await page.goto('/gestion/sommelier/conseils');
  await fillOffer(page, 'Rhum Fictif X');
  await analyse(page);
  await page.getByRole('button', { name: 'C’est Rhum Fictif XO' }).click();
  const result = page.locator('.advice-result');
  await expect(result.getByTestId('offre-notice')).toContainText('Aucun site lisible');
  await expect(result.getByTestId('offre-avis')).toContainText('sans source');
  await expect(result.getByTestId('offre-prix')).toContainText('Aucun prix en francs suisses');
  await expect(result.getByTestId('analyse-synthese')).toContainText('aucun avis sur le prix');
  expect(web).toEqual(['Rhum Fictif X', 'Rhum Fictif XO']);
  // Un prix ajouté ensuite ne relance ni recherche ni IA.
  await fillPrice(page, '80');
  await analyse(page);
  await expect(result.getByTestId('analyse-synthese')).toContainText('faute de prix comparable');
  expect(web).toHaveLength(2);
});

test('deux demandes à l’IA au plus par offre, choix et correction du nom compris (décision 0093)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: live }));
  const calls: string[] = [];
  // Recherche facturée, sans rien d'exploitable.
  await page.route('**/gestion/api/ia-directe/offre', (r) => {
    calls.push('recherche');
    return r.fulfill({ json: { fields: [], story: null, classification: null, offer: null, conflicts: [], sources: [], sites: [{ site: 'avis.exemple.invalid', state: 'lu' }], message: 'Les pages lues ne disent rien de sûr.', billed: true } });
  });
  const c = (name: string) => ({ name, category: { slug: 'rhum', name: 'Rhum' }, country: 'Martinique', abv: 46, families: ['fruite'], axes: { fruite: 4 }, confidence: 'moyenne', about: null, qualities: [], cautions: [] });
  await page.route('**/gestion/api/ia-directe/identification', (r) => {
    calls.push('reconnaissance');
    return r.fulfill({ json: { source: 'Estimé par IA (Gemini) de mémoire, sans source : à confirmer', message: null, candidates: [c('Rhum Fictif XO'), c('Rhum Fictif VSOP')] } });
  });
  await page.route('**/gestion/api/conseils/offre/prix', (r) => r.fulfill({ json: { searched: true, sites: [], observations: [], range: null, position: null, comparison: null, message: null } }));
  const item = { name: 'Rhum Fictif X', bottle: 'Rhum Fictif X', price_chf: 80, volume_cl: 70, abv: null, bundle: false, packs: [] };
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { seller: 'Boutique fictive', url: 'https://boutique.exemple.invalid/x', title: 'x', status: null, read_at: '2026-12-31T09:00:00+01:00', more: 0, about: null, sure: true, image: null, items: [item] } } }));
  await page.goto('/gestion/sommelier/conseils');
  await fillOffer(page, 'https://boutique.exemple.invalid/x');
  await analyse(page);
  const result = page.locator('.advice-result');
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif X');
  expect(calls).toEqual(['recherche', 'reconnaissance']);
  // Un candidat d'un autre nom est repris sans troisième demande.
  await page.getByRole('button', { name: 'C’est Rhum Fictif XO' }).click();
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif XO');
  await expect(result.getByTestId('offre-avis')).toContainText('sans source');
  // Nom corrigé pour la même adresse : l'avis local continue, et l'écran dit pourquoi l'IA n'est plus demandée.
  await fillName(page, 'Rhum Fictif Hors d’âge');
  await analyse(page);
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Hors d’âge');
  await expect(result.getByTestId('offre-notice')).toContainText('Deux demandes à l’IA ont déjà servi');
  expect(calls).toHaveLength(2);
});

test('suggestion avec budget : seules les bouteilles au prix vérifié sont proposées, dans les deux approches (décision 0085)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: live }));
  const idea = (name: string) => ({ name, why: 'Fruité.', check: null, owned: false });
  const asked: { budget_chf: number | null; approche: string }[] = [];
  await page.route('**/gestion/api/ia-directe/suggestion', (r) => {
    asked.push(r.request().postDataJSON() as (typeof asked)[number]);
    return r.fulfill({ json: { source: 'Idées de l’IA (Gemini) de mémoire, à vérifier', basis_note: null, message: null, ideas: [idea('Rhum Fictif Juste'), idea('Rhum Fictif Cher'), idea('Rhum Fictif Inconnu')] } });
  });
  const checks: Record<string, unknown>[] = [];
  await page.route('**/gestion/api/conseils/offre/budget', (r) => {
    checks.push(r.request().postDataJSON() as Record<string, unknown>);
    return r.fulfill({ json: { within: [{ name: 'Rhum Fictif Juste', offer: { ...shop('cave-une.exemple.invalid', 1190, 70, { delivery_chf: 10 }), payable_chf: 1200 } }], over: [{ name: 'Rhum Fictif Cher', offer: { ...shop('cave-deux.exemple.invalid', 1300, 70), payable_chf: 1300 } }], unverified: [{ name: 'Rhum Fictif Inconnu', why: 'aucun prix en francs suisses trouvé' }], message: 'Écartées : 1 au-dessus du budget, 1 sans prix vérifiable.' } });
  });
  await page.goto('/gestion/sommelier/conseils');
  await page.getByRole('button', { name: 'Une suggestion' }).click();
  const budget = page.getByLabel('Budget (CHF, facultatif)');
  const go = page.getByRole('button', { name: 'Trouver des bouteilles' });
  await budget.fill('environ 80');
  await go.click();
  await expect(page.getByRole('alert')).toContainText('Budget illisible');
  expect(asked).toEqual([]);
  for (const objective of ['Selon mes goûts', 'Compléter ma collection']) {
    await approach(page, objective);
    await budget.fill('1’200');
    await go.click();
    const ideas = page.getByTestId('idees-ia');
    await expect(ideas.getByTestId('idees-budget').getByRole('listitem')).toHaveCount(1);
    await expect(ideas.getByTestId('idees-budget')).toContainText('Total');
    await expect(ideas.getByTestId('idees-compte')).toContainText('1 sur 3');
    await expect(ideas).toContainText('1 au-dessus du budget');
    await expect(ideas).not.toContainText('Rhum Fictif Cher');
    await expect(ideas).toContainText('1 sans prix vérifiable');
  }
  await page.screenshot({ path: `storage/e2e-results/suggestion-budget-${test.info().project.name}.png`, fullPage: true });
  // Une demande par geste ; un budget changé efface la réponse, sans appel.
  expect(asked.map((a) => [a.budget_chf, a.approche])).toEqual([[1200, 'gouts'], [1200, 'completer']]);
  expect(checks).toHaveLength(2);
  await page.getByRole('button', { name: 'Modifier ma demande' }).click();
  await budget.fill('50');
  await expect(page.getByTestId('idees-ia')).toHaveCount(0);
  expect(asked).toHaveLength(2);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('une envie avec son lien devient une fiche de collection non publiée (lot 4c)', async ({ page }) => {
  const name = `Envie fiche ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/sommelier/conseils');
  await fillOffer(page, name);
  await precise(page);
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('3');
  await analyse(page);
  await expect(page.locator('.advice-result')).toContainText(name);
  await page.getByText('Note et lien de référence', { exact: true }).click();
  await page.getByLabel('Lien de référence (facultatif)').fill('https://caviste.exemple.invalid/bouteille');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();

  const wish = await openWish(page, name);
  const link = wish.getByRole('link', { name: 'Ouvrir le lien du marchand' });
  await expect(link).toHaveAttribute('rel', /noopener/);
  await expect(link).toHaveAttribute('href', 'https://caviste.exemple.invalid/bouteille');
  await wish.getByRole('region', { name: 'Ma note' }).getByRole('button', { name: 'Modifier' }).click();
  await wish.getByLabel('Note', { exact: true }).fill('Prise au salon');
  await wish.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(wish.getByRole('region', { name: 'Ma note' })).toContainText('Prise au salon');

  await wish.getByRole('button', { name: 'Ajouter à ma collection' }).click();
  await wish.getByLabel('Catégorie de la fiche').selectOption({ label: 'Rhum' });
  // Le lien reste privé par défaut.
  await expect(wish.getByRole('checkbox', { name: /Ajouter le lien aux sources de la fiche/ })).not.toBeChecked();
  await wish.getByRole('button', { name: 'Créer la fiche' }).click();
  await expect(page.locator('.wishlist > [role="status"]')).toContainText('créée dans votre collection, non publiée');
  await expect(wish.getByLabel(`Statut de ${name}`)).toHaveValue('achetee');
  await expect(wish.getByRole('button', { name: 'Ajouter à ma collection' })).toHaveCount(0);
  await wish.getByRole('link', { name }).click();
  await expect(page.getByRole('dialog')).toContainText(name);
});

test('Mon sommelier : profils par catégorie, possédé et apprécié distingués (lot 6c)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const profil = page.getByTestId('profil-aromatique');
  await profil.getByTestId('gouts-details').locator('> summary').click();
  await expect(profil.getByLabel('Type de spiritueux').locator('option:checked')).toHaveText('Tous les spiritueux');
  await profil.getByLabel('Type de spiritueux').selectOption('whisky/');
  await expect(profil.getByTestId('possede-apprecie')).toContainText('Posséder une bouteille ne veut pas dire l’apprécier.');
  await expect(profil.getByTestId('dimensions-categorie')).toContainText('Tourbe');
  await expect(profil).not.toContainText('Port Royal Réserve');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('Mes goûts : synthèse lisible, « juste » et « à corriger » gardés, détail en second plan (mandat du 27.12)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const synthese = page.getByTestId('gouts-synthese');
  await expect(synthese.getByRole('heading', { name: 'Ce que disent vos avis', level: 3 })).toBeAttached();
  await expect(synthese.getByTestId('gouts-phrase')).toContainText('sans IA');
  await expect(page.getByTestId('gouts-details')).not.toHaveAttribute('open', '');
  await expect(synthese.getByTestId('profil-echelle').first()).toBeVisible();
  await page.screenshot({ path: `storage/e2e-results/gouts-${test.info().project.name}.png`, fullPage: true });
  const first = synthese.getByTestId('conclusion').filter({ has: page.getByRole('button', { name: 'À corriger' }) }).first();
  await first.getByRole('button', { name: 'À corriger' }).click();
  await first.getByLabel('Ce qui serait plus juste (facultatif)').fill('Seulement en finale');
  await first.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(first.getByRole('button', { name: 'À corriger' })).toHaveAttribute('aria-pressed', 'true');
  await expect(first).toContainText('Votre correction : Seulement en finale');
  // Retrouvé au retour (enregistré côté serveur, pour l'hôte connecté), puis retiré.
  await page.reload();
  const again = page.getByTestId('gouts-synthese').getByTestId('conclusion').filter({ has: page.getByRole('button', { name: 'À corriger' }) }).first();
  await expect(again.getByRole('button', { name: 'À corriger' })).toHaveAttribute('aria-pressed', 'true');
  await again.getByRole('button', { name: 'Juste' }).click();
  await expect(again.getByRole('button', { name: 'Juste' })).toHaveAttribute('aria-pressed', 'true');
  await again.getByRole('button', { name: 'Juste' }).click();
  await expect(again.getByRole('button', { name: 'Juste' })).toHaveAttribute('aria-pressed', 'false');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('Conseils d’achat : « Une suggestion » donne des pistes locales, sans référence inventée', async ({ page }) => {
  const outside: string[] = [];
  page.on('request', (r) => {
    if (/^https?:/.test(r.url()) && !r.url().includes('127.0.0.1') && !r.url().includes('localhost')) outside.push(r.url());
  });
  await page.goto('/gestion/sommelier/conseils');
  await page.getByRole('button', { name: 'Une suggestion' }).click();
  const panel = page.getByTestId('suggestion');
  await panel.getByLabel('Ce que vous cherchez (facultatif)').fill('Un whisky pour l’hiver');
  await panel.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await panel.getByLabel('Budget (CHF, facultatif)').fill('80');
  await panel.getByRole('button', { name: 'Trouver des bouteilles' }).click();
  const result = panel.getByTestId('pistes');
  await expect(result.getByRole('heading', { name: 'Goûts à rechercher' })).toBeVisible();
  await expect(result).toContainText('Pistes de votre profil, sans IA');
  await expect(result.getByRole('link', { name: 'Voir ma liste d’envies' })).toBeVisible();
  // Changer d'approche efface la réponse ; rien ne part tout seul.
  await expect(panel.getByRole('radio', { name: /^Selon mes goûts/, includeHidden: true })).toBeChecked();
  await approach(page, 'Découvrir autre chose');
  await expect(result).toHaveCount(0);
  await panel.getByRole('button', { name: 'Trouver des bouteilles' }).click();
  await expect(result.getByRole('heading', { name: 'À explorer' })).toBeVisible();
  expect(outside).toEqual([]);
});

test('L’analyse de Charles : lecture locale repliée, aucune donnée brute, rien ne passe d’un type à l’autre (décision 0096)', async ({ page }) => {
  const profil = page.getByTestId('profil-aromatique');
  const type = profil.getByLabel('Type de spiritueux');
  const panel = page.getByTestId('lecture-sommelier');
  let calls = 0;
  let release: () => void = () => {};
  const held = new Promise<void>((r) => (release = r));
  await page.route('**/gestion/api/conseils/lecture', async (r) => (await held, await r.continue()));
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, status: 'disponible', message: 'Prêt.', remaining_chf: 4 } }));
  await page.route('**/gestion/api/ia-directe/lecture', async (r) => {
    calls++;
    await r.fulfill({ json: { insight: { state: 'a_jour', at: '2026-12-31T12:00:00+00:00', summary: 'Synthèse fictive du profil global.', tastes: [{ key: 'axe:fruite', label: 'Fruité', side: 'apprecie', level: 4, nuance: 'Plutôt mûr que frais.', confidence: 'moyenne' }], contradictions: [], leads: ['Un rhum agricole vieux'] }, message: null } });
  });
  await page.goto('/gestion/sommelier/gouts');
  // Type changé pendant la lecture globale : la réponse tardive ne s'affiche pas sous « Whisky ».
  await type.selectOption('whisky/');
  release();
  await expect(panel).toHaveAttribute('data-scope', 'whisky/');
  await expect(panel).toContainText('Trop peu d’avis nets ici pour une analyse approfondie.');
  await expect(panel.getByRole('button', { name: 'Approfondir avec Charles' })).toHaveCount(0);
  await expect(profil.locator('pre')).toHaveCount(0);
  await expect(profil).not.toContainText('Données transmises');

  // Approfondi pour tous les spiritueux, sur ce geste ; changer de type n'appelle rien et ne reprend pas cette analyse.
  await type.selectOption('global/');
  await panel.getByTestId('lecture-detail').locator('summary').click();
  await expect(panel).toContainText('Ce que vous possédez n’est pas ce que vous appréciez');
  expect(calls).toBe(0);
  await panel.getByRole('button', { name: 'Approfondir avec Charles' }).click();
  await expect(panel.getByTestId('analyse-ia')).toContainText('Synthèse fictive du profil global.');
  await expect(panel.getByTestId('analyse-ia')).toContainText('IA Gemini');
  const size = page.viewportSize()!;
  for (const width of [320, 390, size.width]) {
    await page.setViewportSize({ width, height: size.height });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
    // « Juste » et « À corriger » ne recouvrent jamais la conclusion jugée.
    const item = profil.getByTestId('conclusion').filter({ has: page.locator('.taste-actions') }).first();
    const [name, actions] = [await item.locator('.taste-statement').boundingBox(), await item.locator('.taste-actions').boundingBox()];
    expect(actions!.y >= name!.y + name!.height - 1 || actions!.x >= name!.x + name!.width - 1).toBe(true);
    await page.screenshot({ path: `storage/e2e-results/analyse-charles-${width}-${test.info().project.name}.png`, fullPage: true });
  }
  await type.selectOption('whisky/');
  await expect(panel.getByTestId('analyse-ia')).toHaveCount(0);
  await type.selectOption('global/');
  await expect(panel.getByTestId('analyse-ia')).toBeVisible();
  expect(calls).toBe(1);

  // Ce qui correspond déjà chez soi, puis les suggestions, sur le type regardé et sans rien demander d'office.
  await type.selectOption('whisky/');
  await panel.getByTestId('gouts-collection').locator('summary').click();
  await expect(panel.getByTestId('gouts-collection')).toContainText('sans IA');
  await panel.getByRole('link', { name: 'Découvrir selon mes goûts' }).click();
  await expect(page.getByRole('heading', { name: 'Les suggestions de Charles' })).toBeVisible();
  await expect(page.getByTestId('suggestion').getByLabel('Type de spiritueux')).toHaveValue('whisky');
  expect(calls).toBe(1);
});

test('prix suisses relevés, datés et sourcés, recherche simulée sans prix inventé (lot 9E)', async ({ page }) => {
  const name = `Envie prix ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/sommelier/conseils');
  await fillOffer(page, name);
  await precise(page);
  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('3');
  await fillPrice(page, '80');
  await page.getByLabel('Format de ce prix (cl, facultatif)').fill('70');
  await analyse(page);
  await expect(page.locator('.advice-result')).toContainText('Diversification');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();

  const wish = await openWish(page, name);
  const prices = wish.getByTestId('prix-envie');
  await expect(prices).toContainText('Aucun prix relevé : pas de verdict financier.');
  for (const [merchant, amount] of [
    ['Cave fictive A', '75'],
    ['Cave fictive B', '92.50'],
  ]) {
    await prices.getByRole('button', { name: 'Ajouter un prix relevé' }).click();
    await expect(prices.getByLabel('Format (cl, facultatif)')).toHaveValue(''); // aucun format supposé
    await prices.getByLabel('Format (cl, facultatif)').fill('70');
    await prices.getByLabel('Prix (CHF)').fill(amount);
    await prices.getByLabel('Vendeur').fill(merchant);
    await prices.getByRole('button', { name: 'Ajouter le prix' }).click();
    if (!(await prices.getByRole('list').isVisible())) await prices.getByText(/^Voir les relevés et sources/).click();
    await expect(prices.getByRole('listitem').filter({ hasText: merchant })).toBeVisible();
  }
  await expect(prices.getByTestId('prix-fourchette')).toContainText('75.00 – 92.50 CHF pour 70 cl (2 sources');
  await expect(prices.getByTestId('prix-fourchette')).toContainText('prix vu 80.00 CHF pour 70 cl : dans la fourchette relevée');

  await prices.getByRole('button', { name: 'Chercher des prix' }).click();
  const research = prices.getByTestId('prix-recherche');
  await expect(research).toContainText('Moteur simulé (aucune recherche web, aucun prix proposé)');
  await research.getByText('Données qui seraient transmises au moteur').click();
  await expect(research.locator('pre')).toContainText('"currency": "CHF"');
  await expect(research.getByRole('button', { name: 'Accepter' })).toHaveCount(0);

  await prices.getByRole('button', { name: 'Supprimer le relevé Cave fictive B' }).click();
  await expect(prices).toContainText('Une seule source récente : fourchette non établie.');
  await page.screenshot({ path: `storage/e2e-results/prix-envie-${test.info().project.name}.png`, fullPage: true });
  await dropWish(page, name);
});

test('liste d’envies : un choix après « sans IA » reste sans IA ; deux demandes au plus, choix compris (décision 0098)', async ({ page }) => {
  const stamp = `${test.info().project.name} ${Date.now()}`;
  const [a, b, x, y] = ['Alpha', 'Beta', 'XO', 'VSOP'].map((n) => `Envie ${n} ${stamp}`) as [string, string, string, string];
  const ai: string[] = [];
  page.on('request', (r) => r.method() === 'POST' && /\/ia(-directe)?\//.test(r.url()) && ai.push(new URL(r.url()).pathname.split('/').pop()!));
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, web: true, status: 'disponible', message: 'Prêt.', remaining_chf: 4.5 } }));
  await page.route('**/gestion/api/ia-directe/offre', (r) => r.fulfill({ json: { fields: [], story: null, classification: null, offer: null, conflicts: [], sources: [], sites: [], message: 'Aucun site lisible ne parle de cette bouteille.' } }));
  const c = (name: string) => ({ name, category: { slug: 'rhum', name: 'Rhum' }, country: 'Martinique', abv: 46, families: ['fruite'], axes: { fruite: 4 }, confidence: 'moyenne', about: null, qualities: [], cautions: [] });
  await page.route('**/gestion/api/ia-directe/identification', (r) => r.fulfill({ json: { source: 'Estimé par IA de mémoire, sans source', message: null, candidates: [c(x), c(y)] } }));
  const item = (name: string, price: number) => ({ name, bottle: name, price_chf: price, volume_cl: 70, abv: null, bundle: false });
  await page.route('**/gestion/api/conseils/offre/lien', (r) => r.fulfill({ json: { offer: { sure: true, items: [item(a, 59.9), item(b, 75)] } } }));
  const open = async (value: string) => {
    await page.goto('/gestion/sommelier/envies');
    await page.getByRole('button', { name: '+ Ajouter une envie' }).click();
    await page.getByLabel(OFFER).fill(value);
  };

  // Lien à plusieurs bouteilles, « sans IA » : le choix enregistre, avec le prix de la page, sans aucun appel.
  await open('https://boutique.exemple.invalid/lot');
  await page.getByRole('button', { name: 'Ajouter sans IA' }).click();
  const saved = page.waitForRequest((r) => r.url().endsWith('/conseils/envies') && r.method() === 'POST');
  await page.getByTestId('envie-choix').getByRole('button', { name: a }).click();
  expect((await saved).postDataJSON()).toMatchObject({ name: a, price_chf: 59.9 });
  await expect(page.getByText(`« ${a} » ajoutée à votre liste.`)).toBeVisible();
  expect(ai).toEqual([]);

  // Recherche vaine puis reconnaissance douteuse : deux demandes ; le choix garde ce qui est déjà décrit, sans troisième.
  await open(`Envie douteuse ${stamp}`);
  await page.getByRole('button', { name: 'Ajouter avec Charles' }).click();
  await expect(page.getByTestId('envie-choix')).toBeVisible();
  expect(ai).toEqual(['offre', 'identification']);
  // Insister, même en corrigeant le nom, ne réarme pas le compteur.
  await page.getByLabel(OFFER).fill(`Envie corrigée ${stamp}`);
  await page.getByRole('button', { name: 'Ajouter avec Charles' }).click();
  await expect(page.getByRole('alert')).toContainText('deux demandes de cette envie sont utilisées');
  expect(ai).toHaveLength(2);

  // Autre envie : le choix s'enregistre enrichi, toujours en deux demandes.
  await open(`Envie douteuse ${stamp}`);
  await page.getByRole('button', { name: 'Ajouter avec Charles' }).click();
  const enriched = page.waitForRequest((r) => r.url().endsWith('/conseils/envies') && r.method() === 'POST');
  await page.getByTestId('envie-choix').getByRole('button', { name: x }).click();
  expect((await enriched).postDataJSON()).toMatchObject({ name: x, category: 'rhum', axes: { fruite: 4 } });
  await expect(page.getByText(`« ${x} » ajoutée à votre liste.`)).toBeVisible();
  expect(ai).toHaveLength(4);

  // Photo : la lecture compte aussi. Étiquette douteuse, choix, recherche vaine : deux demandes, puis plus rien.
  await page.route('**/gestion/api/ia-directe/etiquettes', (r) => r.fulfill({ json: { fields: [], candidates: [x, y], category: 'rhum', unsure: true, story: null, page: null } }));
  await open('');
  await page.getByLabel('Prendre ou choisir une photo').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: Buffer.from('fictif') });
  await expect(page.getByTestId('envie-photo')).toContainText('Photo ajoutée, entière');
  await page.getByRole('button', { name: 'Ajouter avec Charles' }).click();
  await page.getByTestId('envie-choix').getByRole('button', { name: y }).click();
  await expect(page.getByRole('alert')).toContainText('vous pouvez l’ajouter sans IA');
  await page.getByRole('button', { name: 'Ajouter avec Charles' }).click();
  await expect(page.getByRole('alert')).toContainText('deux demandes de cette envie sont utilisées');
  expect(ai.slice(4)).toEqual(['etiquettes', 'offre']);
  for (const name of [x, a]) {
    await page.goto('/gestion/sommelier/envies');
    await dropWish(page, name);
  }
});

test('liste d’envies : ajout direct avec un seul nom, doublon dit, sans IA ni fiche (décision 0087)', async ({ page }) => {
  const name = `Envie directe ${test.info().project.name} ${Date.now()}`;
  const posted: string[] = [];
  page.on('request', (r) => r.method() === 'POST' && posted.push(new URL(r.url()).pathname));
  const add = async () => {
    await page.goto('/gestion/sommelier/envies');
    await page.getByRole('button', { name: '+ Ajouter une envie' }).click();
    await page.getByLabel(OFFER).fill(name);
    await page.getByRole('button', { name: 'Ajouter sans IA' }).click();
  };
  await add();
  // Retour à la liste, l'ajout dit ; le reste se fait dans son détail.
  await expect(page.getByText(`« ${name} » ajoutée à votre liste.`)).toBeVisible();
  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish).toHaveCount(1);
  await expect((await openWish(page, name)).getByRole('button', { name: 'Ajouter à ma collection' })).toBeVisible();
  await add();
  await expect(page.getByRole('alert')).toContainText('déjà dans votre liste d’envies');
  await expect(page.getByRole('button', { name: 'Ajouter quand même' })).toBeVisible();
  await page.screenshot({ path: `storage/e2e-results/envie-directe-${test.info().project.name}.png`, fullPage: true });
  await page.goto('/gestion/sommelier/envies');
  await expect(wish).toHaveCount(1);
  expect(posted.every((u) => u.endsWith('/conseils/envies'))).toBe(true);
  await dropWish(page, name);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
});
