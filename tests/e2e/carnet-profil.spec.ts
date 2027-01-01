import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { artisan, carnetPage, editRequest, openAromas, suggest } from './support';

/**
 * Lot 3d, décision 0061 : profil gustatif actif par défaut, désactivable. Dans Mon carnet, il est déduit des
 * appréciations, corrigeable, puis utilisé par « Me conseiller » seulement à la demande de l'invité.
 */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');

async function lastLink(email: string): Promise<string> {
  let found: string | null = null;
  await expect
    .poll(() => {
      const log = readFileSync('storage/logs/e2e-mail.log', { encoding: 'utf8', flag: 'a+' });
      const blocks = log.split(/\[\d{4}-\d{2}-\d{2}[^\]]*\]/).filter((b) => b.includes(`To: ${email}`));
      const match = blocks.at(-1)?.match(/#carnet=([A-Za-z0-9_-]{43})/);
      found = match ? `/#carnet=${match[1]}` : null;
      return found;
    })
    .not.toBeNull();
  return found!;
}

test.setTimeout(120_000);

test('profil gustatif : facultatif, déduit, corrigeable, utilisé par Me conseiller à la demande', async ({ browser, baseURL }, testInfo) => {
  const email = `profil-${testInfo.project.name}@exemple.invalid`;
  const cardUrl = path(artisan('card:link', `E2E profil ${testInfo.project.name}`));
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(cardUrl);
  await expect(page.locator('article.bottle')).toHaveCount(8);

  // Sans identification, « Me conseiller » ne fait aucune requête tant que l'invité ne demande rien.
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  const advisor = page.locator('.advisor');
  const mode = advisor.locator('.advisor-mode input:checked');
  const chooseMode = async (label: string) => {
    await editRequest(page);
    await advisor.getByRole('radio', { name: label }).click();
    await openAromas(page);
  };
  await expect(advisor.locator('.advisor-mode-name')).toHaveText(['Rester dans mon profil', 'Découvrir d’autres horizons', 'Sans préférence de profil']);
  await expect(mode).toHaveValue('none');
  await chooseMode('Rester dans mon profil');
  await expect(advisor.getByTestId('advisor-profile')).toContainText('Ouvre d’abord');
  await advisor.getByTestId('advisor-profile').getByRole('button', { name: 'Mon carnet' }).click();

  // Identification par lien e-mail.
  const carnet = page.locator('.carnet');
  await carnet.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await carnet.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await carnet.getByLabel('Ton adresse e-mail').fill(email);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  await page.goto('about:blank');
  await page.goto(await lastLink(email));
  await expect(page.locator('.carnet-who')).toContainText('p•••@exemple.invalid');

  // Un coup de cœur sur Glen d'Or.
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  const fiche = page.getByRole('dialog').first();
  const zone = fiche;
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByText('Coup de cœur').click();
  await zone.getByRole('button', { name: 'Enregistrer dans mon carnet' }).click();
  await expect(zone.getByRole('status')).toContainText('Dégustation ajoutée');
  // Accord avec ses goûts (décision 0095) : un seul avis ne permet pas de conclure, et la fiche le dit.
  await expect(fiche.getByTestId('fiche-accord')).toContainText('Pas encore assez d’éléments');
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();

  // Profil actif par défaut (décision 0061), encore privé car ouvert sans en avoir été informé : un geste le valide (0094).
  await carnetPage(page, 'Mon profil gustatif');
  const profile = carnet.locator('.carnet-profile');
  await expect(profile.getByTestId('profile-few')).toContainText('Profil en construction');
  await expect(profile.getByLabel('Partager mon profil avec mes hôtes')).toHaveCount(0);
  await expect(profile.getByTestId('profil-prive')).toContainText('resté privé');
  await profile.getByRole('button', { name: 'Valider mon profil' }).click();
  await expect(profile.getByTestId('profil-prive')).toHaveCount(0);
  await expect(profile).toContainText('Ton profil gustatif actif est visible par les hôtes, jamais par les autres invités.');
  // « L'analyse de Charles » (décision 0096) : même structure qu'en gestion ; trop peu d'avis, aucun goût affirmé ni appel proposé.
  await expect(profile.getByRole('heading', { name: 'Ce que disent tes avis' })).toBeAttached();
  await expect(profile.getByTestId('signature-aromatique')).toHaveCount(0);
  await expect(profile.getByTestId('approfondir')).toHaveCount(0);
  // Huit échelles, un axe sans information dit inconnu plutôt que zéro.
  const scales = profile.getByTestId('profil-echelle');
  await expect(scales).toHaveCount(8);
  await profile.getByText('Détails : d’où viennent ces niveaux').click();
  const axis = profile.getByTestId('profile-axis').first();
  await expect(axis).toContainText('Glen d’Or');
  const taste = (await axis.locator('strong').textContent())!;
  // Correction : la déduction n'est plus utilisée, la note d'origine reste. Rien ne change avant « Valider ».
  const adjust = profile.getByRole('button', { name: 'Ajuster mes préférences' });
  await adjust.click();
  await expect(profile.getByRole('button', { name: 'Valider' })).toBeDisabled();
  await profile.getByRole('button', { name: `${taste} : ne pas en tenir compte` }).click();
  await profile.getByRole('button', { name: 'Valider' }).click();
  await expect(adjust).toBeVisible();
  await expect(scales.filter({ hasText: 'Ignoré' })).toHaveCount(1);
  await expect(axis).toContainText('Tu as choisi de ne pas en tenir compte');
  await adjust.click();
  await expect(profile.getByRole('button', { name: 'Réinitialiser mes corrections' })).toBeVisible();
  await profile.getByRole('button', { name: 'Annuler' }).click();
  const size = page.viewportSize()!;
  for (const width of [320, size.width]) {
    await page.setViewportSize({ width, height: size.height });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  }
  await page.screenshot({ path: `storage/e2e-results/carnet-profil-${testInfo.project.name}.png`, fullPage: true });
  // Un seul type (décision 0082) : trop peu d'avis, dit tel quel ; ni correction possible, ni valeur inventée.
  await profile.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await expect(profile.getByTestId('profile-few')).toContainText('il en faut 3');
  await expect(adjust).toHaveCount(0);
  await expect(profile.getByRole('button', { name: 'Ajuster pour tous les spiritueux' })).toBeVisible();
  // Conseil demandé depuis ce type : le profil et le type suivent, l'IA n'est pas lancée.
  await profile.getByRole('button', { name: 'Me conseiller selon mes goûts' }).click();
  await expect(mode).toHaveValue('profile');
  await expect(advisor.getByLabel('Type de spiritueux')).toHaveValue('whisky');
  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await carnetPage(page, 'Mon profil gustatif');
  await expect(profile.getByLabel('Type de spiritueux')).toHaveValue('');
  await expect(scales.filter({ hasText: 'Ignoré' })).toHaveCount(1);
  await carnetPage(page, 'Mes dégustations');
  await expect(carnet.getByTestId('carnet-tasting').first()).toContainText('Coup de cœur');

  // Me conseiller : profil disponible, donc pris en compte d'office (décision 0066), au choix dedans ou ailleurs.
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await expect(mode).toHaveValue('profile');
  await openAromas(page);
  await expect(advisor.locator('.axis-pick.from-profile').first()).toBeVisible();
  await chooseMode('Découvrir d’autres horizons');
  await expect(advisor.locator('.axis-pick.from-profile')).toHaveCount(0);
  await suggest(page);
  await expect(advisor.getByTestId('advisor-kind').first()).toBeVisible();
  await expect(advisor.locator('.advisor-results')).not.toContainText('Glen d’Or');
  for (const kind of await advisor.getByTestId('advisor-kind').allTextContents()) expect(kind).toBe('À découvrir');
  await page.screenshot({ path: `storage/e2e-results/conseil-horizons-${testInfo.project.name}.png` });
  await chooseMode('Rester dans mon profil');
  // Écarté par l'invité : il ne revient pas de lui-même.
  await chooseMode('Sans préférence de profil');
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await expect(mode).toHaveValue('none');
  await expect(advisor.getByTestId('advisor-kind')).toHaveCount(0);
  // Tous les axes réglés à la main avant l'usage du profil : ils devront revenir inchangés.
  const picks = advisor.locator('.axis-pick');
  const total = await picks.count();
  // Clic sur la pastille elle-même, sans forcer : la page change de hauteur quand les suggestions se recalculent, et un
  // clic forcé peut alors tomber à côté.
  const choose = async (i: number, level: string) => {
    await picks.nth(i).getByTitle(level, { exact: true }).click();
    await expect(picks.nth(i).getByTitle(level, { exact: true }).getByRole('radio')).toBeChecked();
  };
  for (let i = 0; i < total; i++) await choose(i, 'Faible');
  await chooseMode('Rester dans mon profil');
  await expect(picks.first()).toContainText('Faible · ajusté');
  await choose(0, 'Marqué');
  await choose(1, 'Peu importe');
  await expect(advisor.locator('.axis-pick-level').getByText('Faible · ajusté', { exact: true })).toHaveCount(total - 2);
  await chooseMode('Sans préférence de profil');
  await expect(advisor.locator('.axis-pick-level').getByText('Faible', { exact: true })).toHaveCount(total);
  // « Réinitialiser » pendant l'usage du profil : ses niveaux seuls, puis les préférences d'avant à son retrait.
  await chooseMode('Rester dans mon profil');
  await expect(picks.first()).toContainText('Faible · ajusté');
  await choose(0, 'Marqué');
  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await expect(advisor.locator('.axis-pick-level').getByText('ajusté')).toHaveCount(0);
  await expect(advisor.locator('.axis-pick.from-profile').first()).toBeVisible();
  await expect(advisor.getByRole('button', { name: 'Réinitialiser' })).toHaveCount(0);
  await chooseMode('Sans préférence de profil');
  await expect(advisor.locator('.axis-pick-level').getByText('Faible', { exact: true })).toHaveCount(total);
  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await expect(advisor.locator('.axis-pick-level').getByText('Sans préférence', { exact: true })).toHaveCount(total);
  await chooseMode('Rester dans mon profil');
  await expect(advisor.getByTestId('advisor-profile')).not.toContainText('Tes changements ne valent que');

  // Les niveaux retenus s'affichent sur les échelles ; les autres restent sur « Peu importe ».
  const fromProfile = advisor.locator('.axis-pick.from-profile');
  await expect(fromProfile.first()).toContainText('ton profil');
  const count = await fromProfile.count();
  expect(await advisor.locator('.axis-pick').count()).toBeGreaterThan(count);
  await expect(advisor.locator('.axis-pick:not(.from-profile)').first().getByLabel('Peu importe')).toBeChecked();
  await page.screenshot({ path: `storage/e2e-results/conseil-profil-${testInfo.project.name}.png`, fullPage: true });
  // Sommelier IA (décision 0081) : la page envoie un signe et le repère du carnet affiché, jamais les niveaux du profil.
  const wishes: { body: unknown; notebook: string | undefined }[] = [];
  await page.route('**/api/card/conseil', async (r) => {
    const res = await r.fetch();
    await r.fulfill({ response: res, json: { ...((await res.json()) as object), ai_advisor: true } });
  });
  await page.route('**/api/card/conseil/sommelier', async (r) => {
    wishes.push({ body: r.request().postDataJSON(), notebook: r.request().headers()['x-carnet-ref'] });
    await r.fulfill({ json: { live: false, source: 'x', recommendations: [], engine_note: null } });
  });
  const revisit = async () => {
    await page.getByRole('button', { name: 'La carte' }).click();
    await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  };
  await revisit();
  await editRequest(page);
  await suggest(page);
  await expect.poll(() => wishes.length).toBe(1);
  expect(wishes[0]!.body).toEqual({ text: '', category: null, axes: {}, profile: true, skip: [], explore: false });
  expect(wishes[0]!.notebook).toMatch(/^[0-9a-f]{16}$/);
  await page.unroute('**/api/card/conseil');
  await page.unroute('**/api/card/conseil/sommelier');
  await revisit();
  await editRequest(page);
  await openAromas(page);
  await expect(fromProfile.first()).toContainText('ton profil');

  // Un changement ne vaut que pour cette recherche : « Peu importe », puis un autre niveau, puis retour au profil.
  const key = await fromProfile.first().getAttribute('data-axis');
  const pick = advisor.locator(`.axis-pick[data-axis="${key}"]`);
  await pick.getByTitle('Peu importe', { exact: true }).click();
  await expect(pick).toContainText('Sans préférence · ajusté');
  await pick.getByTitle('Très faible ou absent', { exact: true }).click();
  await expect(pick).toContainText('Très faible ou absent · ajusté');
  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await expect(pick).toContainText('ton profil');
  await expect(fromProfile).toHaveCount(count);

  await advisor.getByRole('searchbox', { name: 'Ton envie' }).fill('Glen');
  await suggest(page);
  await expect(advisor.locator('.advisor-item').filter({ hasText: 'Glen d’Or' }).getByTestId('advisor-tasted')).toHaveText('Déjà goûtée : coup de cœur');
  await editRequest(page);
  await advisor.getByRole('searchbox', { name: 'Ton envie' }).fill('');
  // Profil retiré : les réglages faits pendant son usage partent avec lui.
  const manual = advisor.locator('.axis-pick:not(.from-profile)').first();
  await manual.getByTitle('Marqué', { exact: true }).click();
  await chooseMode('Sans préférence de profil');
  await expect(fromProfile).toHaveCount(0);
  await expect(advisor.locator('.axis-pick-level').getByText('Marqué')).toHaveCount(0);
  await expect(advisor.getByTestId('advisor-kind')).toHaveCount(0);

  // Consentement retiré dans Mon carnet : de retour sur le conseil, le profil n'est plus utilisé.
  await chooseMode('Rester dans mon profil');
  await suggest(page);
  await expect(advisor.getByTestId('advisor-kind').first()).toBeVisible();
  await carnetPage(page, 'Mon profil gustatif');
  await profile.getByText('Paramètres', { exact: true }).click();
  await profile.getByRole('button', { name: 'Désactiver mon profil gustatif' }).click();
  await expect(profile.getByRole('button', { name: 'Activer mon profil gustatif' })).toBeVisible();
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await editRequest(page);
  await expect(advisor.getByTestId('advisor-profile')).toContainText('n’est plus activé');
  await expect(advisor.getByTestId('advisor-kind')).toHaveCount(0);

  // Profil réactivé : repris d'office. Sortie : plus aucune trace, puis repris pour l'invité reconnu.
  await carnetPage(page, 'Mon profil gustatif');
  await profile.getByRole('button', { name: 'Activer mon profil gustatif' }).click();
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await editRequest(page);
  await suggest(page);
  await expect(advisor.getByTestId('advisor-kind').first()).toBeVisible();
  await carnetPage(page, 'Mes paramètres');
  await carnet.getByRole('button', { name: 'Me déconnecter de cet appareil' }).click();
  await expect(carnet.getByRole('button', { name: 'J’ai déjà un carnet' })).toBeVisible();
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await expect(mode).toHaveValue('none');
  await expect(advisor.getByTestId('advisor-kind')).toHaveCount(0);
  await page.getByRole('button', { name: 'Mon carnet' }).first().click();
  await carnet.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await carnet.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await carnet.getByLabel('Ton adresse e-mail').fill(email);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  // Le lien est ouvert dans un autre onglet ; ce premier onglet garde sa page (aucun rechargement).
  const other = await context.newPage();
  await other.goto(await lastLink(email));
  await expect(other.locator('.carnet-who')).toContainText('p•••@exemple.invalid');
  await other.close();
  await page.bringToFront();
  // Retour au premier plan : l'identité ouverte dans l'autre onglet est relue ici.
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await page.getByRole('button', { name: 'Me conseiller', exact: true }).click();
  await expect(mode).toHaveValue('profile');

  await context.close();
});

test('L’analyse de Charles dans Mon carnet : demandée d’un geste, gardée, dite dépassée quand les avis changent (décision 0096)', async ({ page }) => {
  test.setTimeout(90_000);
  const axes = [['fruite', 'Fruité', 4], ['boise', 'Boisé', 5], ['fume', 'Fumé', 1]] as const;
  const profile = (extra: object) => ({
    enabled: true, shared: true, confidence: 'moyenne', can_deepen: false, insight: null, by_type: {},
    liked: ['Rhum fictif A', 'Rhum fictif B', 'Rhum fictif C'].map((name) => ({ name, why: '' })), disliked: [{ name: 'Whisky fictif D', why: '' }],
    basis: { liked: 3, disliked: 1, unrated: 0, tastings: 4 },
    axes: axes.map(([key, label, n]) => ({ key, label, suggested: n, trend: null, correction: null, refined: null, effective: n, confidence: 'moyenne', liked: ['Rhum fictif A', 'Rhum fictif B'], disliked: [] })),
    families: { liked: [{ key: 'fruite', label: 'Fruité', count: 3, names: [] }, { key: 'boise', label: 'Boisé', count: 2, names: [] }], disliked: [{ key: 'fume', label: 'Fumé', count: 1, names: [] }] },
    perception: [], categories: [], types: [], ...extra,
  });
  const insight = { state: 'a_jour', at: '2026-12-31T12:00:00+00:00', summary: 'Synthèse fictive.', tastes: [{ key: 'axe:boise', label: 'Boisé', side: 'apprecie', level: 5, nuance: 'Surtout en finale.', confidence: 'moyenne' }], contradictions: [], leads: ['Un cognac vieux'] };
  let now: object = profile({ can_deepen: true });
  let calls = 0;
  let fail = true;
  await page.route('**/api/card/moi/carnet/profil*', (r) => r.fulfill({ json: now }));
  await page.route('**/api/card/moi/carnet/profil/analyse', async (r) => {
    calls++;
    if (fail) return r.fulfill({ status: 503, json: { message: 'Charles n’a pas pu terminer ton analyse. Rien n’est perdu : réessaie dans un instant.' } });
    now = profile({ insight });
    await r.fulfill({ json: now });
  });
  const email = `charles-${test.info().project.name}@exemple.invalid`;
  await page.goto(path(artisan('card:link', `E2E Charles ${test.info().project.name}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await page.getByRole('button', { name: 'Mon carnet' }).first().click();
  const carnet = page.locator('.carnet');
  await carnet.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await carnet.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await carnet.getByLabel('Ton adresse e-mail').fill(email);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  await page.goto('about:blank');
  await page.goto(await lastLink(email));
  await expect(page.locator('.carnet-who')).toBeVisible();
  await carnetPage(page, 'Mon profil gustatif');
  const section = carnet.locator('.carnet-profile');
  await expect(section.locator('.taste-analysis')).toContainText('Boisé et fruité');
  await expect(section.locator('.taste-analysis')).toContainText('Fumé trop marqué');
  await expect(section.getByTestId('signature-aromatique').getByRole('listitem')).toHaveText(['Fruité', 'Boisé']);
  expect(calls).toBe(0);
  const button = section.getByTestId('approfondir');
  await button.click();
  // Échec dit en clair, bouton toujours là.
  await expect(section.getByRole('alert')).toContainText('réessaie dans un instant');
  fail = false;
  await button.click();
  await expect(section.getByTestId('analyse-ia')).toContainText('Synthèse fictive.');
  await expect(section.getByTestId('analyse-ia')).toContainText('IA Gemini');
  await expect(button).toHaveCount(0);
  expect(calls).toBe(2);
  const size = page.viewportSize()!;
  for (const width of [320, size.width]) {
    await page.setViewportSize({ width, height: size.height });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
    await page.screenshot({ path: `storage/e2e-results/profil-charles-${width}-${test.info().project.name}.png`, fullPage: true });
  }
  // Avis changés depuis : l'analyse reste lisible, et le dit.
  now = profile({ can_deepen: true, insight: { ...insight, state: 'a_actualiser' } });
  await carnetPage(page, 'Mes dégustations');
  await carnetPage(page, 'Mon profil gustatif');
  await expect(section.getByTestId('analyse-a-actualiser')).toContainText('Tes avis ont évolué');
  await expect(section.getByRole('button', { name: 'Actualiser avec Charles' })).toBeVisible();
});
