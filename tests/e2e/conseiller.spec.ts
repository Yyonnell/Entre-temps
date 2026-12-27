import { expect, test } from '@playwright/test';
import { artisan } from './support';

/** Lot 3 : « Me conseiller » sans compte, classement local (CDC §3.3). */
test('me conseiller : exclusions, curseurs, résultat vide honnête, retour sans perte, aucun appel réseau', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E conseiller').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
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
  await expect(aromas.getByLabel(/^Fruité/)).toBeVisible();
  await expect(aromas.getByRole('button', { name: /Plus d’arômes/ })).toHaveAttribute('aria-expanded', 'false');

  // Exclusion explicite, actualisée sans bouton de validation.
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await advisor.getByLabel('Ton envie').fill('sans tourbe');
  await expect(advisor.locator('.advisor-results')).toContainText('écartée');
  await expect(advisor.locator('.advisor-list')).toContainText('Glen d’Or');
  await expect(advisor.locator('.advisor-list')).not.toContainText('Kumo Harmony');

  // Curseur : préférence d'intensité, « Sans préférence » par défaut.
  const fruity = advisor.getByLabel(/^Fruité/);
  await expect(fruity).toHaveAttribute('aria-valuetext', 'Sans préférence');
  await fruity.fill('5');
  await expect(fruity).toHaveAttribute('aria-valuetext', 'Très marqué');
  await expect(advisor.locator('.advisor-item').first()).toContainText('Pourquoi');

  // La fiche s'ouvre depuis une suggestion ; au retour, les préférences sont conservées.
  await advisor.locator('.advisor-open').first().click();
  const fiche = page.getByRole('dialog');
  await expect(fiche).toBeVisible();
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await expect(advisor.getByLabel('Ton envie')).toHaveValue('sans tourbe');
  await expect(fruity).toHaveAttribute('aria-valuetext', 'Très marqué');

  // Résultat vide honnête.
  await advisor.getByLabel('Ton envie').fill('');
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Mezcal' });
  await advisor.getByRole('button', { name: /Plus d’arômes/ }).click();
  // Chaque axe n'apparaît qu'une fois.
  for (const label of [/^Fruité/, /^Fumé/]) await expect(advisor.getByLabel(label)).toHaveCount(1);
  await advisor.getByLabel(/^Fumé/).fill('1');
  await expect(advisor.getByRole('status')).toContainText('Aucune bouteille de la carte ne correspond');

  await advisor.getByRole('button', { name: 'Réinitialiser' }).click();
  await expect(fruity).toHaveAttribute('aria-valuetext', 'Sans préférence');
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
  await expect(page.getByRole('button', { name: 'La carte' })).toHaveAttribute('aria-pressed', 'true');
  await expect(page.locator('article.bottle').first()).toBeVisible();
});
