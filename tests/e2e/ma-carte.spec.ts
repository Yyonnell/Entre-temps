import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** « Ma carte » des hôtes (décision 0095) : consulter toute la collection comme la carte des invités, avec ses propres avis. */
test.use({ storageState: ADMIN_STATE });

test('ma carte : filtres, fiche complète, comparaison, vue retrouvée', async ({ page }) => {
  const shot = (n: string) => page.screenshot({ path: `storage/e2e-results/ma-carte-${n}-${test.info().project.name}.png` });
  const fits = async () => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  // Une bouteille au profil voisin de Glen d'Or : la collection de démonstration n'en a pas.
  await page.route('**/gestion/api/collection/carte', async (r) => {
    const c = await (await r.fetch()).json();
    const glen = c.bottles.find((b: { name: string }) => b.name === 'Glen d’Or 18 ans');
    Object.assign(c.bottles.find((b: { name: string }) => b.name === 'Kumo Harmony'), { axes: glen.axes, aromaFamilies: glen.aromaFamilies, categoryKey: glen.categoryKey });
    await r.fulfill({ json: c });
  });
  await page.goto('/gestion');
  await fits();
  await shot('accueil');
  await page.getByRole('navigation', { name: 'Accès principaux' }).getByRole('link', { name: /^Ma carte/ }).click();
  await expect(page.getByRole('heading', { name: 'Ma carte', level: 1 })).toBeVisible();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await expect(page.getByRole('tab', { name: /^Disponibles/ })).toHaveAttribute('aria-selected', 'true');
  const all = Number((await page.getByRole('tab', { name: /^Toutes/ }).innerText()).replace(/\D/g, ''));
  await page.getByRole('tab', { name: /^Toutes/ }).click();
  await expect(page.locator('article.bottle')).toHaveCount(all);
  await fits();
  await shot('galerie');

  await page.getByRole('searchbox', { name: 'Rechercher' }).fill('glen d');
  await page.locator('.bottle-open').filter({ hasText: 'Glen d’Or 18 ans' }).click();
  const fiche = page.getByRole('dialog').first();
  await expect(fiche.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  for (const id of ['fiche-evaluations', 'fiche-avis-invites', 'fiche-accord', 'fiche-voisines', 'private-panel']) await expect(fiche.getByTestId(id)).toBeVisible();
  // Mes évaluations remplacent « L'avis des hôtes », sans doublon ; les détails techniques sont visibles.
  await expect(fiche.getByRole('heading', { name: 'L’avis des hôtes' })).toHaveCount(0);
  await expect(fiche.getByRole('heading', { name: 'Détails techniques' })).toBeVisible();
  await fiche.getByTestId('fiche-evaluations').scrollIntoViewIfNeeded();
  await shot('fiche');

  // Comparer depuis la fiche, puis retour à cette fiche.
  await fiche.getByRole('button', { name: 'Comparer', exact: true }).click();
  await page.getByRole('button', { name: /Retour à la fiche/ }).click();
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  // Une bouteille similaire s'ouvre dans la même fiche.
  const near = page.getByTestId('fiche-voisines').getByRole('button').first();
  const name = 'Kumo Harmony';
  await near.filter({ hasText: name }).click();
  await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
  await page.getByRole('button', { name: 'Fermer la fiche' }).click();

  // Recherche et statut retrouvés après être allé ailleurs.
  await expect(page.getByRole('searchbox', { name: 'Rechercher' })).toHaveValue('glen d');
  await page.getByRole('link', { name: 'L’Entre-Temps — Accueil' }).click();
  await page.getByRole('navigation', { name: 'Accès principaux' }).getByRole('link', { name: /^Ma carte/ }).click();
  await expect(page.getByRole('searchbox', { name: 'Rechercher' })).toHaveValue('glen d');
  await expect(page.getByRole('tab', { name: /^Toutes/ })).toHaveAttribute('aria-selected', 'true');

  // « Gérer mes bouteilles » reste à portée de main dans Paramètres.
  await page.goto('/gestion/parametres');
  await page.getByRole('link', { name: /^Gérer mes bouteilles/ }).click();
  await expect(page.getByRole('button', { name: '+ Ajouter une bouteille' })).toBeVisible();
  await expect(page.getByTestId('collection-row').first().getByRole('button', { name: /^Modifier / })).toBeVisible();
  await fits();
  await shot('gerer');
});
