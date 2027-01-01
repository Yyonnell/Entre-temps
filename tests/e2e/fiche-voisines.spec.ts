import { expect, test } from '@playwright/test';
import { artisan, suggest } from './support';

/** « Bouteilles similaires » des invités : même garde-fou que « Me conseiller » pendant une dégustation (décision 0095). */
test('fiche déjà ouverte : une dégustation qui démarre fait taire les bouteilles similaires', async ({ page }) => {
  // Glen d'Or a deux voisines fictives ; l'état de la dégustation change sans que la carte soit rechargée.
  let state: { advisor_paused: boolean; suggestion_exclusions: string[] } = { advisor_paused: false, suggestion_exclusions: [] };
  let broken = false;
  let hold: Promise<void> | null = null;
  const ids: Record<string, string> = {};
  await page.route('**/api/card/bottles', async (r) => {
    const c = await (await r.fetch()).json();
    for (const b of c.bottles ?? []) ids[b.name] = b.id;
    const glen = c.bottles?.find((b: { name: string }) => b.name === 'Glen d’Or 18 ans');
    for (const b of c.bottles ?? []) if (['Kumo Harmony', 'Maison d’Ambre XO'].includes(b.name)) Object.assign(b, { axes: glen.axes, aromaFamilies: glen.aromaFamilies, categoryKey: glen.categoryKey });
    await r.fulfill({ json: { ...c, ...state } });
  });
  let checks = 0;
  await page.route('**/api/card/conseil', async (r) => {
    checks++;
    await hold;
    await (broken ? r.fulfill({ status: 503, body: '{}' }) : r.fulfill({ json: { ...state, ai_advisor: false, ai_advisor_paused: false } }));
  });
  await page.clock.install();
  await page.goto(artisan('card:link', 'E2E voisines').replace(/^https?:\/\/[^/]+/, ''));

  // Rien n'est proposé avant la première vérification.
  let release = () => {};
  hold = new Promise<void>((done) => (release = done));
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  await expect(page.getByRole('dialog', { name: /Glen d’Or/ })).toBeVisible();
  const near = page.getByTestId('fiche-voisines');
  await expect.poll(() => checks).toBeGreaterThan(0);
  await expect(near).toHaveCount(0);
  hold = null;
  release();
  await expect(near).toContainText('Kumo Harmony');
  await expect(near).toContainText('Maison d’Ambre XO');

  // Une dégustation démarre, puis passe à l'aveugle : pris en compte dans la minute, sans quitter la fiche.
  state = { advisor_paused: false, suggestion_exclusions: [ids['Kumo Harmony']!] };
  await page.clock.runFor(61_000);
  await expect(near).not.toContainText('Kumo Harmony');
  await expect(near).toContainText('Maison d’Ambre XO');
  // Vérification périodique qui tarde : les anciennes suggestions ne restent pas en attendant.
  hold = new Promise<void>((done) => (release = done));
  await page.clock.runFor(61_000);
  await expect(near).toHaveCount(0);
  hold = null;
  release();
  await expect(near).toContainText('Maison d’Ambre XO');
  state = { advisor_paused: true, suggestion_exclusions: [] };
  await page.clock.runFor(61_000);
  await expect(near).toHaveCount(0);

  // Dégustation finie ; retour au premier plan : rien avant la réponse, ni après un échec.
  state = { advisor_paused: false, suggestion_exclusions: [] };
  await page.clock.runFor(61_000);
  await expect(near).toContainText('Kumo Harmony');
  broken = true;
  await page.clock.runFor(61_000);
  await expect(near).toHaveCount(0);
  broken = false;
  hold = new Promise<void>((done) => (release = done));
  const before = checks;
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect.poll(() => checks).toBeGreaterThan(before);
  await expect(near).toHaveCount(0);
  hold = null;
  release();
  await expect(near).toContainText('Kumo Harmony');
});

test('« Me conseiller » affiché : une vérification périodique sans réponse retire les suggestions', async ({ page }) => {
  let hold: Promise<void> | null = null;
  let release = () => {};
  let checks = 0;
  await page.route('**/api/card/conseil', async (r) => {
    checks++;
    await hold;
    await r.continue();
  });
  await page.clock.install();
  await page.goto(artisan('card:link', 'E2E conseil lent').replace(/^https?:\/\/[^/]+/, ''));
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await suggest(page);
  const item = page.locator('.advisor-item').first();
  await expect(item).toBeVisible();
  const before = checks;
  hold = new Promise<void>((done) => (release = done));
  await page.clock.runFor(65_000);
  await expect.poll(() => checks).toBeGreaterThan(before);
  await expect(page.getByTestId('conseil-verification')).toBeVisible();
  await expect(item).toHaveCount(0);
  hold = null;
  release();
  await expect(item).toBeVisible();
});
