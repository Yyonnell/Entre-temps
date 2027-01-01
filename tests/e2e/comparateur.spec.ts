import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

/** Mission 1b-C : comparateur de 2 à 4 références (R11). */

async function openCard(page: Page) {
  await page.goto(artisan('card:link', 'E2E comparateur').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
}

function setStatus(name: string, status: 'available' | 'finished') {
  artisan('tinker', `--execute=App\\Models\\Bottle::where('name', '${name}')->update(['status' => '${status}']);`);
}

const stored = (page: Page) => page.evaluate(() => sessionStorage.getItem('et.carte.comparaison'));

/** Entrée « Comparer » de la barre des rubriques. */
const startCompare = (page: Page) => page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'Comparer' }).click();

async function select(page: Page, names: string[]) {
  await startCompare(page);
  for (const name of names) await card(page, name).click();
  return page.getByRole('region', { name: 'Sélection à comparer' });
}

const card = (page: Page, name: string) => page.locator('article.bottle').filter({ hasText: name }).getByRole('button');

async function shot(page: Page, name: string) {
  await page.waitForFunction(() => [...document.images].every((i) => i.complete || i.loading === 'lazy'));
  await page.screenshot({ path: `storage/e2e-results/${name}-${test.info().project.name}.png` });
}

test('sélection sur la carte, 2 à 4 références, différences seulement, retour sans perte (R11)', async ({ page }) => {
  await openCard(page);
  await startCompare(page);
  const tray = page.getByRole('region', { name: 'Sélection à comparer' });
  await expect(tray.getByRole('button', { name: 'Comparer (0)' })).toBeDisabled();

  await card(page, 'Glen d’Or').click();
  await card(page, 'Kumo Harmony').click();
  await expect(tray).toContainText('Glen d’Or 18 ans');
  await expect(page.locator('article.bottle.selected .compare-check')).toHaveText(['1', '2']);
  await card(page, 'Port Royal').click();
  await card(page, 'Sylve Botanique').click();
  // Cinquième : refusée, avec explication.
  await card(page, 'Casa Azur').click();
  await expect(page.getByRole('status').filter({ hasText: '4 références au plus' })).toBeVisible();
  await tray.getByRole('button', { name: 'Retirer Sylve Botanique' }).click();
  await shot(page, 'comparateur-selection');

  await tray.getByRole('button', { name: 'Comparer (3)' }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 3 références/ });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByRole('heading', { name: 'En un coup d’œil' })).toBeVisible();
  await expect(dialog.getByRole('heading', { name: 'Profil gustatif' })).toBeVisible();
  await shot(page, 'comparateur');

  // Intensités estimées signalées comme sur la fiche.
  await expect(dialog.locator('.compare-meter .star').first()).toBeVisible();
  await expect(dialog).toContainText('Estimation non confirmée par une source.');

  // Différences seulement : moins de lignes, jamais plus.
  const lines = dialog.locator('.compare-line');
  const all = await lines.count();
  await dialog.getByLabel('Différences seulement').check();
  expect(await lines.count()).toBeLessThan(all);
  await expect(lines.filter({ has: page.getByRole('heading', { name: 'Nez' }) })).toHaveCount(1);

  // Remplacer depuis le comparateur.
  await dialog.getByRole('button', { name: 'Remplacer Port Royal Réserve' }).click();
  await page.getByRole('dialog').getByRole('button', { name: /Maison d’Ambre XO/ }).click();
  await expect(page.getByRole('dialog', { name: /Comparaison · 3 références/ })).toContainText('Maison d’Ambre XO');

  // Fiche depuis la comparaison, puis retour sans perte.
  await page.getByRole('button', { name: 'Voir la fiche de Kumo Harmony' }).click();
  await expect(page.getByRole('heading', { name: 'Kumo Harmony', level: 2 })).toBeVisible();
  await page.getByRole('button', { name: '‹ Retour à la comparaison' }).click();
  await expect(page.getByRole('dialog', { name: /Comparaison · 3 références/ })).toContainText('Maison d’Ambre XO');

  // Retour à la carte : la sélection est conservée.
  await page.getByRole('button', { name: 'Retour à la carte' }).click();
  await expect(tray.getByRole('button', { name: 'Comparer (3)' })).toBeEnabled();

  // Sans défilement horizontal de la page sur téléphone.
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('depuis une fiche : choisir une seconde référence puis revenir à la fiche', async ({ page }) => {
  await openCard(page);
  await card(page, 'Canne des Îles').click();
  await page.getByRole('button', { name: 'Comparer', exact: true }).click();
  const picker = page.getByRole('dialog', { name: 'Choisir une référence à comparer' });
  await expect(picker).toContainText('Comparer avec : Canne des Îles');
  await picker.getByRole('searchbox').fill('sierra');
  await picker.getByRole('button', { name: /Sierra de Niebla/ }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 2 références/ });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('button', { name: 'Retirer Sierra de Niebla' }).click();
  await expect(page.getByRole('dialog', { name: 'Choisir une référence à comparer' })).toBeVisible();
  await page.getByRole('button', { name: 'Retour à la fiche' }).click();
  await expect(page.getByRole('heading', { name: 'Canne des Îles', level: 2 })).toBeVisible();
});

test('depuis la collection de Lionel : comparer deux références sélectionnées', async ({ browser, baseURL, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  await page.goto('/gestion/collection');
  await page.getByLabel('Sélectionner Glen d’Or 18 ans').check();
  await page.getByLabel('Sélectionner Kumo Harmony').check();
  await page.getByRole('region', { name: 'Actions groupées' }).getByRole('button', { name: 'Comparer' }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 2 références/ });
  await expect(dialog).toContainText('Glen d’Or 18 ans');
  await dialog.getByRole('button', { name: 'Retour à mes bouteilles' }).click();
  await expect(dialog).toBeHidden();
  await context.close();
});

test('accès révoqué pendant une comparaison : sélection, comparaison et fiche entièrement réinitialisées', async ({ page }) => {
  await openCard(page);
  const tray = await select(page, ['Glen d’Or', 'Kumo Harmony']);
  await tray.getByRole('button', { name: 'Comparer (2)' }).click();
  await expect(page.getByRole('dialog', { name: /Comparaison · 2 références/ })).toBeVisible();
  expect(await stored(page)).not.toBeNull();

  await page.context().clearCookies();
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(page.getByRole('heading', { name: 'Accès expiré' })).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByRole('region', { name: 'Sélection à comparer' })).toHaveCount(0);
  expect(await stored(page)).toBeNull();
});

test('référence retirée de la carte : purgée de la sélection gardée', async ({ page }) => {
  await openCard(page);
  const tray = await select(page, ['Glen d’Or', 'Kumo Harmony', 'Sylve Botanique']);
  await expect(tray.getByRole('button', { name: 'Comparer (3)' })).toBeEnabled();
  setStatus('Sylve Botanique', 'finished');
  try {
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(tray.getByRole('button', { name: 'Comparer (2)' })).toBeEnabled();
    await expect(tray).not.toContainText('Sylve Botanique');
    expect(JSON.parse((await stored(page)) ?? '[]')).toHaveLength(2);
  } finally {
    setStatus('Sylve Botanique', 'available');
  }
});

test('cinquième référence depuis une fiche : jamais de remplacement silencieux', async ({ page }) => {
  await openCard(page);
  await select(page, ['Glen d’Or', 'Kumo Harmony', 'Port Royal', 'Sylve Botanique']);
  await page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'La carte' }).click();
  await card(page, 'Canne des Îles').click();
  await page.getByRole('button', { name: 'Comparer', exact: true }).click();

  const dialog = page.getByRole('dialog', { name: /Comparaison · 4 références/ });
  await expect(dialog.getByRole('alert')).toContainText('Laquelle remplacer par Canne des Îles');
  for (const name of ['Glen d’Or 18 ans', 'Kumo Harmony', 'Port Royal Réserve', 'Sylve Botanique']) {
    await expect(dialog.getByRole('button', { name: `Voir la fiche de ${name}` })).toBeVisible();
  }
  // Refus : rien ne change.
  await dialog.getByRole('button', { name: 'Garder la comparaison actuelle' }).click();
  await expect(dialog.getByRole('alert')).toHaveCount(0);
  await expect(dialog.getByRole('button', { name: 'Voir la fiche de Kumo Harmony' })).toBeVisible();

  // Choix explicite de la référence remplacée.
  await page.getByRole('button', { name: 'Retour à la fiche' }).click();
  await page.getByRole('button', { name: 'Comparer', exact: true }).click();
  await dialog.getByRole('alert').getByRole('button', { name: 'Remplacer Kumo Harmony' }).click();
  await expect(dialog.getByRole('button', { name: 'Voir la fiche de Canne des Îles' })).toBeVisible();
  await expect(dialog.getByRole('button', { name: 'Voir la fiche de Kumo Harmony' })).toHaveCount(0);
  await expect(dialog.getByRole('button', { name: 'Voir la fiche de Glen d’Or 18 ans' })).toBeVisible();
});

test('collection : la comparaison survit à la fiche et toutes les références portent les données de gestion', async ({ browser, baseURL, isMobile }) => {
  test.skip(isMobile, 'Parcours admin vérifié sur ordinateur');
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  await page.goto('/gestion/collection');
  await page.getByLabel('Sélectionner Glen d’Or 18 ans').check();
  await page.getByLabel('Sélectionner Kumo Harmony').check();
  await page.getByRole('region', { name: 'Actions groupées' }).getByRole('button', { name: 'Comparer' }).click();
  const dialog = page.getByRole('dialog', { name: /Comparaison · 2 références/ });

  // Référence ajoutée depuis la réserve : relue par la gestion (note de Lionel présente).
  await dialog.getByRole('button', { name: '＋ Ajouter une référence' }).click();
  await page.getByRole('dialog').getByRole('searchbox').fill('port royal');
  await page.getByRole('dialog').getByRole('button', { name: /Port Royal Réserve/ }).click();
  const three = page.getByRole('dialog', { name: /Comparaison · 3 références/ });
  const note = three.locator('.compare-line').filter({ has: page.getByRole('heading', { name: 'Note de ton hôte' }) });
  await expect(note.locator('.compare-row > div')).toHaveText([/^\d+\/100$/, /^\d+\/100$/, '93/100']);

  // Fiche depuis la comparaison, puis retour sans perte.
  await three.getByRole('button', { name: 'Voir la fiche de Kumo Harmony' }).click();
  await expect(page.getByRole('heading', { name: 'Kumo Harmony', level: 2 })).toBeVisible();
  await page.getByRole('button', { name: '‹ Retour à la comparaison' }).click();
  await expect(three).toContainText('Port Royal Réserve');
  await expect(three).toContainText('Glen d’Or 18 ans');
  await context.close();
});

for (const width of [320, 360]) {
  test(`quatre références sur un écran de ${width} px : aucun débordement, textes et échelles lisibles (recette 22.12)`, async ({ page, isMobile }) => {
    test.skip(!isMobile, 'Contrôle smartphone');
    const long = 'Glen d’Or Réserve exceptionnelle Single Cask Édition du fondateur';
    // Nom très long injecté dans la seule réponse de ce test : la base partagée n'est pas modifiée.
    await page.route('**/api/card/bottles', async (route) => {
      const response = await route.fetch();
      const body = (await response.json()) as { bottles: { name: string }[] };
      for (const b of body.bottles) if (b.name === 'Glen d’Or 18 ans') b.name = long;
      await route.fulfill({ response, json: body });
    });
    await page.setViewportSize({ width, height: 740 });
    await openCard(page);
    const tray = await select(page, [long, 'Kumo Harmony', 'Port Royal', 'Sylve Botanique']);
    await tray.getByRole('button', { name: 'Comparer (4)' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Comparaison · 4 références');

    const issues = await dialog.evaluate((d) => {
      const scroll = d.querySelector<HTMLElement>('.compare-scroll')!;
      const found: string[] = [];
      if (scroll.scrollWidth > scroll.clientWidth + 1) found.push(`défilement horizontal ${scroll.scrollWidth}/${scroll.clientWidth}`);
      if (document.documentElement.scrollWidth > window.innerWidth) found.push('page plus large que l’écran');
      for (const card of d.querySelectorAll<HTMLElement>('.compare-card')) {
        const box = card.getBoundingClientRect();
        for (const el of card.querySelectorAll<HTMLElement>('button, strong')) {
          const r = el.getBoundingClientRect();
          if (r.left < box.left - 1 || r.right > box.right + 1) found.push(`débordement : ${el.textContent?.trim()}`);
          if (el.scrollWidth > el.clientWidth + 1) found.push(`texte coupé : ${el.textContent?.trim()}`);
        }
      }
      for (const cell of d.querySelectorAll<HTMLElement>('.compare-row > div')) {
        if (cell.scrollWidth > cell.clientWidth + 1) found.push(`cellule tronquée : ${cell.textContent?.slice(0, 30)}`);
      }
      const segments = [...d.querySelectorAll<HTMLElement>('.compare-meter .scale > span')].map((s) => s.getBoundingClientRect().width);
      if (segments.length === 0 || Math.min(...segments) < 6) found.push(`échelles trop fines (${Math.min(...segments)} px)`);
      const fonts = [...d.querySelectorAll<HTMLElement>('.compare-row > div, .chip-action, .compare-open strong')].map((e) => parseFloat(getComputedStyle(e).fontSize));
      if (Math.min(...fonts) < 11) found.push(`texte trop petit (${Math.min(...fonts)} px)`);
      for (const b of d.querySelectorAll<HTMLElement>('.chip-action')) {
        const h = b.getBoundingClientRect().height;
        if (h < 30) found.push('boutons trop petits');
        const range = document.createRange();
        range.selectNodeContents(b);
        if (range.getClientRects().length > 1 || b.scrollWidth > b.clientWidth + 1) found.push(`libellé coupé : ${b.textContent}`);
      }
      // Fidélité des couleurs : aucune photo fusionnée avec le halo ni filtrée.
      for (const img of d.querySelectorAll<HTMLImageElement>('.compare-photo img')) {
        const cs = getComputedStyle(img);
        // Seule une ombre portée (hors de la bouteille) est admise ; jamais de fondu sur un visuel détouré.
        if (cs.mixBlendMode !== 'normal' || !(cs.filter === 'none' || /^drop-shadow\(/.test(cs.filter))) found.push('photo altérée par un effet');
        if (img.parentElement?.classList.contains('cutout') && cs.maskImage !== 'none' && cs.webkitMaskImage !== 'none') found.push('fondu sur un visuel détouré');
      }
      return found;
    });
    expect(issues).toEqual([]);
    await expect(dialog.locator('.compare-open strong', { hasText: long })).toBeVisible();
    await page.screenshot({ path: `storage/e2e-results/comparer-4-${width}px-${test.info().project.name}.png` });
  });
}
