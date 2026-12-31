import { expect, test, type Route } from '@playwright/test';
import { artisan, openAromas } from './support';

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
  await expect(advisor.locator('.advisor-item').first()).toBeVisible();
  // Mandat du 26.12 : nouvelle accroche, plus de phrase d'attente, arômes regroupés en un seul ensemble.
  await expect(advisor).toContainText('Confie-moi tes envies et laisse la magie opérer.');
  await expect(advisor).not.toContainText('Indiquez une envie');
  // Décision 0089 : la demande d'abord, les arômes repliés jusqu'au geste.
  await expect(advisor.getByRole('radiogroup', { name: /^Fruité/ })).toBeHidden();
  await openAromas(page);
  const aromas = advisor.getByRole('group', { name: 'Préférences aromatiques' });
  // Mandat du 27.12 : tous les axes visibles d'office, sans « Plus d’arômes » ni pied de page.
  for (const axis of [/^Fruité/, /^Fumé/]) await expect(aromas.getByRole('radiogroup', { name: axis })).toBeVisible();
  await expect(aromas.getByRole('button', { name: /Plus d’arômes/ })).toHaveCount(0);
  await expect(advisor).not.toContainText('sans obligation');

  // Exclusion explicite, actualisée sans bouton de validation.
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await advisor.getByLabel('Ton envie').fill('sans tourbe');
  await expect(advisor.locator('.advisor-results')).toContainText('écartée');
  await expect(advisor.locator('.advisor-list')).toContainText('Glen d’Or');
  await expect(advisor.locator('.advisor-list')).not.toContainText('Kumo Harmony');

  // Pastilles : préférence d'intensité, « Peu importe » (sans préférence) par défaut.
  const fruity = advisor.getByRole('radiogroup', { name: /^Fruité/ });
  await expect(fruity.getByRole('radio', { name: 'Peu importe' })).toBeChecked();
  await fruity.getByRole('radio', { name: 'Très marqué' }).check();
  await expect(fruity.getByRole('radio', { name: 'Très marqué' })).toBeChecked();
  await expect(fruity).toContainText('Très marqué');
  await expect(advisor.locator('.advisor-item').first()).toContainText('Pourquoi');

  // La fiche s'ouvre depuis une suggestion ; au retour, les préférences sont conservées.
  await advisor.locator('.advisor-open').first().click();
  const fiche = page.getByRole('dialog');
  await expect(fiche).toBeVisible();
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await expect(advisor.getByLabel('Ton envie')).toHaveValue('sans tourbe');
  await expect(fruity.getByRole('radio', { name: 'Très marqué' })).toBeChecked();

  // Résultat vide honnête.
  await advisor.getByLabel('Ton envie').fill('');
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Mezcal' });
  // Chaque axe n'apparaît qu'une fois.
  for (const axis of [/^Fruité/, /^Fumé/]) await expect(advisor.getByRole('radiogroup', { name: axis })).toHaveCount(1);
  await advisor.getByRole('radiogroup', { name: /^Fumé/ }).getByRole('radio', { name: 'Très faible ou absent' }).check();
  await expect(advisor.getByRole('status')).toContainText('Aucune bouteille de la carte ne correspond');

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

test('un seul champ « Ton envie » : suggestions locales, puis sommelier IA sur demande seulement', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E sommelier').replace(/^https?:\/\/[^/]+/, ''));
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const wish = page.getByRole('searchbox', { name: 'Ton envie' });
  await wish.fill('fruité');
  await expect(page.locator('.advisor-item').first()).toBeVisible();
  // Sans moteur réel : aucun bouton d'IA, les suggestions locales suffisent.
  await expect(page.getByTestId('demander-sommelier')).toHaveCount(0);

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
  const button = advisor.getByRole('button', { name: 'Demander au sommelier IA' });
  // En fin de critères, inactif tant qu'aucun critère n'est donné ; « Réinitialiser » à côté dès le premier.
  await expect(button).toBeDisabled();
  await expect(advisor).toContainText('Donne-moi une envie, un type ou une intensité.');
  const aromas = (await advisor.locator('.advisor-aromas').boundingBox())!;
  expect((await button.boundingBox())!.y).toBeGreaterThan(aromas.y + aromas.height - 1);
  await openAromas(page);
  // Sans texte : une intensité suffit. Rien ne part avant le geste.
  await advisor.getByRole('radiogroup', { name: /^Fruité/ }).getByRole('radio', { name: 'Marqué', exact: true }).check();
  await expect(button).toBeEnabled();
  const reset = advisor.getByRole('button', { name: 'Réinitialiser' });
  // Côte à côte, même si le libellé du bouton tient sur deux lignes avec une police large.
  const middle = async (l: typeof reset) => ((b) => b.y + b.height / 2)((await l.boundingBox())!);
  expect(Math.abs((await middle(reset)) - (await middle(button)))).toBeLessThan(12);
  expect(sent).toEqual([]);
  await button.click();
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
  await advisor.getByRole('button', { name: 'Modifier ma demande' }).click();
  await expect(button).toBeDisabled();
  // Critère changé : retour au calcul local ; une réponse tardive ne s'affiche pas.
  await wish.fill('un rhum');
  await expect(advisor.getByTestId('conseils-ia')).toHaveCount(0);
  hold = true;
  await button.click();
  await expect.poll(() => release !== null).toBe(true);
  await wish.fill('un gin');
  release!();
  await expect(button).toBeEnabled();
  await expect(advisor.getByTestId('conseils-ia')).toHaveCount(0);
  expect(sent).toHaveLength(2);
  // Repli : dit en clair, avec la seule liste locale.
  hold = false;
  reply = () => ({ live: false, source: 'x', engine_note: null, recommendations: [] });
  await button.click();
  await expect(advisor.getByTestId('repli-ia')).toContainText('sans IA');
  await expect(items.first()).toBeVisible();
  await expect(advisor.getByTestId('raison-ia')).toHaveCount(0);
  // Moteur en pause pour l'hôte : bouton visible, inactif, expliqué.
  state = { ai_advisor: false, ai_advisor_paused: true };
  await page.reload();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await wish.fill('un rhum');
  await expect(button).toBeDisabled();
  await expect(advisor).toContainText('Le sommelier IA est en pause');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
