import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 8c : statistiques visuelles en quatre onglets, chiffres et barres cliquables, sans contrôle qualité. */
test.use({ storageState: ADMIN_STATE });

test('statistiques : quatre onglets, chiffres cliquables vers les fiches, aucune liste de fiches à compléter', async ({ page }) => {
  // Lot 8a : accès par la tuile de l'accueil (le lien en tête de la Collection est retiré).
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: /^Statistiques/ }).click();
  await expect(page.getByRole('heading', { name: 'Statistiques', level: 1 })).toBeVisible();
  const tabs = page.getByRole('tablist', { name: 'Rubriques des statistiques' }).getByRole('tab');
  await expect(tabs).toHaveText(['Ma collection', 'Mes goûts', 'Achats', 'Invités']);
  await expect(page.getByRole('heading', { name: 'Fiches à compléter' })).toHaveCount(0);
  await expect(page.getByText(/simulation/i)).toHaveCount(0);

  // Vue d'ensemble d'abord : quatre chiffres clés, visibles sans défiler, puis la composition.
  await expect(page.getByTestId('stats-ensemble').locator('.stats-tile')).toHaveCount(4);
  await expect(page.getByTestId('stats-ensemble')).toBeInViewport({ ratio: 0.9 });
  await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Composition', 'Évolution', 'Détails']);

  // Collection : une tuile ouvre la liste des références, puis une fiche.
  await page.getByRole('button', { name: /Disponibles/ }).first().click();
  const selection = page.getByTestId('stats-selection');
  await expect(selection).toBeVisible();
  const first = selection.getByRole('link').first();
  const name = (await first.innerText()).trim();
  await first.click();
  await expect(page.getByRole('dialog')).toContainText(name);

  await page.goto('/gestion/statistiques');
  await expect(page.getByRole('figure', { name: 'Par catégorie (disponibles)' })).toBeVisible();
  await page.getByRole('figure', { name: 'Par catégorie (disponibles)' }).getByRole('button').first().click();
  await expect(page.getByTestId('stats-selection')).toBeVisible();

  await page.getByRole('tab', { name: 'Mes goûts' }).click();
  await expect(page.getByRole('tab', { name: 'Mes goûts' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.getByText('Moyenne /100')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Vue couple' })).toHaveCount(0);
  await expect(page.getByTestId('stats-radar')).toContainText(/Intensité moyenne|Pas encore assez de données/);

  await page.getByRole('tab', { name: 'Achats' }).click();
  await expect(page.getByText('et non une valeur de marché actuelle', { exact: false })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Historique des achats' })).toBeVisible();

  await page.getByRole('tab', { name: 'Invités' }).click();
  await expect(page.getByText('Dégustations d’invités')).toBeVisible();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('statistiques chargées (réponse fictive) : anneau, radar, évolution, montants sur une seule ligne (décision 0072)', async ({ page }) => {
  const ids = Array.from({ length: 14 }, (_, i) => `00000000-0000-7000-8000-0000000000${String(i + 10)}`);
  const today = new Date();
  const ym = (back: number) => new Date(Date.UTC(today.getFullYear(), today.getMonth() - back, 15)).toISOString().slice(0, 7);
  await page.route('**/gestion/api/statistiques*', async (r) => {
    const s = await (await r.fetch()).json();
    s.bottles = Object.fromEntries(ids.map((id, i) => [id, { name: `Référence fictive au nom assez long ${i + 1}`, active: true, onCard: true, thumb: null }]));
    s.overview = { mean: 84.5, scored: 9, rated: { count: 9, ids: ids.slice(0, 9) }, favorites: { count: 3, ids: ids.slice(0, 3) } };
    const cats = [['Whisky', 4], ['Rhum', 3], ['Gin', 2], ['Cognac et armagnac', 2], ['Tequila et mezcal', 1], ['Calvados', 1], ['Vermouths et apéritifs', 1]] as const;
    let at = 0;
    s.collection.byCategory = cats.map(([label, count]) => ({ label, count, ids: ids.slice(at, (at += count)) }));
    s.collection.byYear = [{ label: '2022', count: 2, ids: ids.slice(0, 2) }, { label: '2025', count: 5, ids: ids.slice(2, 7) }, { label: 'Non renseigné', count: 7, ids: ids.slice(7), unknown: true }];
    s.tastes.radar = { min: 3, missing: 1, axes: [['fruite', 'Fruité', 3.4], ['boise', 'Boisé', 4], ['epices', 'Épices', 2.7], ['fume', 'Fumé', 0.7], ['douceur', 'Douceur perçue', 3.1]].map(([key, label, value]) => ({ key, label, value, count: 4 })) };
    s.tastes.topRated = ids.slice(0, 5).map((id, i) => ({ id, name: s.bottles[id].name, value: 95 - i, host: null }));
    const m = (back: number, count: number, totalChf: number | null, unpriced = 0) => ({ month: ym(back), count, totalChf, unpriced, ids: ids.slice(0, count) });
    s.purchases = { ...s.purchases, activeTotalChf: 123456.5, meanPriceChf: 1234.5, activePricedBottles: 12, byMonth: [m(0, 2, 12345.5), m(2, 1, null, 1), m(5, 1, 89.9)], byYear: [{ year: 2026, count: 4, totalChf: 12435.4, unpriced: 1, ids: ids.slice(0, 4) }],
      history: ids.slice(0, 4).map((id, i) => ({ bottle: { id, name: s.bottles[id].name, active: true }, acquiredOn: '2026-05-01', priceChf: i === 3 ? null : 12345.5, supplier: 'Caviste fictif au nom long' })) };
    s.guests.comparison = [{ id: ids[0], name: s.bottles[ids[0]].name, guestMean: 4.3, guestCount: 3, hostScore: 88 }];
    await r.fulfill({ json: s });
  });
  const shot = (n: string) => page.screenshot({ path: `storage/e2e-results/stats-${n}-${test.info().project.name}.png`, fullPage: true });
  const fits = async () => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
  /** Chaque montant tient sur une ligne et dans son cadre. */
  const amounts = async () => {
    const bad = await page.locator('.amount').evaluateAll((els) =>
      els.filter((e) => {
        const range = document.createRange();
        range.selectNodeContents(e);
        const lines = new Set([...range.getClientRects()].map((b) => Math.round(b.top)));
        const box = e.closest('.stats-tile, li')!.getBoundingClientRect();
        return lines.size > 1 || range.getBoundingClientRect().right > box.right + 1;
      }).map((e) => e.textContent),
    );
    expect(bad).toEqual([]);
  };

  await page.goto('/gestion/statistiques');
  const ring = page.getByRole('figure', { name: 'Par catégorie (disponibles)' });
  await expect(ring.getByRole('button')).toHaveCount(6);
  await expect(ring).toContainText('Calvados 1, Vermouths et apéritifs 1');
  await ring.getByRole('button', { name: /^Autres/ }).click();
  await expect(page.getByTestId('stats-selection').getByRole('listitem')).toHaveCount(2);
  // Une année sans entrée est un vrai zéro ; les références sans date restent à part.
  await expect(page.getByRole('button', { name: '2023 : aucune entrée' })).toBeVisible();
  await expect(page.getByRole('button', { name: '7 références sans achat daté' })).toBeVisible();
  await fits();
  await shot('collection');

  await page.getByRole('tab', { name: 'Mes goûts' }).click();
  await expect(page.getByRole('img', { name: /Mon radar de goûts : .*Boisé 4 sur 5/ })).toBeVisible();
  await expect(page.getByTestId('stats-radar')).toContainText('1 axe(s) encore trop peu décrit(s)');
  await fits();
  await shot('gouts');

  await page.getByRole('tab', { name: 'Achats' }).click();
  const evolution = page.getByRole('figure', { name: 'Évolution des achats' });
  await expect(evolution.getByRole('list', { name: 'Achats par mois' }).getByRole('listitem')).toHaveCount(12);
  await expect(evolution.getByRole('button', { name: /1 achat, prix inconnu/ })).toBeVisible();
  await evolution.getByRole('button', { name: /89\.90/ }).click();
  await expect(page.getByTestId('stats-lecture')).toContainText('1 achat, 89.90 CHF');
  await evolution.getByText('Tous les mois avec achat').click();
  await amounts();
  await fits();
  await shot('achats');
  const size = page.viewportSize()!;
  await page.setViewportSize({ width: 320, height: size.height });
  await amounts();
  await fits();
  await page.setViewportSize(size);
  await evolution.getByRole('button', { name: 'Par année' }).click();
  await expect(evolution.getByRole('button', { name: /^2026 : 4 achats/ })).toBeVisible();

  await page.getByRole('tab', { name: 'Invités' }).click();
  await expect(page.getByText('Deux échelles différentes', { exact: false })).toBeVisible();
  await fits();
  await shot('invites');
});

test('statistiques : quatre libellés entiers à toutes les largeurs, goûts limités à un type', async ({ page }) => {
  await page.goto('/gestion/statistiques?onglet=gouts');
  const tabs = page.getByRole('tab');
  const whole = async () => {
    const boxes = await tabs.evaluateAll((els) => els.map((e) => ({ h: e.getBoundingClientRect().height, left: e.getBoundingClientRect().left, right: e.getBoundingClientRect().right, cut: e.scrollWidth > e.clientWidth + 1 })));
    const width = page.viewportSize()!.width;
    for (const b of boxes) {
      expect(b.cut).toBe(false);
      expect(b.h).toBeGreaterThanOrEqual(44);
      expect(b.left).toBeGreaterThanOrEqual(0);
      expect(b.right).toBeLessThanOrEqual(width);
    }
    expect(await page.locator('.stats-tabs').evaluate((e) => e.scrollWidth - e.clientWidth)).toBeLessThanOrEqual(1);
  };
  const size = page.viewportSize()!;
  for (const width of [320, 360, 390, 412]) {
    await page.setViewportSize({ width, height: size.height });
    await whole();
  }
  // Police agrandie : les onglets passent sur deux lignes au lieu d'être coupés.
  await page.setViewportSize({ width: 320, height: size.height });
  await page.evaluate(() => {
    document.documentElement.style.fontSize = '150%';
  });
  await whole();
  await page.setViewportSize(size);
  await page.reload();

  await expect(page.getByRole('figure', { name: 'Catégories préférées (note moyenne)' })).toBeVisible();
  const pick = page.getByRole('combobox', { name: 'Type de spiritueux' });
  await pick.selectOption({ label: 'Whisky' });
  await expect(page.getByRole('figure', { name: 'Catégories préférées (note moyenne)' })).toHaveCount(0);
  await expect(page.getByTestId('stats-radar')).toBeVisible();
  // Le type choisi est retrouvé au retour d'une fiche.
  await page.getByRole('heading', { name: 'Les mieux notées' }).locator('..').getByRole('link').first().click();
  await expect(page.getByRole('dialog').first()).toBeVisible();
  await page.getByRole('button', { name: 'Fermer la fiche' }).click();
  await expect(pick).toHaveValue('whisky');
});
