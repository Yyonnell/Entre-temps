import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 8a (mandat du 27.12) : barre fixe du smartphone, accès rapides de l'accueil, Collection allégée. */
test.use({ storageState: ADMIN_STATE });

test('barre fixe du smartphone : cinq onglets, états actifs, rien de masqué, effacée au clavier et sous un panneau', async ({ page }, testInfo) => {
  await page.goto('/gestion');
  const bar = page.getByRole('navigation', { name: 'Navigation principale' });
  if (testInfo.project.name === 'desktop') {
    // Ordinateur : menu en tête inchangé, pas de barre.
    await expect(bar).toBeHidden();
    await expect(page.getByRole('navigation', { name: 'Gestion' })).toBeVisible();
    await expect(page.locator('.admin-top').getByRole('button', { name: 'Se déconnecter' })).toBeVisible();
    return;
  }
  await expect(bar).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Gestion' })).toBeHidden();
  await expect(bar.getByRole('link', { name: 'Accueil' })).toHaveAttribute('aria-current', 'page');

  for (const [tab, heading] of [
    ['Ma carte', 'Ma carte'],
    ['Dégustations', 'Dégustations organisées'],
    ['Sommelier', 'Mon sommelier'],
    ['Plus', 'Paramètres'],
  ] as const) {
    await bar.getByRole('link', { name: tab, exact: true }).click();
    await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible();
    await expect(bar.getByRole('link', { name: tab, exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(bar.locator('[aria-current="page"]')).toHaveCount(1);
  }

  // « Plus » : fonctions secondaires et déconnexion ; la gestion des comptes invités y est regroupée.
  const logout = page.getByRole('button', { name: 'Se déconnecter' });
  // Rien n'est masqué : le bas de la page reste au-dessus de la barre (mesuré une fois la page entièrement chargée).
  await expect(async () => {
    await logout.scrollIntoViewIfNeeded();
    const [logoutBox, barBox] = await Promise.all([logout.boundingBox(), bar.boundingBox()]);
    expect(logoutBox!.y + logoutBox!.height).toBeLessThanOrEqual(barBox!.y);
  }).toPass({ timeout: 5000 });
  await page.getByRole('link', { name: /^Comptes invités/ }).click();
  await expect(page.getByRole('link', { name: '← Paramètres' })).toBeVisible();
  await expect(bar.getByRole('link', { name: 'Plus', exact: true })).toHaveAttribute('aria-current', 'page');

  // Clavier : la barre s'efface pendant la saisie, puis revient.
  await bar.getByRole('link', { name: 'Ma carte', exact: true }).click();
  const search = page.getByRole('searchbox').first();
  await search.focus();
  await expect(bar).toBeHidden();
  await search.blur();
  await expect(bar).toBeVisible();
  // Panneau (fiche) ouvert : barre effacée.
  await page.locator('.bottle-open').first().click();
  await expect(page.getByRole('dialog').first()).toBeVisible();
  await expect(bar).toBeHidden();
  await page.keyboard.press('Escape');
  await expect(bar).toBeVisible();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await page.screenshot({ path: `storage/e2e-results/barre-mobile-${testInfo.project.name}.png` });
});

test('accueil : recherche rapide, sans historique de fiches ni de dégustations ; Gérer mes bouteilles avec l’ajout en tête', async ({ page }) => {
  // Mandat ergonomie du 27.12 : la liste gardée dans le navigateur par le lot 8a est effacée au chargement.
  await page.goto('/gestion');
  await page.evaluate(() => localStorage.setItem('et.gestion.recent', '["00000000-0000-0000-0000-000000000000"]'));
  await page.reload();
  await expect(page.locator('.home')).toBeVisible();
  expect(await page.evaluate(() => localStorage.getItem('et.gestion.recent'))).toBeNull();
  await expect(page.getByTestId('fiches-recentes')).toHaveCount(0);
  await expect(page.getByTestId('degustations-recentes')).toHaveCount(0);

  await page.getByLabel('Rechercher une bouteille').fill('glen d');
  const found = page.getByTestId('recherche-accueil');
  await found.getByRole('link', { name: /Glen d’Or 18 ans/ }).click();
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  // Consulter une fiche ne laisse plus de trace dans le navigateur.
  expect(await page.evaluate(() => localStorage.getItem('et.gestion.recent'))).toBeNull();

  // Collection : Contrôle qualité, Statistiques et Ajouter sont passés dans les tuiles de l'accueil.
  await page.goto('/gestion/collection');
  await expect(page.getByRole('heading', { name: 'Gérer mes bouteilles', level: 1 })).toBeVisible();
  const head = page.locator('.collection-head');
  await expect(head.getByRole('link')).toHaveCount(0);
  // Décision 0095 : le même ajout que depuis l'accueil.
  await head.getByRole('button', { name: '+ Ajouter une bouteille' }).click();
  await expect(page.getByRole('dialog', { name: 'Ajouter une bouteille' })).toBeVisible();
});
