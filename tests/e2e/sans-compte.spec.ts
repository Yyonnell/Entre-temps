import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { ADMIN_STATE, artisan, carnetPage } from './support';

/** Invités sans compte (mandat du 28.12, décision 0056) : souvenirs locaux, avis anonyme, inscription, rattachement. */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');
const KEY = 'et.carte.souvenirs';
const drafts = (page: Page) => page.evaluate((k) => JSON.parse(localStorage.getItem(k) ?? '{"tastings":[],"favorites":[]}') as { tastings: unknown[]; favorites: unknown[] }, KEY);

/** Dernier e-mail simulé reçu à cette adresse et contenant ce motif. */
async function mailTo(email: string, pattern: RegExp): Promise<string> {
  let found: string | null = null;
  await expect
    .poll(() => {
      const log = readFileSync('storage/logs/e2e-mail.log', { encoding: 'utf8', flag: 'a+' });
      const block = log.split(/\[\d{4}-\d{2}-\d{2}[^\]]*\]/).filter((b) => b.includes(`To: ${email}`) && pattern.test(b)).at(-1);
      found = block ?? null;
      return found;
    })
    .not.toBeNull();
  return found!;
}

async function openBottle(page: Page, name: string) {
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.locator('article.bottle').filter({ hasText: name }).getByRole('button').first().click();
  const zone = page.getByRole('dialog').first();
  await expect(zone).toBeVisible();
  return zone;
}

async function taste(page: Page, name: string, rating: string, date: string, comment = '') {
  const zone = await openBottle(page, name);
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByLabel('Date de la dégustation').fill(date);
  await zone.getByText(rating).click();
  if (comment) await zone.getByLabel('Commentaire (facultatif)').fill(comment);
  await zone.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(zone.getByRole('status')).toContainText('gardée sur cet appareil');
  return zone;
}

const closeFiche = (page: Page) => page.getByRole('dialog').getByRole('button', { name: 'Fermer la fiche' }).click();

test.setTimeout(120_000);

test('sans compte : plusieurs avis envoyés sans nom, réponse perdue rejouée, inscription, rattachement sans doublon, suppression', async ({ browser, baseURL }, testInfo) => {
  const tag = `${testInfo.project.name}-${Date.now()}`;
  const email = `sans-compte-${tag}@exemple.invalid`;
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  const sentToServer: string[] = [];
  page.on('request', (r) => r.method() !== 'GET' && sentToServer.push(new URL(r.url()).pathname));
  await page.goto(path(artisan('card:link', `E2E sans compte ${tag}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await expect(page.getByTestId('proposer-sauvegarde')).toHaveCount(0);

  // 1. Une évaluation gardée pour soi avant la décision 0094 : elle reste privée tant que l'invité ne l'envoie pas.
  await taste(page, 'Glen d’Or', 'Très apprécié', '2026-12-01');
  await expect(page.getByTestId('partage-avis')).toContainText('Avis envoyé');
  await page.getByRole('button', { name: 'Retirer l’envoi' }).click();
  await expect(page.getByTestId('partage-avis')).toContainText('tes hôtes ne le voient pas');
  await closeFiche(page);
  sentToServer.length = 0;

  // 2. Nouvelle évaluation : annoncée visible, puis envoyée d'elle-même sans nom. Première réponse perdue : l'échec est dit,
  // et le nouvel essai ne crée pas de doublon.
  let lost = false;
  await page.route('**/api/card/moi/avis-anonymes', async (route) => {
    if (lost) return route.continue();
    lost = true;
    await route.fetch();
    await route.abort('connectionreset');
  });
  let zone = await taste(page, 'Glen d’Or', 'Peu apprécié', '2026-12-20', `Avis ${tag}`);
  await expect(zone.getByTestId('carnet-tasting')).toHaveCount(2);
  await zone.getByRole('button', { name: 'Favori' }).click();
  await expect(zone.getByRole('button', { name: 'Favori' })).toHaveAttribute('aria-pressed', 'true');
  await expect(zone.getByText('effacer ses données les supprime')).toBeVisible();
  // Le favori n'est transmis à personne.
  expect(sentToServer.filter((p) => p.includes('/moi'))).toEqual(['/api/card/moi/avis-anonymes']);
  const share = zone.getByTestId('partage-avis').first(); // la plus récente en tête
  await expect(share).toContainText('Pas encore envoyé à tes hôtes');
  await share.getByRole('button', { name: 'Réessayer l’envoi' }).click();
  await expect(share).toContainText('Avis envoyé à tes hôtes, sans ton nom');
  await closeFiche(page);

  // 3. Proposition compacte, reportable ; elle revient dans Mon carnet.
  const banner = page.getByTestId('proposer-sauvegarde');
  await expect(banner).toContainText('2 dégustations gardées');
  await page.screenshot({ path: `storage/e2e-results/sans-compte-carte-${testInfo.project.name}.png` });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  await banner.getByRole('button', { name: 'Plus tard' }).click();
  await expect(banner).toHaveCount(0);
  await page.reload();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await expect(banner).toHaveCount(0);
  await carnetPage(page, 'Mes dégustations');
  const local = page.getByTestId('carnet-local');
  await expect(local.getByTestId('carnet-tasting')).toHaveCount(2);
  await page.screenshot({ path: `storage/e2e-results/sans-compte-carnet-${testInfo.project.name}.png`, fullPage: true });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

  // 4. En gestion : un seul avis, marqué anonyme ; celui qui est resté privé n'y est pas.
  const admin = await browser.newContext({ baseURL, storageState: ADMIN_STATE });
  const desk = await admin.newPage();
  await desk.goto('/gestion/avis');
  await desk.getByRole('button', { name: /^Avis anonymes/ }).click();
  const anonymous = desk.getByTestId('review-anonymous').filter({ hasText: `Avis ${tag}` });
  await expect(anonymous).toHaveCount(1);
  await expect(anonymous).toContainText('Anonyme');

  // 5. Inscription immédiate : carnet ouvert aussitôt. Le premier rattachement échoue après l'enregistrement :
  // les souvenirs restent, puis un seul exemplaire.
  let cut = false;
  await context.route('**/carnet/rattachement', async (route) => {
    if (cut) return route.continue();
    cut = true;
    await route.fetch();
    await route.abort('connectionreset');
  });
  await page.locator('.carnet-back').click();
  const form = page.getByRole('form', { name: 'Créer mon carnet' });
  await form.getByLabel('Prénom').fill('Camille');
  await form.getByLabel('E-mail').fill(email);
  await form.getByLabel(/^Mot de passe/).fill('souvenirs-de-cave');
  await form.getByLabel('Confirmation').fill('souvenirs-de-cave');
  await expect(form.getByTestId('inscription-information')).toContainText('visible par les hôtes');
  await form.scrollIntoViewIfNeeded();
  await page.screenshot({ path: `storage/e2e-results/inscription-${testInfo.project.name}.png`, fullPage: true });
  await form.getByRole('button', { name: 'Créer mon carnet' }).click();
  await expect(page.locator('.carnet-who')).toContainText('Bonjour Camille');
  // Bienvenue : informatif, aucun accès transmis à une adresse non vérifiée.
  expect(await mailTo(email, /Bienvenue/)).not.toMatch(/#(acces|carnet)=/);
  await expect(page.getByText('attendent encore de rejoindre ton carnet')).toBeVisible();
  expect((await drafts(page)).tastings).toHaveLength(2);
  await page.getByRole('button', { name: 'Réessayer' }).click();
  await carnetPage(page, 'Mes favoris');
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await page.screenshot({ path: `storage/e2e-results/carnet-favoris-${testInfo.project.name}.png` });
  await carnetPage(page, 'Mes dégustations');
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(2);
  await expect(page.locator('.carnet-day')).toHaveCount(2);
  await expect.poll(async () => (await drafts(page)).tastings.length).toBe(0);
  await expect(page.getByTestId('carnet-tasting').filter({ hasText: 'Avis envoyé anonymement' })).toHaveCount(1);

  await expect(page.getByTestId('carnet-tasting').filter({ hasText: 'Privé : tes hôtes ne le voient pas.' })).toHaveCount(1);

  // 6. En gestion, l'avis envoyé reste anonyme et unique ; l'autre et le favori restent privés.
  await desk.reload();
  await desk.getByRole('button', { name: /^Avis anonymes/ }).click();
  await expect(anonymous).toHaveCount(1);
  await desk.getByRole('button', { name: /^Évaluations/ }).click();
  await expect(desk.getByRole('group', { name: 'Regrouper' })).toBeVisible();
  await expect(desk.getByTestId('review-tasting').filter({ hasText: email })).toHaveCount(0);
  await expect(desk.getByTestId('review-tasting').filter({ hasText: `Avis ${tag}` })).toHaveCount(0);
  await desk.getByRole('button', { name: /^Favoris/ }).click();
  await expect(desk.getByTestId('review-favorite').filter({ hasText: email })).toHaveCount(0);

  // 7. Suppression par l'invité : l'avis anonyme disparaît aussi.
  page.once('dialog', (d) => void d.accept());
  await page.getByTestId('carnet-tasting').filter({ hasText: `Avis ${tag}` }).getByRole('button', { name: 'Supprimer' }).click();
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(1);
  await desk.reload();
  await desk.getByRole('button', { name: /^Avis anonymes/ }).click();
  await expect(desk.getByText('Aucun avis anonyme pour ces filtres.').or(desk.getByTestId('review-anonymous').first())).toBeVisible();
  await expect(anonymous).toHaveCount(0);

  // 8. Déconnexion, nouvelle dégustation sans compte, connexion par mot de passe : elle rejoint le carnet.
  await carnetPage(page, 'Mes paramètres');
  await page.screenshot({ path: `storage/e2e-results/carnet-reglages-${testInfo.project.name}.png`, fullPage: true });
  await page.getByRole('button', { name: 'Me déconnecter de cet appareil' }).click();
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(0);
  zone = await taste(page, 'Kumo', 'Agréable', '2026-12-22');
  await zone.getByRole('button', { name: 'Sauvegarder mes dégustations' }).click();
  await page.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await page.getByLabel('Ton adresse e-mail').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill('souvenirs-de-cave');
  await page.getByRole('button', { name: 'Me connecter' }).click();
  await expect(page.locator('.carnet-who')).toContainText('Bonjour Camille');
  await expect(page.locator('.entry').first()).toContainText('2 dégustations');
  await page.screenshot({ path: `storage/e2e-results/carnet-accueil-${testInfo.project.name}.png` });
  await carnetPage(page, 'Mes dégustations');
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(2);
  await context.close();
  await admin.close();
});

test('sans compte : hors réseau tout reste sur l’appareil, un avis se retire, un autre appareil ne voit rien', async ({ browser, baseURL }, testInfo) => {
  const card = path(artisan('card:link', `E2E hors réseau ${testInfo.project.name}`));
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(card);
  await expect(page.locator('article.bottle').first()).toBeVisible();

  await page.route('**/api/card/**', (route) => route.abort('internetdisconnected'));
  const zone = await taste(page, 'Kumo', 'Coup de cœur', '2026-12-24');
  const share = zone.getByTestId('partage-avis').first(); // la plus récente en tête
  await expect(zone.getByRole('status')).toContainText('L’envoi à tes hôtes n’a pas abouti');
  await share.getByRole('button', { name: 'Réessayer l’envoi' }).click();
  await expect(share.getByRole('alert')).toBeVisible();
  await page.unroute('**/api/card/**');
  await share.getByRole('button', { name: 'Réessayer l’envoi' }).click();
  await share.getByRole('button', { name: 'Retirer l’envoi' }).click();
  await expect(share).toContainText('tes hôtes ne le voient pas');
  await closeFiche(page);

  // Suppression locale.
  await carnetPage(page, 'Mes dégustations');
  page.once('dialog', (d) => void d.accept());
  await page.getByTestId('carnet-tasting').getByRole('button', { name: 'Supprimer' }).click();
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(0);

  const other = await (await browser.newContext({ baseURL })).newPage();
  await other.goto(card);
  await expect(other.locator('article.bottle').first()).toBeVisible();
  await other.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(other.getByTestId('carnet-tasting')).toHaveCount(0);
  await context.close();
});

test('sans compte : envoi refusé pour l’instant (limite) puis inscription : l’avis reste ici, se réessaie, et n’existe qu’une fois', async ({ browser, baseURL }, testInfo) => {
  const tag = `${testInfo.project.name}-${Date.now()}`;
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(path(artisan('card:link', `E2E limite ${tag}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  // Limite atteinte, d'abord ; ensuite, l'avis arrive mais la réponse se perd ; enfin, tout passe.
  let state: 'limite' | 'perdue' | 'ouverte' = 'limite';
  await context.route('**/api/card/moi/avis-anonymes**', async (route) => {
    if (state === 'limite') return route.fulfill({ status: 429, json: { error: 'too_many_reviews' } });
    if (state === 'ouverte') return route.continue();
    await route.fetch();
    await route.abort('connectionreset');
  });
  const zone = await taste(page, 'Kumo', 'Agréable', '2026-12-23', `Limite ${tag}`);
  await expect(zone.getByRole('status')).toContainText('L’envoi à tes hôtes n’a pas abouti');
  await closeFiche(page);
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  const form = page.getByRole('form', { name: 'Créer mon carnet' });
  await form.getByLabel('Prénom').fill('Camille');
  await form.getByLabel('E-mail').fill(`limite-${tag}@exemple.invalid`);
  await form.getByLabel(/^Mot de passe/).fill('souvenirs-de-cave');
  await form.getByLabel('Confirmation').fill('souvenirs-de-cave');
  await form.getByRole('button', { name: 'Créer mon carnet' }).click();
  await expect(page.locator('.carnet-who')).toContainText('Bonjour Camille');
  // Rien n'est classé privé en silence : l'avis attend ici, avec sa preuve, et c'est dit.
  const held = page.getByText('n’ont pas encore pu être envoyées à tes hôtes');
  await expect(held).toBeVisible();
  expect((await drafts(page)).tastings).toEqual([expect.objectContaining({ told: true, secret: expect.stringMatching(/^[\w-]{43}$/) })]);
  await page.screenshot({ path: `storage/e2e-results/carnet-avis-en-attente-${testInfo.project.name}.png` });
  state = 'perdue';
  await page.getByRole('button', { name: 'Réessayer' }).click();
  await expect(page.getByRole('button', { name: 'Réessayer' })).toBeVisible();
  expect((await drafts(page)).tastings).toHaveLength(1);
  state = 'ouverte';
  await page.getByRole('button', { name: 'Réessayer' }).click();
  await expect(held).toHaveCount(0);
  await expect.poll(async () => (await drafts(page)).tastings.length).toBe(0);
  await carnetPage(page, 'Mes dégustations');
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(1);
  await expect(page.getByTestId('carnet-tasting')).toContainText('Avis envoyé anonymement');
  const desk = await (await browser.newContext({ baseURL, storageState: ADMIN_STATE })).newPage();
  await desk.goto('/gestion/avis');
  await desk.getByRole('button', { name: /^Avis anonymes/ }).click();
  await expect(desk.getByTestId('review-anonymous').filter({ hasText: `Limite ${tag}` })).toHaveCount(1);
  await Promise.all([context.close(), desk.context().close()]);
});

test('adresse jamais confirmée : le lien ne l’ouvre que là où il l’est déjà ; sinon, un hôte rend tout le carnet', async ({ browser, baseURL }, testInfo) => {
  const card = path(artisan('card:link', `E2E adresse ${testInfo.project.name}`));
  const register = async (email: string) => {
    const page = await (await browser.newContext({ baseURL })).newPage();
    await page.goto(card);
    await expect(page.locator('article.bottle').first()).toBeVisible();
    await taste(page, 'Glen d’Or', 'Très apprécié', '2026-12-01');
    await closeFiche(page);
    await page.getByRole('button', { name: 'Mon carnet' }).click();
    const form = page.getByRole('form', { name: 'Créer mon carnet' });
    await form.getByLabel('Prénom').fill('Camille');
    await form.getByLabel('E-mail').fill(email);
    await form.getByLabel(/^Mot de passe/).fill('souvenirs-de-cave');
    await form.getByLabel('Confirmation').fill('souvenirs-de-cave');
    await form.getByRole('button', { name: 'Créer mon carnet' }).click();
    await expect(page.locator('.entry').first()).toContainText('1 dégustation');
    return page;
  };
  const link = async (email: string) => `/${(await mailTo(email, /#carnet=/)).match(/#carnet=[A-Za-z0-9_-]{43}/)![0]}`;
  const openLink = async (page: Page, url: string) => {
    await page.goto('about:blank');
    await page.goto(url);
  };

  /** « Mot de passe oublié ? » demandé depuis un appareil inconnu. */
  const forgot = async (email: string) => {
    const other = await (await browser.newContext({ baseURL })).newPage();
    await other.goto(card);
    await other.getByRole('button', { name: 'Mon carnet' }).click();
    await other.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
    await other.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
    await other.getByLabel('Ton adresse e-mail').fill(email);
    await other.getByRole('button', { name: 'Recevoir mon lien' }).click();
    await expect(other.getByText('Si l’adresse est valide')).toBeVisible();
    return other;
  };

  // 1. Dans le carnet ouvert : tout est gardé.
  const kept = `confirme-${testInfo.project.name}-${Date.now()}@exemple.invalid`;
  const page = await register(kept);
  const elsewhere = await forgot(kept);
  await openLink(page, await link(kept));
  await expect(page.locator('.carnet-who')).toContainText('Bonjour Camille');
  await expect(page.locator('.entry').first()).toContainText('1 dégustation');

  // 2. Ailleurs, par « Mot de passe oublié ? » : rien n'est ouvert ni effacé, l'invité est renvoyé vers ses hôtes.
  const taken = `ailleurs-${testInfo.project.name}-${Date.now()}@exemple.invalid`;
  const old = await register(taken);
  const mine = await forgot(taken);
  await openLink(mine, await link(taken));
  await expect(mine.getByTestId('lien-hote')).toContainText('Demande à tes hôtes');
  await mine.screenshot({ path: `storage/e2e-results/carnet-lien-hote-${testInfo.project.name}.png` });
  await old.reload();
  await old.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(old.locator('.entry').first()).toContainText('1 dégustation');

  // 3. L'hôte corrige l'adresse et envoie un lien (décision 0064) : carnet entier retrouvé sur un appareil inconnu.
  const wrong = `faute-${testInfo.project.name}-${Date.now()}@exemple.invalid`;
  const right = wrong.replace('faute', 'juste');
  const lost = await register(wrong);
  const desk = await (await browser.newContext({ baseURL, storageState: ADMIN_STATE })).newPage();
  await desk.goto('/gestion/invites');
  const row = desk.getByTestId('guest').filter({ hasText: wrong });
  await row.getByRole('button', { name: 'Déplier le compte de Camille' }).click();
  await row.getByRole('button', { name: 'Corriger l’adresse ou le mot de passe' }).click();
  await row.getByLabel('Adresse e-mail (corrigez-la au besoin)').fill(right);
  await row.scrollIntoViewIfNeeded();
  await desk.screenshot({ path: `storage/e2e-results/gestion-lien-invite-${testInfo.project.name}.png` });
  expect(await desk.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  await row.getByRole('button', { name: 'Envoyer le lien' }).click();
  await expect(row).toContainText(`Lien envoyé à ${right}, pas encore ouvert.`);
  const fresh = await (await browser.newContext({ baseURL })).newPage();
  await fresh.goto(card);
  await expect(fresh.locator('article.bottle').first()).toBeVisible();
  await openLink(fresh, await link(right));
  await expect(fresh.locator('.carnet-who')).toContainText('Bonjour Camille');
  await expect(fresh.locator('.entry').first()).toContainText('1 dégustation');
  await expect(fresh.getByRole('heading', { name: 'Choisis ton mot de passe' })).toBeVisible();
  await lost.reload();
  await lost.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(lost.getByRole('form', { name: 'Créer mon carnet' })).toBeVisible();
  await Promise.all([page, elsewhere, old, mine, lost, desk, fresh].map((p) => p.context().close()));
});
