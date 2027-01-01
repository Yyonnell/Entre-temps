import { expect, test, type Route } from '@playwright/test';
import { artisan, editRequest, openAromas, suggest } from './support';

/** Lot 3 : « Me conseiller » sans compte, classement local (CDC §3.3). */
test('me conseiller : exclusions, curseurs, résultat vide honnête, retour sans perte, aucun appel réseau', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E conseiller').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
  // Le bandeau de compte a lu l'état de connexion au chargement ; ensuite, plus aucune requête.
  await expect(page.getByTestId('bandeau-compte')).toBeVisible();
  const calls: string[] = [];
  page.on('request', (r) => {
    // Seule exception : l'état de pause (GET sans paramètre, revue de la PR 59). Les préférences ne quittent jamais l'appareil.
    if (r.url().includes('/api/') && !(r.method() === 'GET' && new URL(r.url()).pathname === '/api/card/conseil' && !new URL(r.url()).search))
      calls.push(r.url());
  });

  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const advisor = page.locator('.advisor');
  await expect(advisor.getByRole('heading', { level: 1 })).toContainText('conseiller');
  await expect(advisor).toContainText('Trouve une bouteille selon tes envies et tes goûts.');
  // Décision 0097 : rien n'est proposé avant le geste ; les arômes restent repliés jusqu'à la demande.
  await expect(advisor.locator('.advisor-item')).toHaveCount(0);
  await expect(advisor.getByRole('radiogroup', { name: /^Fruité/ })).toBeHidden();
  await openAromas(page);
  const aromas = advisor.getByRole('group', { name: 'Préférences aromatiques' });
  for (const axis of [/^Fruité/, /^Fumé/]) await expect(aromas.getByRole('radiogroup', { name: axis })).toBeVisible();

  // Exclusion explicite.
  const wish = advisor.getByLabel('Ton envie');
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await wish.fill('sans tourbe');
  await suggest(page);
  await expect(advisor.getByTestId('demande-resumee')).toContainText('sans tourbe');
  await expect(advisor.locator('.advisor-results')).toContainText('écartée');
  await expect(advisor.locator('.advisor-list')).toContainText('Glen d’Or');
  await expect(advisor.locator('.advisor-list')).not.toContainText('Kumo Harmony');

  // Pastilles : préférence d'intensité, « Peu importe » (sans préférence) par défaut.
  await editRequest(page);
  const fruity = advisor.getByRole('radiogroup', { name: /^Fruité/ });
  await expect(fruity.getByRole('radio', { name: 'Peu importe' })).toBeChecked();
  await fruity.getByRole('radio', { name: 'Très marqué' }).check();
  await expect(fruity).toContainText('Très marqué');
  await suggest(page);
  await expect(advisor.locator('.advisor-item').first()).toContainText('Pourquoi');

  // La fiche s'ouvre depuis une suggestion ; au retour, les résultats puis les préférences sont conservés.
  await advisor.locator('.advisor-open').first().click();
  const fiche = page.getByRole('dialog');
  await expect(fiche).toBeVisible();
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await expect(advisor.locator('.advisor-item').first()).toBeVisible();
  await editRequest(page);
  await expect(wish).toHaveValue('sans tourbe');
  await expect(fruity.getByRole('radio', { name: 'Très marqué' })).toBeChecked();

  // Résultat vide honnête.
  await wish.fill('');
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Mezcal' });
  for (const axis of [/^Fruité/, /^Fumé/]) await expect(advisor.getByRole('radiogroup', { name: axis })).toHaveCount(1);
  await advisor.getByRole('radiogroup', { name: /^Fumé/ }).getByRole('radio', { name: 'Très faible ou absent' }).check();
  await suggest(page);
  await expect(advisor.getByRole('status')).toContainText('Aucune bouteille de la carte ne correspond');

  await editRequest(page);
  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await expect(fruity.getByRole('radio', { name: 'Peu importe' })).toBeChecked();
  await page.screenshot({ path: `storage/e2e-results/conseiller-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);

  // Classement local : aucune requête au serveur pendant le conseil.
  expect(calls).toEqual([]);

  // Retour à la carte : la carte est intacte.
  await page.getByRole('button', { name: 'La carte' }).click();
  await expect(page.locator('article.bottle')).toHaveCount(8);
});

test('le logo ramène à la carte depuis une autre rubrique (mandat du 26.12)', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E logo').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(page.locator('.advisor')).toBeVisible();
  await page.getByRole('button', { name: 'L’Entre-Temps — retour à l’accueil' }).click();
  await expect(page.getByRole('button', { name: 'La carte' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('article.bottle').first()).toBeVisible();
});

test('un seul bouton : suggestions locales, affinées par le sommelier IA seulement s’il est autorisé', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E sommelier').replace(/^https?:\/\/[^/]+/, ''));
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const wish = page.getByRole('searchbox', { name: 'Ton envie' });
  await wish.fill('fruité');
  await suggest(page);
  await expect(page.locator('.advisor-item').first()).toBeVisible();
  // Sans moteur réel : les suggestions de la carte, dites sans IA.
  await expect(page.getByTestId('conseil-local')).toContainText('Conseil sans IA');

  let state: object = { ai_advisor: true };
  const withState = async (r: Route) => {
    try {
      const res = await r.fetch();
      await r.fulfill({ response: res, json: { ...((await res.json()) as object), ...state } });
    } catch {
      // Requête de la page précédente, abandonnée par le rechargement : personne n'attend plus sa réponse.
      await r.abort().catch(() => undefined);
    }
  };
  await page.route('**/api/card/bottles', withState);
  await page.route('**/api/card/conseil', withState);
  const sent: Record<string, unknown>[] = [];
  let reply: (cards: { id: string; name: string }[]) => object = (cards) => ({
    live: true, source: 'Sommelier IA (réponse fictive)', engine_note: null,
    recommendations: ['Port Royal Réserve', 'Canne des Îles'].map((n) => ({ id: cards.find((c) => c.name === n)!.id, reasons: [`Raison fictive pour ${n}.`] })),
  });
  let release: (() => void) | null = null;
  let hold = false;
  await page.route('**/api/card/conseil/sommelier', async (r) => {
    sent.push(r.request().postDataJSON() as Record<string, unknown>);
    const cards = ((await (await page.request.get('/api/card/bottles')).json()) as { bottles: { id: string; name: string }[] }).bottles;
    if (hold) await new Promise<void>((done) => (release = done));
    await r.fulfill({ json: reply(cards) });
  });
  await page.reload();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const advisor = page.locator('.advisor');
  const wait = advisor.getByText('Charles choisit parmi les bouteilles de la carte…');
  // Sans texte : une intensité suffit. Rien ne part avant le geste.
  await openAromas(page);
  await advisor.getByRole('radiogroup', { name: /^Fruité/ }).getByRole('radio', { name: 'Marqué', exact: true }).check();
  await expect(advisor.getByRole('button', { name: 'Réinitialiser' })).toBeVisible();
  expect(sent).toEqual([]);
  await suggest(page);
  // Une seule liste : les bouteilles recommandées, dans l'ordre reçu, raisons dans chaque carte.
  const items = advisor.locator('.advisor-item');
  await expect(items).toHaveCount(2);
  await expect(items.nth(0)).toContainText('Port Royal Réserve');
  await expect(items.nth(0).getByTestId('raison-ia')).toContainText('Raison fictive pour Port Royal');
  await expect(items.nth(1)).toContainText('Canne des Îles');
  expect(sent).toEqual([{ text: '', category: null, axes: { fruite: 4 } }]);
  // La demande se replie pour laisser la place aux cartes, et se rouvre telle quelle.
  await expect(advisor.getByTestId('demande-resumee')).toContainText('1 arôme précisé');
  await expect(wish).toBeHidden();
  await page.screenshot({ path: `storage/e2e-results/sommelier-invite-${test.info().project.name}.png`, fullPage: true });
  // La fiche navigue dans la même liste.
  await items.nth(0).locator('.advisor-open').click();
  const fiche = page.getByRole('dialog');
  await fiche.getByRole('button', { name: 'Fiche suivante' }).click();
  await expect(fiche).toContainText('Canne des Îles');
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  // Critère changé : la réponse précédente s'efface ; une réponse tardive ne s'affiche pas.
  await editRequest(page);
  await wish.fill('un rhum');
  hold = true;
  await suggest(page);
  await expect(wait).toBeVisible();
  await expect.poll(() => release !== null).toBe(true);
  await editRequest(page);
  await wish.fill('un gin');
  release!();
  await expect(advisor.getByTestId('conseils-ia')).toHaveCount(0);
  expect(sent).toHaveLength(2);
  // Repli : dit en clair, avec la seule liste locale.
  hold = false;
  reply = () => ({ live: false, source: 'x', engine_note: null, recommendations: [] });
  await suggest(page);
  await expect(advisor.getByTestId('repli-ia')).toContainText('sans IA');
  await expect(items.first()).toBeVisible();
  await expect(advisor.getByTestId('raison-ia')).toHaveCount(0);
  // Moteur en pause pour l'hôte : les suggestions de la carte restent, et c'est expliqué.
  state = { ai_advisor: false, ai_advisor_paused: true };
  await page.reload();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await wish.fill('un rhum');
  await suggest(page);
  await expect(advisor.getByTestId('conseil-local')).toContainText('Charles est en pause');
  expect(sent).toHaveLength(3);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
