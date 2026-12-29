import { expect, test } from '@playwright/test';
import { ADMIN_STATE, sectionLink } from './support';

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
  await expect(entries.locator('.tile-label')).toHaveText(['Mes goûts', 'Conseils d’achat', 'Ma liste d’envies']);
  await entries.getByRole('link', { name: /Conseils d’achat/ }).click();
  await expect(page).toHaveURL(/\/gestion\/sommelier\/conseils$/);
  await expect(page.getByRole('button', { name: 'Analyser une offre' })).toHaveAttribute('aria-pressed', 'true');

  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill('Bouteille envisagée');
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  const result = page.getByRole('status');
  await expect(result).toContainText('Informations insuffisantes');
  await expect(result).toContainText('Aucun prix : pas de verdict financier.');
  // Mandat du 28.12 : résultat en cinq points, ce qui n'est pas connu est dit.
  await expect(result.getByTestId('analyse-synthese').locator('dt')).toHaveText([
    'Adéquation à vos goûts',
    'Intérêt de la bouteille',
    'Complémentarité avec la collection',
    'Rapport qualité-prix',
    'Recommandation',
  ]);
  await expect(result.getByTestId('analyse-synthese')).toContainText('Le goût de cette bouteille n’est pas connu.');
  await expect(result).not.toContainText('élevée');

  await page.getByTestId('offre-avancee').locator('> summary').click();
  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Boisé' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Fumé' }).selectOption('0');
  await page.getByLabel('Prix proposé (CHF, facultatif)').fill('89');
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(result).not.toContainText('Informations insuffisantes');
  await expect(result).toContainText('pas de conclusion sur le rapport qualité-prix');
  await expect(result).toContainText('La décision vous appartient.');

  // Liste d'envies (lot 4b) : l'analyse est conservée, datée, réanalysable, puis retirée.
  const name = `Envie ${test.info().project.name}`;
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill(name);
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(result).toContainText(name);
  // Modifier un critère après l'analyse l'invalide : on ne peut pas garder A sous le nom de B.
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill(`${name} B`);
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Garder dans ma liste d’envies' })).toHaveCount(0);
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill(name);
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(result).toContainText(name);
  await page.getByLabel('Note pour la liste d’envies (facultatif)').fill('Vue chez le caviste');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await expect(page.getByRole('button', { name: 'Gardée dans ma liste d’envies' })).toBeDisabled();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();
  await expect(page.getByRole('heading', { name: 'Ma liste d’envies', level: 1 })).toBeVisible();
  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish).toContainText('Note : Vue chez le caviste');
  await expect(wish).toContainText('prix vu 89.00 CHF (non vérifié)');
  await wish.getByText(/Voir l’analyse du/).click();
  await expect(wish).toContainText('Par dimension');
  await expect(wish).toContainText('Affinité gustative');
  await wish.getByRole('button', { name: 'Refaire l’analyse' }).click();
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('réanalysée');
  await wish.getByLabel(`Statut de ${name}`).selectOption('achetee');
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('Statut mis à jour');
  await expect(wish).toHaveCount(0); // « Envies en cours » par défaut
  await page.getByRole('button', { name: 'Toutes' }).click();
  await expect(wish).toContainText('Achetée');
  page.once('dialog', (d) => void d.accept());
  await wish.getByRole('button', { name: 'Retirer' }).click();
  await expect(wish).toHaveCount(0);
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
  await expect(page.getByRole('button', { name: 'Demander une suggestion' })).toBeVisible();
  const tops = await page.getByRole('group', { name: 'Parcours' }).getByRole('button').evaluateAll((els) => els.map((e) => Math.round(e.getBoundingClientRect().top)));
  expect(tops).toHaveLength(2);
  expect(tops[0]).toBe(tops[1]);
  const field = page.getByLabel('Nom de la bouteille ou adresse du site marchand');
  const go = page.getByRole('button', { name: 'Analyser', exact: true });
  // Site non lu : le vrai serveur refuse sans requête, et la saisie prend le relais.
  await field.fill('https://caviste.exemple.invalid/bouteille-fictive');
  await go.click();
  await expect(page.getByTestId('offre-adresse')).toContainText('seul QoQa l’est');
  await expect(go).toBeDisabled();
  await page.getByLabel('Nom de la bouteille', { exact: true }).fill('Bouteille fictive du caviste');
  await go.click();
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Bouteille fictive du caviste');
  await expect(page.getByLabel(/Lien de référence/)).toHaveValue('https://caviste.exemple.invalid/bouteille-fictive');

  // Offre lue (réponse fictive) : deux bouteilles, l'hôte choisit ; prix, format et degré repris et modifiables.
  const item = (name: string, price: number | null) => ({ name, price_chf: price, volume_cl: 70, abv: 46.5, bundle: false });
  await page.route('**/gestion/api/conseils/offre/lien', (r) =>
    r.fulfill({ json: { offer: { seller: 'QoQa', url: 'https://www.qoqa.ch/fr/offers/4242', title: 'Offre fictive', status: 'en vente', read_at: '2026-12-29T09:00:00+01:00', more: 0, items: [item('Rhum Fictif Rokaj Cask Finish', 1234.5), item('Gin fictif', null)] } } }),
  );
  await field.fill('https://www.qoqa.ch/fr/offers/4242');
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await go.click();
  const read = page.getByTestId('offre-lue');
  await expect(read).toContainText('Lu sur QoQa');
  await read.getByRole('button', { name: /Rhum Fictif/ }).click();
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Rokaj Cask Finish');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('1234.5');
  await expect(page.getByText('lu sur l’offre').first()).toBeVisible();
  await page.getByTestId('offre-avancee').locator('> summary').click();
  await expect(page.getByLabel('Catégorie')).toHaveValue('rhum');
  await expect(page.getByText('écrit dans le nom')).toBeVisible();
  // Coquille proposée, jamais corrigée d'office.
  await page.getByRole('button', { name: 'Utiliser « Tokaj »' }).click();
  await expect(page.locator('.advice-result').getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Tokaj Cask Finish');
  // Autre bouteille : rien de la précédente ne reste.
  await field.fill('Bouteille sans rapport');
  await expect(page.getByLabel('Prix proposé (CHF, facultatif)')).toHaveValue('');
  await expect(page.getByLabel('Catégorie')).toHaveValue('');
  expect(outside).toEqual([]);
  await page.screenshot({ path: `storage/e2e-results/offre-lien-${test.info().project.name}.png`, fullPage: true });
});

test('nom seul avec l’IA : bouteille confirmée par l’hôte, profil dit estimé, idées de bouteilles sans prix (réponses fictives)', async ({ page }) => {
  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, status: 'disponible', message: 'Moteur réel prêt.', remaining_chf: 4.5 } }));
  let asked = 0;
  await page.route('**/gestion/api/ia-directe/identification', (r) => {
    asked++;
    return r.fulfill({ json: { source: 'Estimé par IA (Gemini) de mémoire, sans source : à confirmer', message: null, candidates: [{ name: 'Rhum Fictif Tokaj Cask Finish', category: { slug: 'rhum', name: 'Rhum' }, country: 'Martinique', abv: 46.2, families: ['fruite'], axes: { fruite: 4, boise: 3, douceur: 3 }, confidence: 'moyenne' }] } });
  });
  await page.goto('/gestion/sommelier/conseils');
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').pressSequentially('Rhum Fictif Rokaj');
  expect(asked).toBe(0);
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(page.locator('.advice-result')).toContainText('À préciser');
  await page.getByRole('button', { name: 'Reconnaître la bouteille avec l’IA' }).click();
  await expect(page.getByTestId('offre-candidats')).toContainText('certitude moyenne');
  await page.getByRole('button', { name: 'C’est Rhum Fictif Tokaj Cask Finish' }).click();
  const result = page.locator('.advice-result');
  await expect(result.getByRole('heading', { level: 3 })).toHaveText('Rhum Fictif Tokaj Cask Finish');
  await expect(result).not.toContainText('À préciser');
  await result.getByText('Voir le détail de l’analyse').click();
  await expect(result).toContainText('estimé, non vérifié');
  await page.getByTestId('offre-avancee').locator('> summary').click();
  await expect(page.getByText('estimé, à confirmer').first()).toBeVisible();
  await expect(page.getByLabel('Degré (% vol., facultatif)')).toHaveValue('46.2');
  expect(asked).toBe(1);
  await page.screenshot({ path: `storage/e2e-results/offre-nom-${test.info().project.name}.png`, fullPage: true });

  await page.route('**/gestion/api/ia-directe/suggestion', (r) => r.fulfill({ json: { source: 'Idées de l’IA (Gemini) de mémoire, à vérifier : ni prix ni disponibilité', message: null, ideas: [{ name: 'Rhum Fictif Rare', why: 'Fruité comme vous aimez.', check: 'Le millésime.', owned: false }] } }));
  await page.getByRole('button', { name: 'Demander une suggestion' }).click();
  await page.getByLabel('Ce que vous cherchez (facultatif)').fill('Rhum rare');
  await page.getByRole('button', { name: 'Proposer des bouteilles avec l’IA' }).click();
  await expect(page.getByTestId('idees-ia')).toContainText('Rhum Fictif Rare');
  await expect(page.getByTestId('idees-ia')).toContainText('ni prix ni disponibilité');
  await page.getByRole('button', { name: 'Proposer des pistes' }).click();
  await expect(page.getByTestId('suggestion')).toContainText('n’est pas pris en compte');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('une envie avec son lien devient une fiche de collection non publiée (lot 4c)', async ({ page }) => {
  const name = `Envie fiche ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/sommelier/conseils');
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill(name);
  await page.getByTestId('offre-avancee').locator('> summary').click();
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('3');
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(page.locator('.advice-result')).toContainText(name);
  await page.getByLabel('Lien de référence (facultatif)').fill('https://caviste.exemple.invalid/bouteille');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();

  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish.getByRole('link', { name: 'caviste.exemple.invalid/bouteille' })).toHaveAttribute('rel', /noopener/);
  await wish.getByRole('button', { name: 'Modifier' }).click();
  await wish.getByLabel('Note').fill('Prise au salon');
  await wish.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(wish).toContainText('Note : Prise au salon');

  await wish.getByRole('button', { name: 'Ajouter à ma collection' }).click();
  await wish.getByLabel('Catégorie de la fiche').selectOption({ label: 'Rhum' });
  // Le lien reste privé par défaut.
  await expect(wish.getByRole('checkbox', { name: /Ajouter le lien aux sources de la fiche/ })).not.toBeChecked();
  await wish.getByRole('button', { name: 'Créer la fiche' }).click();
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('créée dans votre collection, non publiée');
  await expect(wish).toContainText('Achetée');
  await expect(wish.getByRole('button', { name: 'Ajouter à ma collection' })).toHaveCount(0);
  await wish.getByRole('link', { name }).click();
  await expect(page.getByRole('dialog')).toContainText(name);
});

test('Mon sommelier : profils par catégorie, possédé et apprécié distingués (lot 6c)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const profil = page.getByTestId('profil-aromatique');
  await profil.getByTestId('gouts-details').locator('> summary').click();
  await expect(profil.getByRole('heading', { name: 'Profil global', level: 3 })).toBeVisible();
  await profil.getByLabel('Profil').selectOption('whisky/');
  await expect(profil.getByRole('heading', { name: 'Whisky', level: 3 })).toBeVisible();
  await expect(profil.getByTestId('possede-apprecie')).toContainText('Posséder une bouteille ne veut pas dire l’apprécier.');
  await expect(profil.getByTestId('dimensions-categorie')).toContainText('Tourbe');
  await expect(profil).not.toContainText('Port Royal Réserve');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('Mes goûts : synthèse lisible, « juste » et « à corriger » gardés, détail en second plan (mandat du 27.12)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const synthese = page.getByTestId('gouts-synthese');
  await expect(synthese.getByRole('heading', { name: 'Vous appréciez', exact: true, level: 4 })).toBeVisible();
  await expect(page.getByTestId('gouts-details')).not.toHaveAttribute('open', '');
  const first = synthese.getByTestId('conclusion').first();
  await first.getByRole('button', { name: 'À corriger' }).click();
  await first.getByLabel('Ce qui serait plus juste (facultatif)').fill('Seulement en finale');
  await first.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(first.getByRole('button', { name: 'À corriger' })).toHaveAttribute('aria-pressed', 'true');
  await expect(first).toContainText('Votre correction : Seulement en finale');
  // Retrouvé au retour (enregistré côté serveur, pour l'hôte connecté), puis retiré.
  await page.reload();
  const again = page.getByTestId('gouts-synthese').getByTestId('conclusion').first();
  await expect(again.getByRole('button', { name: 'À corriger' })).toHaveAttribute('aria-pressed', 'true');
  await again.getByRole('button', { name: 'Juste' }).click();
  await expect(again.getByRole('button', { name: 'Juste' })).toHaveAttribute('aria-pressed', 'true');
  await again.getByRole('button', { name: 'Juste' }).click();
  await expect(again.getByRole('button', { name: 'Juste' })).toHaveAttribute('aria-pressed', 'false');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('Conseils d’achat : « Demander une suggestion » donne des pistes locales, sans référence inventée', async ({ page }) => {
  const outside: string[] = [];
  page.on('request', (r) => {
    if (/^https?:/.test(r.url()) && !r.url().includes('127.0.0.1') && !r.url().includes('localhost')) outside.push(r.url());
  });
  await page.goto('/gestion/sommelier/conseils');
  await page.getByRole('button', { name: 'Demander une suggestion' }).click();
  const panel = page.getByTestId('suggestion');
  await panel.getByLabel('Ce que vous cherchez (facultatif)').fill('Un whisky pour l’hiver');
  await panel.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await panel.getByLabel('Budget (CHF, facultatif)').fill('80');
  await panel.getByRole('button', { name: 'Proposer des pistes' }).click();
  const result = panel.getByRole('status');
  await expect(result.getByRole('heading', { name: 'À rechercher' })).toBeVisible();
  await expect(result).toContainText('ce ne sont pas des bouteilles');
  await expect(result.getByRole('link', { name: 'Voir ma liste d’envies' })).toBeVisible();
  expect(outside).toEqual([]);
});

test('Mes goûts : lecture du sommelier simulée, prudente, données transmissibles consultables (lot 9C)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const panel = page.getByTestId('gouts-synthese').getByTestId('lecture-sommelier');
  await panel.getByRole('button', { name: 'Lecture du sommelier' }).click();
  await expect(panel).toContainText('Moteur simulé');
  await expect(panel).toContainText('Ce que vous possédez n’est pas ce que vous appréciez');
  await panel.getByText('Données qui seraient transmises au moteur').click();
  await expect(panel.locator('pre')).toContainText('"profile": "individuel"');
  await expect(panel.locator('pre')).not.toContainText('price');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('lecture du sommelier liée au profil affiché, même si la réponse arrive après un changement de filtre (lot 9C)', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  const profil = page.getByTestId('profil-aromatique');
  let release: () => void = () => {};
  const held = new Promise<void>((r) => (release = r));
  await page.route('**/gestion/api/conseils/lecture', async (route) => {
    await held;
    await route.continue();
  });
  const panel = page.getByTestId('lecture-sommelier');
  await panel.getByRole('button', { name: 'Lecture du sommelier' }).click();
  // Filtre changé pendant la demande globale : la réponse globale ne s'affiche pas sous « Whisky ».
  await profil.getByLabel('Profil').selectOption('whisky/');
  await expect(panel).toHaveAttribute('data-scope', 'whisky/');
  release();
  await page.waitForTimeout(500);
  await expect(panel).not.toContainText('Moteur simulé');
  await page.unroute('**/gestion/api/conseils/lecture');
  await panel.getByRole('button', { name: 'Lecture du sommelier' }).click();
  await expect(panel).toContainText('Moteur simulé');
  await panel.getByText('Données qui seraient transmises au moteur').click();
  await expect(panel.locator('pre')).toContainText('"scope": "whisky"');
});

test('prix suisses relevés, datés et sourcés, recherche simulée sans prix inventé (lot 9E)', async ({ page }) => {
  const name = `Envie prix ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/sommelier/conseils');
  await page.getByLabel('Nom de la bouteille ou adresse du site marchand').fill(name);
  await page.getByTestId('offre-avancee').locator('> summary').click();
  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('3');
  await page.getByLabel('Prix proposé (CHF, facultatif)').fill('80');
  await page.getByLabel('Format de ce prix (cl, facultatif)').fill('70');
  await page.getByRole('button', { name: 'Analyser', exact: true }).click();
  await expect(page.locator('.advice-result')).toContainText('Diversification');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await page.getByRole('link', { name: 'Voir ma liste d’envies' }).click();

  const wish = page.getByTestId('wish').filter({ hasText: name });
  await wish.getByText('Prix en Suisse').click();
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
    await expect(wish.getByText('Prix en Suisse')).toBeVisible();
    if (!(await prices.isVisible())) await wish.getByText('Prix en Suisse').click();
  }
  await expect(prices.getByTestId('prix-fourchette')).toContainText('75.00 – 92.50 CHF pour 70 cl (2 sources');
  await expect(prices.getByTestId('prix-fourchette')).toContainText('prix vu 80.00 CHF pour 70 cl : dans la fourchette relevée');
  await expect(prices).toContainText('ne décide ni ne passe aucun achat');

  await prices.getByRole('button', { name: 'Chercher des prix' }).click();
  const research = prices.getByTestId('prix-recherche');
  await expect(research).toContainText('Moteur simulé (aucune recherche web, aucun prix proposé)');
  await research.getByText('Données qui seraient transmises au moteur').click();
  await expect(research.locator('pre')).toContainText('"currency": "CHF"');
  await expect(research.getByRole('button', { name: 'Accepter' })).toHaveCount(0);

  await prices.getByRole('button', { name: 'Supprimer le relevé Cave fictive B' }).click();
  if (!(await prices.isVisible())) await wish.getByText('Prix en Suisse').click();
  await expect(prices).toContainText('Une seule source récente : fourchette non établie.');
  await page.screenshot({ path: `storage/e2e-results/prix-envie-${test.info().project.name}.png`, fullPage: true });
  page.once('dialog', (d) => void d.accept());
  await wish.getByRole('button', { name: 'Retirer', exact: true }).click();
  await expect(wish).toHaveCount(0);
});
