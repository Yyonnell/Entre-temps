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
    ['Collection', 'Collection'],
    ['Dégustations', 'Dégustations'],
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
  await logout.scrollIntoViewIfNeeded();
  await expect(logout).toBeVisible();
  // Rien n'est masqué : le bas de la page reste au-dessus de la barre.
  const [logoutBox, barBox] = await Promise.all([logout.boundingBox(), bar.boundingBox()]);
  expect(logoutBox!.y + logoutBox!.height).toBeLessThanOrEqual(barBox!.y);
  await page.getByRole('link', { name: /^Comptes invités/ }).click();
  await expect(page.getByRole('link', { name: '← Paramètres' })).toBeVisible();
  await expect(bar.getByRole('link', { name: 'Plus', exact: true })).toHaveAttribute('aria-current', 'page');

  // Clavier : la barre s'efface pendant la saisie, puis revient.
  await bar.getByRole('link', { name: 'Collection', exact: true }).click();
  const search = page.getByRole('searchbox').first();
  await search.focus();
  await expect(bar).toBeHidden();
  await search.blur();
  await expect(bar).toBeVisible();
  // Panneau (fiche) ouvert : barre effacée.
  await page.getByTestId('collection-row').first().locator('.admin-row-open').click();
  await expect(page.getByRole('dialog').first()).toBeVisible();
  await expect(bar).toBeHidden();
  await page.keyboard.press('Escape');
  await expect(bar).toBeVisible();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await page.screenshot({ path: `storage/e2e-results/barre-mobile-${testInfo.project.name}.png` });
});

test('accueil : recherche rapide, dernières fiches et dernières dégustations ; Collection sans raccourcis', async ({ page }) => {
  await page.goto('/gestion');
  await page.evaluate(() => localStorage.removeItem('et.gestion.recent'));
  await page.reload();
  await expect(page.getByTestId('fiches-recentes')).toHaveCount(0);
  await page.getByLabel('Rechercher une bouteille').fill('glen d');
  const found = page.getByTestId('recherche-accueil');
  await found.getByRole('link', { name: /Glen d’Or 18 ans/ }).click();
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();

  // Seuls des identifiants sont gardés dans le navigateur.
  const stored = await page.evaluate(() => localStorage.getItem('et.gestion.recent') ?? '');
  expect(stored).not.toContain('Glen');
  expect(JSON.parse(stored)).toEqual([expect.stringMatching(/^[0-9a-f-]{36}$/)]);

  await page.goto('/gestion');
  await expect(page.getByTestId('fiches-recentes').getByRole('link', { name: 'Glen d’Or 18 ans' })).toBeVisible();
  await expect(page.getByTestId('degustations-recentes').getByRole('link').first()).toContainText('/100');

  // Collection : Contrôle qualité, Statistiques et Ajouter sont passés dans les tuiles de l'accueil.
  await page.goto('/gestion/collection');
  await expect(page.getByRole('heading', { name: 'Collection', level: 1 })).toBeVisible();
  const head = page.locator('.collection-head');
  await expect(head.getByRole('link')).toHaveCount(0);
  await expect(head.getByRole('button', { name: '+ Ajouter' })).toHaveCount(0);
});
