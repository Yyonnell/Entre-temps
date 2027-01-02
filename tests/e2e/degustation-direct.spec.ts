import { expect, test, type Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { ADMIN_STATE, artisan } from './support';

/** Décision 0069 : l'hôte pilote, les écrans suivent sans écraser un avis, l'aveugle tient jusqu'à la révélation. */
const noOverflow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

test.setTimeout(120_000);

test('en direct : étape synchronisée, avis en cours préservé, révélation, résultats et bilan', async ({ browser, baseURL }, testInfo) => {
  const title = `Direct ${testInfo.project.name} ${Date.now() % 100000}`;
  const token = randomBytes(32).toString('base64url');
  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'aveugle', 'status' => 'brouillon']);` +
      ` foreach (['Glen d’Or 18 ans', 'Kumo Harmony', 'Port Royal Réserve'] as $i => $n) { $b = App\\Models\\Bottle::where('name', $n)->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => $i + 1]); }` +
      ` $e->links()->create(['token_hash' => App\\Services\\CardAccess::hash('${token}')]);`,
  );
  const shot = (page: Page, name: string) => page.screenshot({ path: `storage/e2e-results/direct-${name}-${testInfo.project.name}.png`, fullPage: true });

  const phone = await browser.newContext({ baseURL });
  const page = await phone.newPage();
  const bodies: string[] = [];
  let revealed = false;
  page.on('response', async (r) => {
    if (!revealed && r.url().includes('/api/')) bodies.push(await r.text().catch(() => ''));
  });
  await page.goto(`/#degustation=${token}`);
  const event = page.getByTestId('evenement');
  await expect(event).toContainText('en attente du début');

  const admin = await browser.newContext({ baseURL, storageState: ADMIN_STATE });
  const desk = await admin.newPage();
  await desk.goto('/gestion/degustations');
  await desk.getByRole('button', { name: title, exact: true }).click();
  const board = desk.getByTestId('degustation-editeur');
  await board.getByRole('button', { name: 'Démarrer la dégustation' }).click();
  const step = board.getByTestId('etape-en-cours');
  await expect(step.getByRole('heading', { name: 'Glen d’Or 18 ans' })).toBeVisible();

  // Sans rien toucher, l'écran de l'invité s'ouvre sur le verre 1, sans identité.
  // Un seul verre à l'écran ; la barre des verres dit où l'on en est.
  const shown = event.getByTestId('verre');
  const nav = (n: number, within = event) => within.getByRole('navigation', { name: 'Verres' }).getByRole('button').nth(n - 1);
  const join = (n: number) => event.getByRole('button', { name: `Rejoindre le verre ${n} en cours` });
  await expect(shown.getByText('Verre 1', { exact: true })).toBeVisible({ timeout: 15_000 });
  await expect(shown.getByLabel('Ton appréciation')).toBeVisible({ timeout: 15_000 });
  await expect(shown.getByTestId('verre-masque')).toBeVisible();
  await shot(page, 'aveugle');

  // Avis commencé : l'hôte avance, la saisie reste, l'invité rejoint quand il veut.
  await shown.getByLabel('Commentaire').fill('Miel et');
  await step.getByRole('button', { name: 'Verre suivant' }).click();
  await expect(step.getByRole('heading', { name: 'Kumo Harmony' })).toBeVisible();
  await expect(join(2)).toBeVisible({ timeout: 15_000 });
  await expect(shown.getByLabel('Commentaire')).toHaveValue('Miel et');
  await noOverflow(page);
  await shot(page, 'avance');
  // L'ordre change pendant la saisie : l'avis commencé reste ouvert, sur le même verre.
  const swap = () =>
    artisan(
      'tinker',
      `--execute=$e = App\\Models\\TastingEvent::where('title', '${title}')->first(); $i = $e->items()->whereIn('position', [1, 2])->get();` +
        ` $p = $i->pluck('position', 'id')->all(); $i->each(fn ($x) => $x->forceFill(['position' => 90 + $p[$x->id]])->save()); $i->each(fn ($x) => $x->forceFill(['position' => 3 - $p[$x->id]])->save());`,
    );
  swap();
  await expect(join(1)).toBeVisible({ timeout: 15_000 });
  await expect(shown.getByLabel('Commentaire')).toHaveValue('Miel et');
  swap();
  await expect(join(2)).toBeVisible({ timeout: 15_000 });
  await shown.getByLabel('Commentaire').fill('Miel et fumée');
  await shown.getByLabel('Ton appréciation').selectOption('5');
  await shown.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(shown.getByTestId('mon-avis')).toContainText('Miel et fumée');
  await join(2).click();
  await expect(shown.getByLabel('Ton appréciation')).toHaveValue('');
  await expect(nav(1)).toHaveAccessibleName(/évalué$/);

  // « Plus tard » ne bloque rien ; l'étape suivante s'ouvre d'elle-même.
  await shown.getByRole('button', { name: 'Plus tard' }).click();
  await expect(nav(2)).toHaveAccessibleName(/à évaluer$/);
  // L'ordre a été changé hors de cet écran : l'hôte avance à partir de l'ordre qu'il voit, une fois relu.
  await expect(step).toContainText('Verre 2 sur 3', { timeout: 15_000 });
  await step.getByRole('button', { name: 'Verre suivant' }).click();
  await expect(nav(3)).toHaveAttribute('aria-current', 'true', { timeout: 15_000 });
  await expect(shown.getByLabel('Ton appréciation')).toBeVisible();

  // Rien n'a fui avant la révélation : ni page, ni réponses, ni stockage.
  const before = bodies.join('') + (await page.content()) + (await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage })));
  for (const secret of ['Glen d', 'Kumo', 'Port Royal', '/media/']) expect(before).not.toContain(secret);
  revealed = true;
  // Dernier verre : la clôture est proposée, jamais faite d'un seul geste.
  await expect(step.getByRole('button', { name: 'Verre suivant' })).toHaveCount(0);
  await step.getByRole('button', { name: 'Terminer la dégustation' }).click();
  const finishing = step.getByRole('group', { name: 'Terminer la dégustation' });
  await expect(finishing).toContainText('Des avis manquent encore pour 2 verres sur 3.');
  await finishing.getByRole('button', { name: 'Annuler' }).click();
  await expect(finishing).toBeHidden();
  await expect(step).toContainText('Masquée pour les invités');
  await step.getByRole('button', { name: 'Dévoiler cette bouteille' }).click();
  await expect(shown.getByTestId('bouteille-en-cours').getByRole('heading', { name: 'Port Royal Réserve' })).toBeVisible({ timeout: 15_000 });
  const photo = shown.getByTestId('bouteille-en-cours').locator('img').first();
  await expect.poll(() => photo.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0); // vue sans accès à la carte
  await expect(event).not.toContainText('Kumo');
  await noOverflow(page);
  await shot(page, 'devoilee');
  await expect(step).toContainText('/ 1 avis');
  await noOverflow(desk);
  await shot(desk, 'pilotage');

  // Fermeture puis reprise : même participation, même étape.
  await page.close();
  const back = await phone.newPage();
  await back.goto('/');
  const again = back.getByTestId('evenement');
  await expect(again.getByTestId('verre').getByLabel('Ton appréciation')).toBeVisible();
  await expect(nav(3, again)).toHaveAttribute('aria-current', 'true');
  await expect(nav(1, again)).toHaveAccessibleName(/évalué$/);

  // Fin : bilan, résultats retirés puis rendus par l'hôte.
  await board.getByRole('button', { name: 'Terminer' }).click();
  await board.getByRole('button', { name: 'Oui, terminer' }).click();
  const recap = again.getByTestId('bilan');
  await expect(recap).toContainText('1 avis sur 3 verres', { timeout: 15_000 });
  // Une seule note : aucun classement, il dirait l'avis d'une personne.
  await expect(recap.getByTestId('bilan-groupe')).toContainText('Trop peu de notes pour un classement');
  await expect(recap).toContainText('Ton coup de cœur : Glen d’Or 18 ans');
  await expect(recap.getByTestId('bilan-groupe').getByRole('listitem')).toHaveCount(0);
  await noOverflow(back);
  await shot(back, 'bilan');
  await shot(desk, 'bilan-hote');
  await board.getByLabel('Montrer aux invités').click();
  await expect(board.getByLabel('Montrer aux invités')).not.toBeChecked();
  await again.getByRole('button', { name: 'Actualiser' }).click();
  await expect(recap.getByTestId('bilan-groupe')).toHaveCount(0);
  await phone.close();
  await admin.close();
});
