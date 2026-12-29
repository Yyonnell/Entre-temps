import { expect, test } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Lot 2a : saisie assistée avec le moteur simulé (aucune IA, aucun coût), propositions sans modification de la fiche. */
test.use({ storageState: ADMIN_STATE });

test.afterAll(() => {
  artisan('tinker', '--execute=App\\Models\\AiJob::query()->delete(); App\\Models\\Bottle::query()->whereNotNull("draft_source")->get()->each->delete(); App\\Models\\Setting::query()->whereKey("ia")->delete();');
});

test('activer le moteur simulé, demander une proposition et la consulter', async ({ page }) => {
  await page.goto('/gestion/parametres');
  await page.getByRole('link', { name: /^IA et budget/ }).click();
  await expect(page.getByRole('heading', { name: 'Saisie assistée (IA)', level: 1 })).toBeVisible();
  await expect(page.getByText(/Réservé par prudence : 0.00\sCHF/)).toBeVisible();
  // Moteurs interchangeables (décision 0030) : les moteurs réels sont listés, verrouillés.
  await expect(page.locator('.ia-providers')).toContainText(/API Anthropic.*facturable.*verrouillé/);
  await expect(page.locator('.ia-providers')).toContainText(/Tâche Claude Code.*verrouillé/);
  await expect(page.getByRole('button', { name: 'Lancer l’envoi' })).toBeDisabled();

  await page.getByLabel('Activer la saisie assistée').check();
  await page.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByRole('status')).toContainText('Réglages enregistrés');

  const select = page.getByLabel('Bouteille à analyser');
  const value = await select.locator('option').nth(1).getAttribute('value');
  await select.selectOption(value!);
  await page.getByRole('button', { name: 'Ajouter à la file' }).click();
  await expect(page.getByRole('status')).toContainText('ajoutée');
  await page.getByRole('button', { name: 'Lancer l’envoi' }).click();
  await expect(page.getByRole('status')).toContainText(/demande\(s\) envoyée\(s\)/);
  await expect(page.locator('.ia-jobs li').first()).toContainText('Terminée');
  const first = page.locator('.ia-jobs > li').first();
  await first.getByRole('button', { name: 'Revoir' }).click();
  await expect(first.locator('.ia-table')).toContainText('Moteur simulé');
  await expect(first.locator('.ia-table')).toContainText('Estimé');
  // Rien n'est coché par défaut : l'acceptation reste un geste explicite.
  await expect(first.getByRole('button', { name: /Appliquer la sélection \(0\)/ })).toBeDisabled();
  await page.screenshot({ path: `storage/e2e-results/ia-${test.info().project.name}.png`, fullPage: true });

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('ajouter une bouteille par photo, revoir les propositions et valider le visuel', async ({ page }) => {
  artisan('tinker', '--execute=App\\Ai\\AiSettings::put(["enabled" => true]);');
  await page.goto('/gestion/ia');
  await page.getByLabel('Photos des bouteilles').setInputFiles('database/seeders/demo/bottle-2.webp');
  await page.getByRole('button', { name: /brouillon\(s\) et analyser/ }).click();
  await expect(page.getByRole('status')).toContainText('1 brouillon(s) créé(s), 1 analyse(s) lancée(s)');

  const job = page.locator('.ia-jobs > li').filter({ hasText: 'À identifier' }).first();
  await job.getByRole('button', { name: 'Revoir' }).click();
  const review = job.locator('.ia-review');
  await expect(review.getByRole('img', { name: 'Visuel détouré proposé' })).toBeVisible();
  await review.getByLabel('Accepter Degré (% vol.)').check();
  await review.getByLabel('Accepter Nom').check();
  await review.getByRole('button', { name: /Appliquer la sélection \(2\)/ }).click();
  await expect(review.getByRole('status')).toContainText('2 champ(s) appliqué(s)');
  await expect(review.getByRole('status')).toContainText('n’est pas publiée');
  await review.getByRole('button', { name: 'Valider le visuel' }).click();
  await expect(review.getByRole('status')).toContainText('Visuel validé');
  // Lot 9B : classement proposé pendant la revue de l'ajout (moteur simulé), rien sans geste.
  const classement = review.getByTestId('classement');
  await expect(classement.getByRole('heading', { name: 'Type, sous-catégorie et mots-clés proposés' })).toBeVisible();
  await classement.getByRole('button', { name: 'Proposer un classement' }).click();
  await expect(classement).toContainText('Moteur simulé');
  await page.screenshot({ path: `storage/e2e-results/ia-revue-${test.info().project.name}.png`, fullPage: true });

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('audit par règles : corrections mécaniques proposées puis refusées, fiche intacte', async ({ page }) => {
  artisan(
    'tinker',
    '--execute=$b = App\\Models\\Bottle::query()->orderBy("id")->first()->replicate(); $b->uuid = (string) Illuminate\\Support\\Str::uuid7(); $b->name = "  Audit   e2e  "; $b->draft_source = "photo_ia"; $b->published_at = null; $b->save();',
  );
  await page.goto('/gestion/ia');
  await page.getByRole('button', { name: 'Lancer l’audit' }).click();
  await expect(page.getByRole('status')).toContainText(/fiche\(s\) contrôlée\(s\)/);
  const job = page.locator('.ia-jobs > li', { hasText: 'Audit e2e' }).first();
  await expect(job).toContainText('audit');
  await job.getByRole('button', { name: 'Revoir' }).click();
  await expect(job.locator('.ia-table')).toContainText('Contrôle automatique');
  await expect(job.getByText(/Audit par règles/)).toBeVisible();
  await job.getByRole('button', { name: 'Tout refuser' }).click();
  await expect(page.getByRole('status')).toBeVisible();
});

test('budget par usage et données envoyées au moteur, consultables sans rien envoyer (lot 6f)', async ({ page }) => {
  await page.goto('/gestion/ia');
  await expect(page.getByTestId('ia-usages')).toContainText('Enrichissement des fiches');
  await expect(page.getByTestId('ia-usages')).toContainText('Mon sommelier');
  await expect(page.getByTestId('ia-usages')).toContainText('Conseils aux invités');
  await expect(page.getByRole('spinbutton', { name: 'Mon sommelier (CHF)' })).toHaveValue('');
  const donnees = page.getByTestId('ia-donnees');
  await donnees.locator('summary').click();
  await expect(donnees).toContainText('Degré');
  await expect(donnees).toContainText('Prix d’achat, fournisseurs');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
