import { expect, test } from '@playwright/test';
import { artisan } from './support';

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

  await page.route('**/api/card/bottles', async (r) => {
    const res = await r.fetch();
    await r.fulfill({ response: res, json: { ...((await res.json()) as object), ai_advisor: true } });
  });
  await page.route('**/api/card/conseil', async (r) => {
    const res = await r.fetch();
    await r.fulfill({ response: res, json: { ...((await res.json()) as object), ai_advisor: true } });
  });
  const sent: string[] = [];
  page.on('request', (r) => r.url().includes('/conseil/sommelier') && sent.push(r.postData() ?? ''));
  await page.reload();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const ask = page.getByTestId('demander-sommelier');
  const button = ask.getByRole('button', { name: 'Demander au sommelier IA' });
  await expect(button).toBeDisabled();
  await wish.pressSequentially('un rhum doux, invite@example.com');
  expect(sent).toEqual([]);
  await expect(page.locator('.advisor textarea')).toHaveCount(0);
  await button.click();
  const answer = ask.getByRole('status');
  await expect(answer).toContainText('Port Royal Réserve');
  await expect(answer).not.toContainText('example.com');
  expect(sent).toHaveLength(1);
  // Envie inchangée : pas de seconde demande ; modifiée : la réponse disparaît.
  await expect(button).toBeDisabled();
  await page.screenshot({ path: `storage/e2e-results/sommelier-invite-${test.info().project.name}.png`, fullPage: true });
  await wish.fill('un rhum doux');
  await expect(answer).toHaveCount(0);
  await expect(button).toBeEnabled();
  await button.click();
  await ask.getByRole('button', { name: 'Port Royal Réserve' }).click();
  await expect(page.getByRole('heading', { name: 'Port Royal Réserve' }).first()).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
