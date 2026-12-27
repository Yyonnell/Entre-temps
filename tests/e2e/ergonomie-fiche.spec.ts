import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Mandat ergonomie du 27.12 : actions sous l'identification, favori près du nom, saisie protégée, vue retrouvée. */
test.use({ storageState: ADMIN_STATE });

test('fiche de gestion : Évaluer, Modifier et statut sous l’identification ; favori près du nom ; qualité en bas', async ({ page }) => {
  await page.goto('/gestion/collection');
  await page.getByPlaceholder('Nom, marque, pays…').fill('glen d');
  await page.getByRole('button', { name: /Glen d’Or 18 ans/ }).first().click();
  const fiche = page.getByRole('dialog');
  const actions = fiche.getByTestId('fiche-actions');
  await expect(actions.getByRole('button')).toHaveText(['★ Évaluer', 'Modifier', 'Marquer terminée']);

  // Le favori se règle d'un geste à côté du nom ; la synthèse le reprend, sans case à cocher en double.
  const heart = fiche.locator('.fiche-title-row').getByRole('button');
  const before = await heart.getAttribute('aria-pressed');
  await heart.click();
  await expect(heart).toHaveAttribute('aria-pressed', before === 'true' ? 'false' : 'true');
  await expect(fiche.getByTestId('fiche-synthese')).toContainText(before === 'true' ? 'Disponible' : 'favori');
  await heart.click();
  await expect(heart).toHaveAttribute('aria-pressed', before ?? 'false');
  await expect(fiche.getByRole('checkbox', { name: 'Favori' })).toHaveCount(0);
  await expect(fiche.getByRole('combobox', { name: 'Racheter ?' })).toHaveCount(0);

  // Notes générales repliées ; contrôle qualité après les achats.
  await expect(fiche.getByTestId('notes-generales')).not.toHaveAttribute('open', '');
  const order = await fiche.getByTestId('private-panel').evaluate((panel) => {
    const q = panel.querySelector('[data-testid="fiche-quality"]');
    const a = panel.querySelector('#p-achats');
    return q && a ? Boolean(a.compareDocumentPosition(q) & Node.DOCUMENT_POSITION_FOLLOWING) : null;
  });
  expect(order).not.toBe(false);
});

test('modification non enregistrée : confirmation avant de quitter, vue de la Collection retrouvée au retour', async ({ page }) => {
  await page.goto('/gestion/collection');
  await page.getByPlaceholder('Nom, marque, pays…').fill('glen d');
  await page.getByRole('button', { name: /Glen d’Or 18 ans/ }).first().click();
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  const editor = page.locator('.editor-backdrop');
  await expect(editor).toBeVisible();

  // Sans changement : fermeture directe.
  await editor.getByRole('button', { name: 'Annuler' }).click();
  await expect(editor).toHaveCount(0);

  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  await editor.getByLabel('Nom *').fill('Glen d’Or 18 ans (essai non enregistré)');
  await editor.getByRole('button', { name: 'Annuler' }).click();
  const leave = editor.getByTestId('quitter-sans-enregistrer');
  await expect(leave).toBeVisible();
  await leave.getByRole('button', { name: 'Continuer la saisie' }).click();
  await expect(leave).toHaveCount(0);
  await expect(editor.getByLabel('Nom *')).toHaveValue('Glen d’Or 18 ans (essai non enregistré)');
  await editor.getByRole('button', { name: 'Fermer' }).click();
  await editor.getByTestId('quitter-sans-enregistrer').getByRole('button', { name: 'Quitter sans enregistrer' }).click();
  await expect(editor).toHaveCount(0);
  await expect(page.getByRole('heading', { name: 'Glen d’Or 18 ans', level: 2 })).toBeVisible();
  await page.keyboard.press('Escape');

  // Retour depuis l'accueil sans recharger : la recherche est conservée, en mémoire seulement.
  await page.getByRole('link', { name: 'L’Entre-Temps — Accueil' }).click();
  await expect(page.getByRole('navigation', { name: 'Accès principaux' })).toBeVisible();
  await page.getByRole('navigation', { name: 'Accès principaux' }).getByRole('link', { name: /Collection/ }).click();
  await expect(page.getByPlaceholder('Nom, marque, pays…')).toHaveValue('glen d');
  expect(await page.evaluate(() => JSON.stringify(sessionStorage))).not.toContain('glen');
  // Après un rechargement (ou une déconnexion), la recherche libre a disparu.
  await page.reload();
  await expect(page.getByPlaceholder('Nom, marque, pays…')).toHaveValue('');
});
