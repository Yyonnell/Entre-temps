import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 4 : conseils d'achat (socle local, administrateur). */
test.use({ storageState: ADMIN_STATE });

test('profil expliqué puis analyse critique sans prix inventé', async ({ page }) => {
  // Lot 6b : rubrique « Mon sommelier ».
  await page.goto('/gestion/collection');
  await page.getByRole('navigation', { name: 'Gestion' }).getByRole('link', { name: 'Mon sommelier' }).click();
  await expect(page).toHaveURL(/\/gestion\/sommelier$/);
  await expect(page.getByRole('heading', { name: 'Mon sommelier', level: 1 })).toBeVisible();
  await expect(page.getByText(/ne compte pas comme un avis négatif/)).toBeVisible();

  await page.getByLabel('Nom (expression exacte si possible)').fill('Bouteille envisagée');
  await page.getByRole('button', { name: 'Analyser' }).click();
  const result = page.getByRole('status');
  await expect(result).toContainText('Informations insuffisantes');
  await expect(result).toContainText('Aucun prix : pas de verdict financier.');

  await page.getByLabel('Catégorie').selectOption({ label: 'Whisky' });
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Boisé' }).selectOption('4');
  await page.getByRole('combobox', { name: 'Fumé' }).selectOption('0');
  await page.getByLabel('Prix vu (CHF, facultatif, non vérifié)').fill('89');
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).not.toContainText('Informations insuffisantes');
  await expect(result).toContainText('pas de conclusion sur le rapport qualité-prix');
  await expect(result).toContainText('La décision vous appartient.');

  // Liste d'envies (lot 4b) : l'analyse est conservée, datée, réanalysable, puis retirée.
  const name = `Envie ${test.info().project.name}`;
  await page.getByLabel('Nom (expression exacte si possible)').fill(name);
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).toContainText(name);
  // Modifier un critère après l'analyse l'invalide : on ne peut pas garder A sous le nom de B.
  await page.getByLabel('Nom (expression exacte si possible)').fill(`${name} B`);
  await expect(page.locator('.advice-result')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Garder dans ma liste d’envies' })).toHaveCount(0);
  await page.getByLabel('Nom (expression exacte si possible)').fill(name);
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(result).toContainText(name);
  await page.getByLabel('Note pour la liste d’envies (facultatif)').fill('Vue chez le caviste');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();
  await expect(page.getByRole('button', { name: 'Gardée dans ma liste d’envies' })).toBeDisabled();
  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish).toContainText('Note : Vue chez le caviste');
  await expect(wish).toContainText('prix vu 89 CHF (non vérifié)');
  await wish.getByText(/Voir l’analyse du/).click();
  await expect(wish).toContainText('Par dimension');
  await expect(wish).toContainText('Affinité gustative');
  await wish.getByRole('button', { name: 'Refaire l’analyse' }).click();
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('réanalysée');
  await wish.getByLabel(`Statut de ${name}`).selectOption('achetee');
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('Statut mis à jour');
  await expect(wish).toHaveCount(0); // « Envies en cours » par défaut
  await page.getByRole('button', { name: 'Toutes' }).click();
  await expect(wish).toContainText('Achetée');
  page.once('dialog', (d) => void d.accept());
  await wish.getByRole('button', { name: 'Retirer' }).click();
  await expect(wish).toHaveCount(0);
  await page.screenshot({ path: `storage/e2e-results/conseils-achat-${test.info().project.name}.png`, fullPage: true });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('une envie avec son lien devient une fiche de collection non publiée (lot 4c)', async ({ page }) => {
  const name = `Envie fiche ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/conseils');
  await page.getByLabel('Nom (expression exacte si possible)').fill(name);
  await page.getByRole('combobox', { name: 'Fruité' }).selectOption('3');
  await page.getByRole('button', { name: 'Analyser' }).click();
  await expect(page.locator('.advice-result')).toContainText(name);
  await page.getByLabel('Lien de référence (facultatif, jamais consulté par l’application)').fill('https://caviste.exemple.invalid/bouteille');
  await page.getByRole('button', { name: 'Garder dans ma liste d’envies' }).click();

  const wish = page.getByTestId('wish').filter({ hasText: name });
  await expect(wish.getByRole('link', { name: 'caviste.exemple.invalid/bouteille' })).toHaveAttribute('rel', /noopener/);
  await wish.getByRole('button', { name: 'Modifier' }).click();
  await wish.getByLabel('Note').fill('Prise au salon');
  await wish.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(wish).toContainText('Note : Prise au salon');

  await wish.getByRole('button', { name: 'Ajouter à ma collection' }).click();
  await wish.getByLabel('Catégorie de la fiche').selectOption({ label: 'Rhum' });
  // Le lien reste privé par défaut.
  await expect(wish.getByRole('checkbox', { name: /Ajouter le lien aux sources de la fiche/ })).not.toBeChecked();
  await wish.getByRole('button', { name: 'Créer la fiche' }).click();
  await expect(page.locator('.wishlist').getByRole('status')).toContainText('créée dans votre collection, non publiée');
  await expect(wish).toContainText('Achetée');
  await expect(wish.getByRole('button', { name: 'Ajouter à ma collection' })).toHaveCount(0);
  await wish.getByRole('link', { name }).click();
  await expect(page.getByRole('dialog')).toContainText(name);
});

test('Mon sommelier : profils par catégorie, possédé et apprécié distingués (lot 6c)', async ({ page }) => {
  await page.goto('/gestion/sommelier');
  const profil = page.getByTestId('profil-aromatique');
  await expect(profil.getByRole('heading', { name: 'Profil global', level: 3 })).toBeVisible();
  await profil.getByLabel('Profil').selectOption('whisky/');
  await expect(profil.getByRole('heading', { name: 'Whisky', level: 3 })).toBeVisible();
  await expect(profil.getByTestId('possede-apprecie')).toContainText('Posséder une bouteille ne veut pas dire l’apprécier.');
  await expect(profil.getByTestId('dimensions-categorie')).toContainText('Tourbe');
  await expect(profil).not.toContainText('Port Royal Réserve');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});
