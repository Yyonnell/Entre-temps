import { expect, test } from '@playwright/test';
import { artisan } from './support';

/** Lot 3 : « Me conseiller » sans compte, classement local (CDC §3.3). */
test('me conseiller : exclusions, curseurs, résultat vide honnête, retour sans perte, aucun appel réseau', async ({ page }) => {
  await page.goto(artisan('card:link', 'E2E conseiller').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
  const calls: string[] = [];
  page.on('request', (r) => {
    if (r.url().includes('/api/')) calls.push(r.url());
  });

  await page.getByRole('button', { name: 'Me conseiller' }).click();
  const advisor = page.locator('.advisor');
  await expect(advisor.getByRole('heading', { level: 1 })).toContainText('conseiller');
  await expect(advisor.locator('.advisor-item').first()).toBeVisible();
  await expect(advisor.getByRole('button', { name: /Affiner mes préférences/ })).toHaveAttribute('aria-expanded', 'false');

  // Exclusion explicite, actualisée sans bouton de validation.
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Whisky' });
  await advisor.getByLabel('Votre envie').fill('sans tourbe');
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
  await expect(advisor.getByLabel('Votre envie')).toHaveValue('sans tourbe');
  await expect(fruity).toHaveAttribute('aria-valuetext', 'Très marqué');

  // Résultat vide honnête.
  await advisor.getByLabel('Votre envie').fill('');
  await advisor.getByLabel('Type de spiritueux').selectOption({ label: 'Mezcal' });
  await advisor.getByRole('button', { name: /Affiner mes préférences/ }).click();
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
