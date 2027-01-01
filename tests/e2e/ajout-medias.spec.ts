import { expect, test, type Page } from '@playwright/test';
import { addPhotoThenEdit, ADMIN_STATE, editorAction } from './support';

/** Mandat ergonomie du 27.12 : ajout unitaire ou en série, brouillon, histoire visible, cadrage, fiabilité. */
test.use({ storageState: ADMIN_STATE });

async function createBottle(page: Page, name: string): Promise<string> {
  await page.goto('/gestion/collection');
  return page.evaluate(async (n) => {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
    const r = await fetch('/gestion/api/collection/bottles', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ category: 'rhum', name: n }),
    });
    return ((await r.json()) as { bottle: { id: string } }).bottle.id;
  }, name);
}

test('ajout en série : catégorie gardée, compteur, puis brouillon gardé hors carte en quittant', async ({ page }) => {
  const stamp = Date.now();
  await page.goto('/gestion/collection?ajouter=1');
  const editor = page.locator('.editor-backdrop');
  // L'histoire se saisit dans sa rubrique, repliée au départ (décision 0097).
  await editor.locator('summary', { hasText: 'Description et histoire' }).click();
  await expect(editor.getByTestId('editeur-histoire').getByLabel('Texte')).toBeVisible();
  await expect(editor.getByRole('button', { name: 'Une bouteille' })).toHaveAttribute('aria-pressed', 'true');
  await editor.getByRole('button', { name: 'En série' }).click();
  await expect(editor.getByTestId('serie-compteur')).toContainText('catégorie est gardée');

  await editor.getByLabel('Catégorie *').selectOption({ label: 'Rhum' });
  await editor.getByLabel('Nom *').fill(`Série e2e A ${stamp}`);
  // Hors carte : les autres scénarios comptent les fiches visibles des invités.
  await editor.getByLabel(/Visible sur la carte/).uncheck();
  await editor.getByRole('button', { name: 'Enregistrer et ajouter la suivante' }).click();
  await expect(editor.getByTestId('serie-compteur')).toContainText('1 ajoutée dans cette série');
  await expect(editor.getByLabel('Nom *')).toHaveValue('');
  await expect(editor.getByLabel('Catégorie *').locator('option:checked')).toHaveText('Rhum');

  // Saisie interrompue : « Garder en brouillon » l'enregistre hors carte, retrouvable dans la Collection.
  // Même nom que la précédente : le doublon est confirmé sans perdre le mode brouillon (revue 1/2 de la PR 70).
  await editor.getByLabel('Nom *').fill(`Série e2e A ${stamp}`);
  await expect(editor.getByLabel(/Visible sur la carte/)).toBeChecked();
  await editorAction(editor, 'Annuler');
  const leave = editor.getByTestId('quitter-sans-enregistrer');
  await expect(leave).toContainText('Garder en brouillon');
  await leave.getByRole('button', { name: 'Garder en brouillon' }).click();
  await editor.getByTestId('duplicates').getByRole('button', { name: 'Garder quand même en brouillon' }).click();
  await expect(editor).toHaveCount(0);
  await page.getByPlaceholder('Nom, marque, pays…').fill(`Série e2e A ${stamp}`);
  const rows = page.locator('.admin-row').filter({ hasText: `Série e2e A ${stamp}` });
  await expect(rows).toHaveCount(2);
  await expect(rows.filter({ hasText: 'Non publiée' })).toHaveCount(2);
});

test('cadrage corrigé sans toucher à l’original, fiabilité de l’identité et points à corriger', async ({ page }) => {
  const id = await createBottle(page, `Cadrage e2e ${Date.now()}`);
  await addPhotoThenEdit(page, id);
  const panel = page.locator('.editor-backdrop');
  await expect(panel.getByRole('button', { name: 'Corriger le cadrage' })).toBeVisible();
  const before = await panel.locator('.photo-pair img').first().getAttribute('src');
  const original = await panel.getByRole('link', { name: 'Ouvrir l’original privé' }).getAttribute('href');

  await panel.getByRole('button', { name: 'Corriger le cadrage' }).click();
  const framing = panel.getByTestId('cadrage');
  await framing.getByRole('button', { name: '↻ Tourner à droite' }).click();
  await framing.getByLabel(/Marge en haut/).fill('20');
  await expect(framing.getByText('Marge en haut : 20 %')).toBeVisible();
  await framing.getByRole('button', { name: 'Appliquer le cadrage' }).click();
  await expect(framing).toHaveCount(0);
  await expect(panel.locator('.photo-pair img').first()).not.toHaveAttribute('src', before ?? '');
  // L'original privé est le même fichier.
  await expect(panel.getByRole('link', { name: 'Ouvrir l’original privé' })).toHaveAttribute('href', original ?? '');

  await panel.getByRole('button', { name: 'Fermer' }).click();
  // Contrôle qualité : statut par champ et correction d'un geste.
  const quality = page.getByRole('dialog').getByTestId('fiche-quality');
  await quality.getByTestId('fiabilite-identite').locator('summary').click();
  await expect(quality.getByTestId('fiabilite-identite')).toContainText('nom : Estimé');
  await expect(quality.getByTestId('fiabilite-identite')).toContainText('pays : Inconnu');
  await quality.getByRole('button', { name: 'Corriger' }).first().click();
  await expect(page.locator('.editor-backdrop')).toBeVisible();
});
