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
  const glass = (n: number) => event.getByTestId('verre').nth(n - 1);
  await expect(glass(1).getByLabel('Ton appréciation')).toBeVisible({ timeout: 15_000 });
  await expect(glass(1).getByTestId('verre-masque')).toBeVisible();
  await shot(page, 'aveugle');

  // Avis commencé : l'hôte avance, la saisie reste, l'invité rejoint quand il veut.
  await glass(1).getByLabel('Commentaire').fill('Miel et');
  await step.getByRole('button', { name: 'Verre suivant' }).click();
  await expect(step.getByRole('heading', { name: 'Kumo Harmony' })).toBeVisible();
  await expect(event.getByText('En ce moment : verre 2')).toBeVisible({ timeout: 15_000 });
  await expect(glass(1).getByLabel('Commentaire')).toHaveValue('Miel et');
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
  await expect(event.getByText('En ce moment : verre 1')).toBeVisible({ timeout: 15_000 });
  await expect(glass(2).getByLabel('Commentaire')).toHaveValue('Miel et');
  swap();
  await expect(event.getByText('En ce moment : verre 2')).toBeVisible({ timeout: 15_000 });
  await glass(1).getByLabel('Commentaire').fill('Miel et fumée');
  await glass(1).getByLabel('Ton appréciation').selectOption('5');
  await glass(1).getByRole('button', { name: 'Enregistrer' }).click();
  await event.getByRole('button', { name: 'Y aller' }).click();
  await expect(glass(2).getByLabel('Ton appréciation')).toBeVisible();
  await expect(glass(1)).toContainText('Évalué');

  // « Plus tard » ne bloque rien ; l'étape suivante s'ouvre d'elle-même.
  await glass(2).getByRole('button', { name: 'Plus tard' }).click();
  await expect(glass(2).getByLabel('Ton appréciation')).toHaveCount(0);
  await expect(glass(2)).toContainText('À évaluer');
  // L'ordre a été changé hors de cet écran : l'hôte avance à partir de l'ordre qu'il voit, une fois relu.
  await expect(step).toContainText('Verre 2 sur 3', { timeout: 15_000 });
  await step.getByRole('button', { name: 'Verre suivant' }).click();
  await expect(glass(3).getByLabel('Ton appréciation')).toBeVisible({ timeout: 15_000 });

  // Rien n'a fui avant la révélation : ni page, ni réponses, ni stockage.
  const before = bodies.join('') + (await page.content()) + (await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage })));
  for (const secret of ['Glen d', 'Kumo', 'Port Royal', '/media/']) expect(before).not.toContain(secret);
  revealed = true;
  await expect(step).toContainText('Masquée pour les invités');
  await step.getByRole('button', { name: 'Dévoiler cette bouteille' }).click();
  await expect(glass(3).getByTestId('bouteille-en-cours').getByRole('heading', { name: 'Port Royal Réserve' })).toBeVisible({ timeout: 15_000 });
  const photo = glass(3).getByTestId('bouteille-en-cours').locator('img');
  await expect.poll(() => photo.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0); // vue sans accès à la carte
  await expect(event).not.toContainText('Kumo');
  await noOverflow(page);
  await shot(page, 'devoilee');
  await expect(step).toContainText('avis sur 1 participant');
  await noOverflow(desk);
  await shot(desk, 'pilotage');

  // Fermeture puis reprise : même participation, même étape.
  await page.close();
  const back = await phone.newPage();
  await back.goto('/');
  const again = back.getByTestId('evenement');
  await expect(again.getByTestId('verre').nth(2).getByLabel('Ton appréciation')).toBeVisible();
  await expect(again.getByTestId('verre').first()).toContainText('Évalué');

  // Fin : bilan, résultats retirés puis rendus par l'hôte.
  await board.getByRole('button', { name: 'Terminer' }).click();
  await board.getByRole('button', { name: 'Oui, terminer' }).click();
  const recap = again.getByTestId('bilan');
  await expect(recap).toContainText('1 avis sur 3 verres', { timeout: 15_000 });
  // Une seule note : aucun classement, il dirait l'avis d'une personne.
  await expect(recap.getByTestId('bilan-groupe')).toContainText('Trop peu de notes pour un classement');
  await expect(recap).toContainText('Coup de cœur : Glen d’Or 18 ans');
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
