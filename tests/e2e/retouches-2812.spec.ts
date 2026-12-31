import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, editorAction, openAddBottle } from './support';

/** Mandat de retouches du 28.12 : titres sans coupure, barre de saisie compacte, QR du bar en grand. */
test.use({ storageState: ADMIN_STATE });

/** Mots coupés d'un titre : un mot sans trait d'union doit tenir sur une seule ligne. */
async function brokenWords(page: Page, selector: string): Promise<string[]> {
  return page.locator(selector).evaluateAll((els) =>
    els.flatMap((el) => {
      const out: string[] = [];
      const walk = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
      for (let n = walk.nextNode(); n; n = walk.nextNode()) {
        const text = n.textContent ?? '';
        for (const m of text.matchAll(/[^\s-]+/g)) {
          const r = document.createRange();
          r.setStart(n, m.index);
          r.setEnd(n, m.index + m[0].length);
          if (new Set([...r.getClientRects()].map((c) => Math.round(c.top))).size > 1) out.push(m[0]);
        }
      }
      return out;
    }),
  );
}

test('titres des bouteilles : jamais coupés au milieu d’un mot, mot très long sans débordement', async ({ page, isMobile }) => {
  if (isMobile) await page.setViewportSize({ width: 320, height: 640 });
  await page.goto('/gestion/collection');
  await page.getByTestId('collection-row').first().locator('.admin-row-open').click();
  const title = page.locator('#fiche-titre');
  for (const name of ['Casa Azur Reposado', 'Bruichladdich Bunnahabhain', 'Glenfarclas WHISKYMAKER']) {
    await title.evaluate((el, n) => {
      const width = (c: string) => (/[MW]/.test(c) ? 0.95 : /[mw]/.test(c) ? 0.85 : /[iljtfI]/.test(c) ? 0.38 : /[A-Z]/.test(c) ? 0.74 : 0.58);
      el.textContent = n;
      (el as HTMLElement).style.setProperty('--longest', String(Math.max(...n.split(' ').map((w) => [...w].reduce((s, c) => s + width(c), 0)))));
    }, name);
    expect(await brokenWords(page, '#fiche-titre'), name).toEqual([]);
  }
  await title.evaluate((el) => {
    el.textContent = 'X'.repeat(80);
    (el as HTMLElement).style.setProperty('--longest', '60');
  });
  expect(await page.locator('.fiche-scroll').evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
  await page.keyboard.press('Escape');
  // Liste : mots usuels entiers (les noms d'essai portent un horodatage à 13 chiffres, hors du cas usuel).
  expect((await brokenWords(page, '.bottle-name')).filter((w) => /^\D{1,12}$/.test(w))).toEqual([]);
});

test('saisie : une seule ligne d’actions, menu « … », action principale selon le mode, rien de masqué', async ({ page }) => {
  await openAddBottle(page);
  const editor = page.locator('.editor-backdrop');
  const bar = editor.getByTestId('editeur-actions');
  await expect(bar.getByRole('button')).toHaveText(['Enregistrer', '…']);
  await editor.getByRole('button', { name: 'En série' }).click();
  await expect(bar.getByRole('button')).toHaveText(['Enregistrer et ajouter la suivante', '…']);
  expect((await bar.boundingBox())!.height).toBeLessThanOrEqual(72);
  expect(await bar.evaluate((el) => getComputedStyle(el).backgroundColor)).toMatch(/^rgb\(/);

  // Menu : actions secondaires, fermé par Échap sans quitter la saisie.
  await bar.getByRole('button', { name: 'Autres actions' }).click();
  await expect(bar.getByRole('group').getByRole('button')).toHaveText(['Enregistrer et terminer', 'Garder en brouillon', 'Annuler']);
  await page.keyboard.press('Escape');
  await expect(bar.getByRole('group')).toHaveCount(0);

  // Dernier champ : au-dessus de la barre. La fermeture reste accessible en haut, même en bas du formulaire.
  await editor.locator('summary', { hasText: 'Classement et mots-clés' }).click();
  const last = editor.getByRole('button', { name: 'Ajouter une source' });
  await last.focus();
  await last.scrollIntoViewIfNeeded();
  await editor.evaluate((el) => el.scrollTo({ top: el.scrollHeight }));
  const [lastBox, barBox] = await Promise.all([last.boundingBox(), bar.boundingBox()]);
  expect(lastBox!.y + lastBox!.height).toBeLessThanOrEqual(barBox!.y);
  await expect(editor.getByRole('button', { name: 'Fermer' })).toBeInViewport();
  await page.screenshot({ path: `storage/e2e-results/saisie-barre-${test.info().project.name}.png` });
  await editorAction(editor, 'Annuler');
  await expect(editor).toHaveCount(0);
});

test('carte invités : QR du bar affiché en grand, sans adresse en clair', async ({ page }) => {
  const id = '00000000-0000-7000-8000-000000000001';
  // Liens fictifs simulés : aucun QR réel dans les captures des essais.
  await page.route('**/gestion/api/card-links', (r) =>
    r.fulfill({
      json: {
        links: [
          { id: '00000000-0000-7000-8000-000000000002', label: 'Message du bar', active: true, bar: false, createdAt: null, revokedAt: null, sessions: 0 },
          { id, label: 'QR du bar', active: true, bar: true, createdAt: null, revokedAt: null, sessions: 0 },
        ],
      },
    }),
  );
  await page.route('**/qr.svg', (r) =>
    r.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="480" height="480"><rect width="480" height="480" fill="#ccc"/></svg>' }),
  );
  await page.goto('/gestion/acces');
  const qr = page.getByTestId('qr-bar');
  await expect(qr.getByRole('heading', { name: 'QR du bar' })).toBeVisible();
  // Décision 0090 : en grand, d'un seul geste.
  await expect(qr.getByRole('img')).toHaveCount(0);
  await qr.getByRole('button', { name: 'Afficher le QR code' }).click();
  await expect(qr.getByRole('img')).toHaveAttribute('src', /card-links\/bar\/qr\.svg$/);
  expect((await qr.getByRole('img').boundingBox())!.width).toBeGreaterThanOrEqual(260);
  await expect(qr.getByRole('link', { name: 'Télécharger' })).toBeVisible();
  await expect(page.locator('main')).not.toContainText('/#');
  await page.getByRole('button', { name: 'Afficher le QR', exact: true }).click();
  await expect(qr.getByRole('heading', { name: 'Message du bar' })).toBeVisible();
});

test('carte invités : aucun QR affiché tant que celui du bar n’est pas désigné ; un autre demande la confirmation', async ({ page }) => {
  await page.route('**/gestion/api/card-links', (r) =>
    r.fulfill({ json: { links: [{ id: '00000000-0000-7000-8000-000000000002', label: 'Mon bar', active: true, bar: false, createdAt: null, revokedAt: null, sessions: 0 }] } }),
  );
  await page.route('**/qr.svg', (r) => r.fulfill({ status: 423, json: { message: 'Confirmation' } }));
  await page.goto('/gestion/acces');
  await expect(page.getByTestId('qr-bar-a-designer')).toBeVisible();
  await expect(page.getByTestId('qr-bar')).toHaveCount(0);
  await page.getByRole('button', { name: 'Afficher le QR', exact: true }).click();
  await expect(page.getByRole('dialog', { name: 'Confirmez votre identité' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('alert')).toContainText('rien n’a été fait');
  await expect(page.getByTestId('qr-bar')).toHaveCount(0);
});
