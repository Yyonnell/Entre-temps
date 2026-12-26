import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/**
 * Décision 0029 : détourage automatique local. Le modèle libre (u2netp) tourne dans le navigateur ;
 * seul un masque part vers l'application, qui compose le visuel depuis l'original. Aucun appel externe.
 */
// Pas de trace Playwright ici : elle garderait la réponse réseau du modèle (poids) dans le rapport
// publié par la CI en cas d'échec. Les captures d'écran restent.
test.use({ storageState: ADMIN_STATE, trace: 'off' });
test.skip(({ isMobile }) => isMobile, 'Calcul du modèle vérifié sur ordinateur (le téléphone est vérifié en recette TEST)');

test('détourer automatiquement une photo fictive, puis valider le visuel', async ({ page, baseURL }) => {
  test.setTimeout(120_000);
  // Aucun appel hors de l'application : ni service de détourage, ni IA, ni téléchargement tiers du modèle.
  const outside: string[] = [];
  page.on('request', (r) => {
    if (/^https?:/.test(r.url()) && new URL(r.url()).host !== new URL(baseURL ?? '').host) outside.push(r.url());
  });
  await page.goto('/gestion/collection');
  const id = await page.evaluate(async () => {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
    const r = await fetch('/gestion/api/collection/bottles', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ category: 'rhum', name: `Détourage e2e ${Date.now()}` }),
    });
    return ((await r.json()) as { bottle: { id: string } }).bottle.id;
  });
  await page.goto(`/gestion/collection?fiche=${id}`);
  const panel = page.getByTestId('private-panel');
  await panel.getByText('Ajouter une photo').locator('input[type=file]').setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await expect(panel.getByRole('button', { name: 'Détourer automatiquement' })).toBeVisible();

  await panel.getByRole('button', { name: 'Détourer automatiquement' }).click();
  const review = panel.getByAltText('Détourage automatique à valider');
  await expect(review).toBeVisible({ timeout: 90_000 });
  await panel.getByRole('button', { name: 'Utiliser ce détourage' }).click();
  await expect(review).toHaveCount(0);

  // Le visuel publiable a maintenant un fond réellement transparent (coin), et la bouteille est opaque (centre).
  const alpha = await panel.locator('.photo-pair img').first().evaluate(async (img: HTMLImageElement) => {
    await img.decode();
    const c = document.createElement('canvas');
    c.width = img.naturalWidth;
    c.height = img.naturalHeight;
    const ctx = c.getContext('2d')!;
    ctx.drawImage(img, 0, 0);
    return [ctx.getImageData(2, 2, 1, 1).data[3], ctx.getImageData(c.width >> 1, c.height >> 1, 1, 1).data[3]];
  });
  expect(alpha[0]).toBe(0);
  expect(alpha[1]).toBe(255);
  expect(outside).toEqual([]);
});
