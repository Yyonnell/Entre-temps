import { expect, test } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Lot 2a : saisie assistée avec le moteur simulé (aucune IA, aucun coût), propositions sans modification de la fiche. */
test.use({ storageState: ADMIN_STATE });

test.afterAll(() => {
  artisan('tinker', '--execute=App\\Models\\AiJob::query()->delete(); App\\Models\\Bottle::query()->whereNotNull("draft_source")->get()->each->delete(); App\\Models\\Setting::query()->whereKey("ia")->delete();');
});

const LECTURE = 'Lire l’étiquette avec l’IA';

test('piloter : interrupteur, tableau de bord, réglages repliés, données puis jeton en dernier', async ({ page }) => {
  await page.goto('/gestion/parametres');
  await page.getByRole('link', { name: /^Charles · IA et budget/ }).click();
  await expect(page.getByRole('heading', { name: 'Charles · IA et budget', level: 1 })).toBeVisible();
  const power = page.getByRole('switch', { name: 'Utiliser l’IA' });
  await expect(power).toHaveAttribute('aria-checked', 'false');
  await expect(page.getByTestId('ia-etat')).toContainText('Charles est désactivé');
  await expect(page.getByTestId('ia-reserve')).toHaveText(/0.00\sCHF/);
  await expect(page.getByRole('meter')).toHaveAttribute('aria-valuenow', '0');
  // Ni file, ni ajout, ni audit ici : chacun est dans son parcours.
  await expect(page.getByRole('heading', { name: 'Demandes' })).toHaveCount(0);
  await page.getByRole('tab', { name: 'Réglages' }).click();
  await expect(page.locator('details.plus-fold > summary h2')).toHaveText(['Disponibilité et choix des moteurs', 'Ce qui est envoyé au moteur', 'Jeton de la tâche']);
  await expect(page.getByRole('button', { name: 'Créer un jeton' })).toBeHidden();
  await page.getByText('Disponibilité et choix des moteurs').click();
  await expect(page.locator('.ia-providers')).toContainText(/API Anthropic.*facturable.*verrouillé/);
  await page.getByRole('tab', { name: 'Ce mois-ci' }).click();

  await power.click();
  await expect(page.getByRole('status')).toContainText('IA allumée');
  await expect(power).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByTestId('ia-etat')).toContainText('Moteur simulé');
  await page.screenshot({ path: `storage/e2e-results/ia-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await power.click();
  await expect(power).toHaveAttribute('aria-checked', 'false');
});

test('fiche : lecture demandée, revue et annulation sur place, sans passer par la page IA', async ({ page }) => {
  artisan('tinker', '--execute=App\\Ai\\AiSettings::put(["enabled" => true]);');
  await page.goto('/gestion/collection');
  await page.getByTestId('collection-row').first().locator('.admin-row-open').click();
  const jobs = page.getByTestId('private-panel').getByTestId('ia-demandes');
  // Le geste ne nomme que sa propre demande : rien d'autre ne part avec elle.
  const [sent] = await Promise.all([page.waitForRequest('**/gestion/api/ia/envois'), jobs.getByRole('button', { name: LECTURE }).click()]);
  expect(sent.postDataJSON()).toEqual({ jobs: [expect.any(String)] });
  await expect(jobs.getByRole('status')).toContainText('1 demande(s) envoyée(s)');
  const first = jobs.getByTestId('ia-demande').first();
  await expect(first).toContainText('Terminée');
  await first.getByRole('button', { name: 'Revoir' }).click();
  await expect(first.locator('.ia-table')).toContainText('Moteur simulé');
  await expect(first.locator('.ia-table')).toContainText('Estimé');
  // Rien n'est coché par défaut : l'acceptation reste un geste explicite.
  await expect(first.getByRole('button', { name: /Appliquer la sélection \(0\)/ })).toBeDisabled();
});

test('série par photos : brouillon, propositions et visuel revus dans la fiche', async ({ page }) => {
  artisan('tinker', '--execute=App\\Ai\\AiSettings::put(["enabled" => true]);');
  await page.goto('/gestion/collection?ajouter=1');
  const editor = page.getByRole('dialog', { name: 'Ajouter une bouteille' });
  await editor.getByRole('button', { name: 'En série' }).click();
  const batch = editor.getByTestId('serie-photos');
  await batch.locator('input[type=file]').setInputFiles('database/seeders/demo/bottle-2.webp');
  const [sent] = await Promise.all([page.waitForRequest('**/gestion/api/ia/envois'), batch.getByRole('button', { name: 'Créer et lire les étiquettes' }).click()]);
  expect(sent.postDataJSON()).toEqual({ jobs: [expect.any(String)] });
  await expect(batch.getByRole('status')).toContainText('1 brouillon(s) créé(s), non publié(s). 1 demande(s) envoyée(s)');
  await batch.getByRole('link', { name: 'Revoir le brouillon 1' }).click();

  const job = page.getByTestId('private-panel').getByTestId('ia-demande').first();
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

test('contrôle qualité : corrections mécaniques proposées puis refusées, fiche intacte', async ({ page }) => {
  artisan(
    'tinker',
    '--execute=$b = App\\Models\\Bottle::query()->orderBy("id")->first()->replicate(); $b->uuid = (string) Illuminate\\Support\\Str::uuid7(); $b->name = "  Audit   e2e  "; $b->draft_source = "photo_ia"; $b->published_at = null; $b->save();',
  );
  await page.goto('/gestion/qualite');
  await page.getByRole('button', { name: 'Actions et suivi' }).click();
  await page.getByRole('button', { name: 'Chercher les corrections mécaniques' }).click();
  await expect(page.getByTestId('actions-notice')).toContainText('corrections à revoir');
  const job = page.getByTestId('propositions').getByTestId('ia-demande').filter({ hasText: 'Audit e2e' }).filter({ hasText: 'à revoir' }).first();
  await expect(job).toContainText('correction mécanique');
  await job.getByRole('button', { name: 'Revoir' }).click();
  await expect(job.locator('.ia-table')).toContainText('Contrôle automatique');
  await expect(job.getByText(/Audit par règles/)).toBeVisible();
  await job.getByRole('button', { name: 'Tout refuser' }).click();
  await expect(page.getByTestId('propositions').getByTestId('ia-demande').filter({ hasText: 'Audit e2e' }).filter({ hasText: 'à revoir' })).toHaveCount(0);
});

test('budget par usage et données envoyées au moteur, consultables sans rien envoyer (lot 6f)', async ({ page }) => {
  await page.goto('/gestion/ia');
  await expect(page.getByTestId('ia-usages')).toContainText('Enrichissement des fiches');
  await expect(page.getByTestId('ia-usages')).toContainText('Mon sommelier');
  await expect(page.getByTestId('ia-usages')).toContainText('Conseils et profils invités');
  await page.getByRole('tab', { name: 'Réglages' }).click();
  await expect(page.getByRole('spinbutton', { name: 'Mon sommelier (CHF)' })).toHaveValue('');
  const donnees = page.getByTestId('ia-donnees');
  await donnees.locator('summary').click();
  await expect(donnees).toContainText('Degré');
  await expect(donnees).toContainText('Prix d’achat, fournisseurs');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
