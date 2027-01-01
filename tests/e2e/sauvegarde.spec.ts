import { expect, test } from '@playwright/test';
import { ADMIN_STATE, artisan, openAdvancedSettings } from './support';

/** Sous-lot 1b-D : export complet chiffré depuis Plus › Sauvegarde. */
test.use({ storageState: ADMIN_STATE });

test('créer un export chiffré, le télécharger puis le supprimer', async ({ page, isMobile }) => {
  // Lot 6b : Paramètres › Avancé.
  await page.goto('/gestion/parametres');
  await openAdvancedSettings(page);
  await page.getByRole('link', { name: /^Sauvegarde/ }).click();
  await expect(page.getByRole('heading', { name: 'Sauvegarde', level: 1 })).toBeVisible();

  await page.getByLabel(/Mot de passe de l’export/).fill('phrase-e2e-export-2026');
  await page.getByLabel('Confirmer le mot de passe').fill('phrase-e2e-autre');
  await page.getByRole('button', { name: 'Créer l’export' }).click();
  await expect(page.getByRole('alert')).toContainText('diffèrent');

  await page.getByLabel('Confirmer le mot de passe').fill('phrase-e2e-export-2026');
  await page.getByRole('button', { name: 'Créer l’export' }).click();
  await expect(page.getByRole('status')).toContainText('Export vérifié', { timeout: 30_000 });

  const item = page.locator('.export-list li').first();
  await expect(item.getByRole('link', { name: 'Télécharger' })).toBeVisible();
  await page.screenshot({ path: `storage/e2e-results/sauvegarde-${test.info().project.name}.png`, fullPage: true });

  if (!isMobile) {
    const [download] = await Promise.all([page.waitForEvent('download'), item.getByRole('link', { name: 'Télécharger' }).click()]);
    expect(download.suggestedFilename()).toMatch(/^entretemps-export-\d{8}-\d{6}(-\d+)?\.zip$/);
  }

  const before = await page.locator('.export-list li').count();
  await item.getByRole('button', { name: /^Supprimer l’export/ }).click();
  await item.getByRole('button', { name: 'Confirmer la suppression' }).click();
  await expect(page.locator('.export-list li')).toHaveCount(before - 1);

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

/**
 * Clôture du lot 1 (24.12) : restaurer depuis l'administration, sans commande serveur.
 * Export, modification, contrôle (intégrité, conséquences), confirmation « RESTAURER »,
 * puis retour arrière par la sauvegarde préalable.
 */
test('restaurer une sauvegarde puis revenir en arrière', async ({ page, isMobile }) => {
  test.setTimeout(120_000);
  const password = 'phrase-e2e-restauration-2026';
  const rename = (from: string, to: string) =>
    artisan('tinker', `--execute=DB::table('bottles')->where('name', '${from}')->update(['name' => '${to}']);`);

  await page.goto('/gestion/sauvegarde');
  await page.getByLabel(/Mot de passe de l’export/).fill(password);
  await page.getByLabel('Confirmer le mot de passe').fill(password);
  await page.getByRole('button', { name: 'Créer l’export' }).click();
  await expect(page.getByRole('status')).toContainText('Export vérifié', { timeout: 30_000 });

  rename('Canne des Îles', 'Canne modifiée après export');
  try {
    const restore = page.locator('section.restore');
    await page.getByRole('button', { name: 'Restaurer', exact: true }).click();
    await expect(restore.getByRole('heading', { name: 'Restaurer toute la collection' })).toBeVisible();
    await expect(restore.getByRole('link', { name: /Imports \(ETIF\)/ })).toBeVisible();
    // Décision 0031 : état du dernier essai de restauration à blanc (aucun dans l'environnement e2e).
    await restore.getByText(/^Dernier essai à blanc/).click();
    await expect(restore.locator('.restore-drill')).toContainText(/essai de restauration à blanc/);
    await restore.getByLabel('Export présent sur l’hébergement').selectOption({ index: 1 });
    await restore.getByLabel('Mot de passe de la sauvegarde').fill('mauvais-mot-de-passe');
    await restore.getByRole('button', { name: 'Contrôler la sauvegarde' }).click();
    await expect(restore.getByRole('alert')).toContainText('Mot de passe incorrect');

    await restore.getByLabel('Mot de passe de la sauvegarde').fill(password);
    await restore.getByRole('button', { name: 'Contrôler la sauvegarde' }).click();
    const preview = restore.getByTestId('restore-preview');
    await expect(restore).toContainText('Intégrité vérifiée', { timeout: 30_000 });
    await expect(preview.getByRole('row', { name: /Bouteilles/ })).toBeVisible();
    const go = preview.getByRole('button', { name: 'Remplacer la collection par cette sauvegarde' });
    await expect(go).toBeDisabled();
    await preview.getByLabel(/Pour confirmer/).fill('restaurer');
    await expect(go).toBeDisabled();
    await preview.getByLabel(/Pour confirmer/).fill('RESTAURER');
    await page.screenshot({ path: `storage/e2e-results/restauration-${test.info().project.name}.png`, fullPage: true });
    // Débordement horizontal : la liste des éléments fautifs figure dans le message d'échec.
    const wide = await page.evaluate(() =>
      Array.from(document.querySelectorAll('section.restore *'))
        .filter((el) => el.getBoundingClientRect().right > window.innerWidth + 1)
        .map((el) => `${el.tagName.toLowerCase()}.${el.className}:${Math.round(el.getBoundingClientRect().right - window.innerWidth)}`),
    );
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, wide.join(', ')).toBeLessThanOrEqual(1);
    // Rien ne déborde du bloc « Restaurer » (tableau, textes, bouton), même sur téléphone.
    const spill = await restore.evaluate((block) => {
      const edge = block.getBoundingClientRect().right;
      return Math.max(...Array.from(block.querySelectorAll('*')).map((el) => el.getBoundingClientRect().right - edge));
    });
    expect(spill).toBeLessThanOrEqual(1);
    if (isMobile) return; // Parcours complet vérifié une fois, sur ordinateur.

    await go.click();
    await expect(restore.locator('.success')).toContainText('restaurée et contrôlée', { timeout: 60_000 });
    await page.goto('/gestion/collection');
    await expect(page.getByTestId('collection-row').filter({ hasText: 'Canne des Îles' })).toHaveCount(1);

    // Retour arrière : la sauvegarde préalable remet l'état d'avant la restauration.
    await page.goto('/gestion/sauvegarde?onglet=restaurer');
    await restore.getByText('Dernière restauration et retour arrière').click();
    await restore.getByRole('button', { name: /Revenir à l’état d’avant/ }).click();
    await restore.getByLabel('Mot de passe de la sauvegarde').fill(password);
    await restore.getByRole('button', { name: 'Contrôler la sauvegarde' }).click();
    await expect(restore).toContainText('Intégrité vérifiée', { timeout: 30_000 });
    await preview.getByLabel(/Pour confirmer/).fill('RESTAURER');
    await preview.getByRole('button', { name: 'Remplacer la collection par cette sauvegarde' }).click();
    await expect(restore.locator('.success')).toContainText('restaurée et contrôlée', { timeout: 60_000 });
    await page.goto('/gestion/collection');
    await expect(page.getByTestId('collection-row').filter({ hasText: 'Canne modifiée après export' })).toHaveCount(1);
  } finally {
    rename('Canne modifiée après export', 'Canne des Îles');
  }
});
