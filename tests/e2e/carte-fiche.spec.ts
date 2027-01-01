import { expect, test, type Page } from '@playwright/test';
import { artisan } from './support';

/** Mission 1b-A : carte (recherche, filtres, affichage) et fiche (R1, R2, R3, R5, R6, R13). */

async function openCard(page: Page, label: string) {
  await page.goto(artisan('card:link', label).replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
}

function setStatus(name: string, status: 'available' | 'finished') {
  artisan('tinker', `--execute=App\\Models\\Bottle::where('name', '${name}')->update(['status' => '${status}']);`);
}

/** Capture d'écran une fois les images (photos, pictogrammes) chargées. */
async function shot(page: Page, name: string) {
  await page.waitForFunction(() => [...document.images].every((i) => i.complete));
  await page.screenshot({ path: `storage/e2e-results/${name}-${test.info().project.name}.png` });
}

test('recherche locale : accents, fautes et négation (R2)', async ({ page }) => {
  await openCard(page, 'E2E recherche');
  const search = page.getByRole('searchbox');

  await search.fill('jamaique');
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await expect(page.locator('article.bottle')).toContainText('Port Royal');

  await search.fill('reposdao');
  await expect(page.locator('article.bottle')).toContainText('Casa Azur');

  // Tourbé ≠ fumé : le mezcal fumé n'est pas tourbé ; Kumo (légèrement tourbé) est exclu de « sans tourbe ».
  await search.fill('tourbé');
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await expect(page.locator('article.bottle')).toContainText('Kumo Harmony');
  await search.fill('whisky sans tourbe');
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await expect(page.locator('article.bottle')).toContainText('Glen d’Or');

  await search.fill('introuvable');
  await expect(page.getByText('Aucune référence ne correspond')).toBeVisible();
  await page.getByRole('button', { name: 'Tout afficher' }).click();
  await expect(page.locator('article.bottle')).toHaveCount(8);
});

test('catégories présentes, « Filtres » et affichage en liste mémorisé', async ({ page }) => {
  await openCard(page, 'E2E filtres');
  const options = await page.getByRole('combobox', { name: 'Type d’alcool' }).locator('option').allTextContents();
  expect(options).toEqual(['Tous les types d’alcool', 'Whisky', 'Rhum', 'Gin', 'Cognac', 'Tequila', 'Mezcal']);

  await page.getByRole('combobox', { name: 'Type d’alcool' }).selectOption('whisky');
  await expect(page.locator('article.bottle')).toHaveCount(2);
  await page.getByRole('button', { name: 'Filtres' }).click();
  await page.getByRole('button', { name: 'Japon', exact: true }).click();
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await expect(page.getByRole('button', { name: /Filtres\s*1/ })).toBeVisible();
  await page.getByRole('button', { name: 'Fermer les filtres' }).click();
  const japon = page.getByRole('button', { name: 'Retirer le critère Japon' });
  await expect(japon).toBeVisible();
  await shot(page, 'carte-affiner');

  // Recette 22.12 : un critère absent de la nouvelle catégorie ne reste pas actif en silence.
  await page.getByRole('combobox', { name: 'Type d’alcool' }).selectOption('gin');
  await expect(japon).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Filtres', exact: true })).toBeVisible();
  await page.getByRole('combobox', { name: 'Type d’alcool' }).selectOption('whisky');
  await expect(page.locator('article.bottle')).toHaveCount(2);

  await page.getByRole('button', { name: 'Filtres' }).click();
  await page.getByRole('button', { name: 'Japon', exact: true }).click();
  await page.getByRole('button', { name: 'Fermer les filtres' }).click();
  await expect(page.locator('article.bottle')).toHaveCount(1);
  await japon.click();
  await expect(page.locator('article.bottle')).toHaveCount(2);

  await page.getByRole('button', { name: /Liste/ }).click();
  await expect(page.locator('.card-list')).toBeVisible();
  await page.reload();
  await expect(page.locator('.card-list article.bottle')).toHaveCount(8);
  await shot(page, 'carte-liste');
  await page.getByRole('button', { name: /Galerie/ }).click();
});

test('fiche : ordre des sections, navigation sans boucle, retour sans perte (R5, R6)', async ({ page }) => {
  await openCard(page, 'E2E fiche');
  await page.getByRole('searchbox').fill('whisky');
  await expect(page.locator('article.bottle')).toHaveCount(2);
  await page.locator('article.bottle', { hasText: 'Glen d’Or' }).getByRole('button').click();

  const fiche = page.getByRole('dialog');
  await expect(fiche.getByRole('heading', { name: 'Glen d’Or 18 ans' })).toBeVisible();
  expect(page.url()).toContain('fiche=');
  await expect(fiche.locator('.fiche-count')).toHaveText('1 / 2');
  await expect(fiche.getByRole('button', { name: 'Fiche précédente' })).toBeDisabled();

  const order = await fiche.locator('[data-section]').evaluateAll((els) => els.map((e) => e.getAttribute('data-section')));
  expect(order).toEqual(['identite', 'signature', 'degustation', 'histoire', 'profil', 'details', 'sources', 'avis', 'carnet']);

  // Estimations signalées, absent affiché, avis externe distinct.
  await expect(fiche.locator('.estimated').first()).toBeVisible();
  await expect(fiche.getByRole('meter', { name: 'Fumé' })).toHaveAttribute('aria-valuetext', 'Absent');
  await expect(fiche.getByText('88 / 100')).toBeVisible();

  // Aucun bouton inactif ou factice : « Comparer » existe depuis 1b-C et fonctionne (comparateur.spec.ts) ;
  // le favori de Mon carnet (lot 3c) fonctionne aussi (carnet-degustations.spec.ts).
  await expect(fiche.getByRole('button', { name: 'Comparer', exact: true })).toBeEnabled();
  for (const name of ['Partager', 'M’aider à choisir']) {
    await expect(page.getByRole('button', { name })).toHaveCount(0);
  }
  await shot(page, 'fiche');

  // Clavier : suivante, puis plus rien après la dernière (pas de boucle).
  await page.keyboard.press('ArrowRight');
  await expect(fiche.getByRole('heading', { name: 'Kumo Harmony' })).toBeVisible();
  await expect(fiche.locator('.fiche-count')).toHaveText('2 / 2');
  await page.keyboard.press('ArrowRight');
  await expect(fiche.getByRole('heading', { name: 'Kumo Harmony' })).toBeVisible();

  // « Détails techniques » visibles d'emblée (mandat du 27.12), caractéristiques du type ; sources repliées à part.
  await expect(fiche.getByRole('heading', { name: 'Détails techniques' })).toBeVisible();
  await expect(fiche.getByText('Légèrement tourbé')).toBeVisible();
  const sources = fiche.locator('details[data-section="sources"]');
  if (await sources.count()) await expect(sources).not.toHaveAttribute('open', '');

  // Retour : la recherche est conservée et l'URL nettoyée.
  await page.keyboard.press('Escape');
  await expect(fiche).toHaveCount(0);
  expect(page.url()).not.toContain('fiche=');
  await expect(page.getByRole('searchbox')).toHaveValue('whisky');
  await expect(page.locator('article.bottle')).toHaveCount(2);

  // Dernières fiches consultées : identifiants seulement sur l'appareil.
  await page.getByRole('searchbox').fill('');
  await expect(page.getByRole('heading', { name: 'Consultées récemment' })).toBeVisible();
  const stored = await page.evaluate(() => localStorage.getItem('et.carte.recentes') ?? '');
  expect(stored).not.toContain('Glen');
});

test('bouton « retour » du navigateur ferme la fiche, lien direct vers une fiche', async ({ page }) => {
  await openCard(page, 'E2E retour');
  await page.locator('article.bottle').first().getByRole('button').click();
  await expect(page.getByRole('dialog')).toBeVisible();
  const url = page.url();
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);

  await page.goto(url.replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.getByRole('dialog')).toBeVisible();
});

test('une référence archivée pendant la session disparaît au retour au premier plan (R3)', async ({ page }) => {
  await openCard(page, 'E2E archivage');
  await page.locator('article.bottle', { hasText: 'Sylve Botanique' }).getByRole('button').click();
  await expect(page.getByRole('dialog')).toBeVisible();

  setStatus('Sylve Botanique', 'finished');
  try {
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(page.getByText('Cette référence n’est plus à la carte.')).toBeVisible();
    await expect(page.locator('article.bottle')).toHaveCount(7);
    await expect(page.getByRole('combobox', { name: 'Type d’alcool' }).locator('option', { hasText: 'Gin' })).toHaveCount(0);
  } finally {
    setStatus('Sylve Botanique', 'available');
  }
});

test('accès révoqué pendant la session : écran « accès expiré », plus aucune donnée affichée', async ({ page }) => {
  await openCard(page, 'E2E accès retiré');
  await page.context().clearCookies();
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(page.getByRole('heading', { name: 'Accès expiré' })).toBeVisible();
  await expect(page.locator('article.bottle')).toHaveCount(0);
  expect(await page.evaluate(() => localStorage.getItem('et.carte.recentes'))).toBeNull();
});

test('visuel détouré : fond transparent, halo CSS, photo opaque : bords entiers, sans fondu (décisions 0015 et 0092)', async ({ page }) => {
  // Photos injectées dans la seule réponse de ce test (E2eSeeder n'a pas de photo) : l'une détourée, l'autre opaque.
  await page.route('**/e2e-photo/**', (route) => route.fulfill({ path: 'database/seeders/demo/bottle-1.webp', contentType: 'image/webp' }));
  await page.route('**/api/card/bottles', async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { bottles: { name: string; photo: object }[] };
    for (const b of body.bottles) {
      if (b.name === 'Glen d’Or 18 ans') b.photo = { thumb: '/e2e-photo/a.webp', detail: '/e2e-photo/a.webp', transparent: true };
      if (b.name === 'Kumo Harmony') b.photo = { thumb: '/e2e-photo/b.webp', detail: '/e2e-photo/b.webp', transparent: false };
    }
    await route.fulfill({ response, json: body });
  });
  await openCard(page, 'E2E visuels');
  const mask = (sel: string) => page.locator(sel).first().evaluate((img) => {
    const cs = getComputedStyle(img);
    return { mask: cs.maskImage !== 'none' || cs.webkitMaskImage !== 'none', blend: cs.mixBlendMode };
  });
  const glen = page.locator('article.bottle', { hasText: 'Glen d’Or' });
  await expect(glen.locator('.bottle-photo.cutout img')).toBeVisible();
  expect(await mask('article.bottle:has-text("Glen d’Or") .bottle-photo img')).toEqual({ mask: false, blend: 'normal' });
  expect(await mask('article.bottle:has-text("Kumo Harmony") .bottle-photo img')).toEqual({ mask: false, blend: 'normal' });
  // Photo entière dans son cadre, aux proportions du fichier, détourée ou non.
  for (const name of ['Glen d’Or', 'Kumo Harmony']) {
    const fit = await page.locator('article.bottle', { hasText: name }).locator('.bottle-photo img').evaluate((img: HTMLImageElement) => {
      const [i, f] = [img.getBoundingClientRect(), img.parentElement!.getBoundingClientRect()];
      return { ratio: i.width / i.height / (img.naturalWidth / img.naturalHeight), inside: i.left >= f.left - 1 && i.right <= f.right + 1 && i.top >= f.top - 1 && i.bottom <= f.bottom + 1 };
    });
    expect(fit.ratio).toBeCloseTo(1, 1);
    expect(fit.inside).toBe(true);
  }

  await glen.getByRole('button').first().click();
  const photo = page.getByRole('dialog').locator('.fiche-photo');
  await expect(photo).toHaveClass(/cutout/);
  expect(await mask('.fiche-photo img')).toEqual({ mask: false, blend: 'normal' });
  // Fond réellement transparent : le coin du visuel laisse voir le fond de la fiche.
  const corner = await page.locator('.fiche-photo img').evaluate(async (img: HTMLImageElement) => {
    await img.decode();
    const c = document.createElement('canvas');
    c.width = img.naturalWidth;
    c.height = img.naturalHeight;
    const ctx = c.getContext('2d')!;
    ctx.drawImage(img, 0, 0);
    return ctx.getImageData(1, 1, 1, 1).data[3];
  });
  expect(corner).toBe(0);
});
