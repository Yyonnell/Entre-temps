import { expect, test } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';
import type { Page } from '@playwright/test';

/** Lot 9B (décision 0049) : classement contrôlé, propositions simulées, création justifiée, incohérences signalées. */
test.use({ storageState: ADMIN_STATE });

/** Mandat du 28.12 : le classement se fait dans « Modifier », plus dans la fiche consultée. */
async function openClassement(page: Page, id: string) {
  await page.goto(`/gestion/collection?fiche=${id}`);
  await page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  await page.getByTestId('editeur-classement').locator('> summary').click();
  return page.getByTestId('classement');
}

test('classement proposé : réutilisation exacte, notion voisine distincte justifiée, rien sans geste', async ({ page }) => {
  const name = `Classement e2e ${test.info().project.name} ${Date.now()}`;
  await page.goto('/gestion/collection');
  const id = await page.evaluate(async (n) => {
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
    const r = await fetch('/gestion/api/collection/bottles', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ category: 'whisky', name: n, description: 'Un whisky gourmand et vanillé, au caractère fumé.' }),
    });
    return ((await r.json()) as { bottle: { id: string } }).bottle.id;
  }, name);
  const panel = await openClassement(page, id);
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  await expect(panel).toContainText('Moteur simulé');
  const items = panel.getByTestId('classement-proposition');
  await expect(items.first()).toBeVisible();

  // Notion existante : réutilisée telle quelle.
  await items.filter({ hasText: /^Fumé/ }).getByRole('button', { name: 'Utiliser « Fumé »' }).click();
  await expect(panel.getByRole('status')).toContainText('Appliqué : Fumé');
  // Une notion nouvelle demande une justification avant toute création ; les projets e2e partagent la base,
  // donc « gourmand » peut déjà avoir été créé par un autre projet : il se réutilise alors, sans doublon.
  const gourmand = items.filter({ hasText: /^gourmand/ });
  const createFirst = gourmand.getByRole('button', { name: /^Créer/ });
  if (await createFirst.count()) {
    await createFirst.click();
    const create = gourmand.getByRole('button', { name: 'Créer et appliquer' });
    // Justification proposée, à relire : vidée, elle bloque la création.
    const why = gourmand.getByLabel(/^Pourquoi cette notion nouvelle/);
    await why.fill('');
    await expect(create).toBeDisabled();
    await why.fill('Descripteur utile pour les whiskies de dessert.');
    if (await gourmand.getByRole('checkbox').count()) await gourmand.getByRole('checkbox').click();
    await create.click();
    await expect(panel.getByRole('status')).toContainText('Créé et appliqué');
  } else {
    await gourmand.getByRole('button', { name: 'Utiliser « gourmand »' }).click();
    await expect(panel.getByRole('status')).toContainText('Appliqué : gourmand');
  }
  // Proposées à nouveau : déjà appliquées, elles ne reviennent pas ; aucune n'a été dupliquée.
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  await expect(panel).toContainText('Moteur simulé');
  await expect(items.filter({ hasText: /^gourmand/i })).toHaveCount(0);
  await expect(items.filter({ hasText: /^Fumé/ })).toHaveCount(0);
  // Repris dans la saisie en cours : enregistrer la fiche ensuite n'efface pas le classement appliqué.
  const editor = page.locator('.editor-backdrop');
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(editor).toHaveCount(0);
  const tags = artisan('tinker', `--execute=echo App\\Models\\Bottle::query()->where("uuid", "${id}")->first()->tags->pluck("label")->implode("|");`).split('\n').pop();
  expect(tags).toMatch(/Fumé/);
  expect(tags).toMatch(/gourmand/i);
});

test('contrôle qualité : incohérences du référentiel signalées sans correction automatique', async ({ page }) => {
  await page.goto('/gestion/qualite');
  await page.getByRole('button', { name: 'Référentiel' }).click();
  const block = page.getByTestId('referentiel-incoherences');
  await expect(block.getByRole('heading', { name: 'Référentiel' })).toBeVisible();
  await expect(block).toContainText(/Aucune incohérence|Signalé seulement/);
});

test('ajout en cours : type seul proposé, puis sous-catégorie recalculée pour le nouveau type', async ({ page }) => {
  const name = `Rhum agricole fictif ${test.info().project.name} ${Date.now()}`;
  const id = artisan(
    'tinker',
    `--execute=$b = App\\Models\\Bottle::query()->create(["uuid" => (string) Illuminate\\Support\\Str::uuid7(), "category_id" => App\\Models\\Category::query()->where("slug", "whisky")->value("id"), "name" => "${name}", "draft_source" => "photo_ia"]); echo $b->uuid;`,
  )
    .split('\n')
    .pop()!;
  const panel = await openClassement(page, id);
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  const type = panel.locator('[data-kind="category"]');
  await expect(type).toContainText('Rhum');
  // La fiche a déjà un type : rien n'est remplacé sans choix explicite.
  await type.getByRole('button', { name: 'Utiliser « Rhum »' }).click();
  const replace = panel.getByTestId('classement-remplacer');
  await expect(replace).toContainText('La fiche a déjà « Whisky »');
  await replace.getByRole('button', { name: 'Remplacer par « Rhum »' }).click();
  await expect(panel.getByRole('status')).toContainText('Appliqué : Rhum');
  // Propositions recalculées pour le rhum : plus de type proposé, la sous-catégorie se crée sous le nouveau type.
  await expect(panel.locator('[data-kind="category"]')).toHaveCount(0);
  const agricole = panel.locator('[data-kind="subcategory"]').filter({ hasText: /^agricole/ });
  const create = agricole.getByRole('button', { name: /^Créer/ });
  if (await create.count()) {
    await create.click();
    await agricole.getByLabel(/^Pourquoi cette notion nouvelle/).fill('Classification usuelle des rhums.');
    await agricole.getByRole('button', { name: 'Créer et appliquer' }).click();
    await expect(panel.getByRole('status')).toContainText('Créé et appliqué : agricole');
  } else {
    await agricole.getByRole('button', { name: /^Utiliser/ }).click();
    await expect(panel.getByRole('status')).toContainText('Appliqué');
  }
  const sub = artisan('tinker', `--execute=echo App\\Models\\Bottle::query()->where("uuid", "${id}")->first()->subcategory?->parent?->slug;`).split('\n').pop();
  expect(sub).toBe('rhum');
});

test('recalcul en échec après un changement de type : aucune ancienne proposition actionnable, échec affiché, nouvel essai possible', async ({ page }) => {
  const name = `Rhum fictif recalcul ${test.info().project.name} ${Date.now()}`;
  const id = artisan(
    'tinker',
    `--execute=$b = App\\Models\\Bottle::query()->create(["uuid" => (string) Illuminate\\Support\\Str::uuid7(), "category_id" => App\\Models\\Category::query()->where("slug", "whisky")->value("id"), "name" => "${name} agricole", "draft_source" => "photo_ia"]); echo $b->uuid;`,
  )
    .split('\n')
    .pop()!;
  const panel = await openClassement(page, id);
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  await expect(panel.locator('[data-testid="classement-proposition"]').first()).toBeVisible();

  // Le GET de recalcul échoue (une seule fois) juste après le changement de type.
  let failNext = false;
  await page.route(`**/gestion/api/collection/bottles/${id}/classement`, (route) => {
    if (route.request().method() === 'GET' && failNext) {
      failNext = false;
      return route.fulfill({ status: 500, body: '{}' });
    }
    return route.continue();
  });
  failNext = true;
  await panel.locator('[data-kind="category"]').getByRole('button', { name: 'Utiliser « Rhum »' }).click();
  await panel.getByTestId('classement-remplacer').getByRole('button', { name: 'Remplacer par « Rhum »' }).click();
  await expect(panel.getByRole('status')).toContainText('n’ont pas pu être recalculées');
  await expect(panel.getByTestId('classement-proposition')).toHaveCount(0);

  // Nouvel essai : propositions recalculées pour le rhum, plus de type proposé.
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  await expect(panel.locator('[data-testid="classement-proposition"]').first()).toBeVisible();
  await expect(panel.locator('[data-kind="category"]')).toHaveCount(0);
});

test('classement appliqué : « Enregistrer » attend la relecture ; en échec, reprise sans perdre la saisie', async ({ page }) => {
  const name = `Rhum fictif relecture ${test.info().project.name} ${Date.now()}`;
  const id = artisan(
    'tinker',
    `--execute=$b = App\\Models\\Bottle::query()->create(["uuid" => (string) Illuminate\\Support\\Str::uuid7(), "category_id" => App\\Models\\Category::query()->where("slug", "whisky")->value("id"), "name" => "${name}", "description" => "Un caractère fumé.", "draft_source" => "photo_ia"]); echo $b->uuid;`,
  )
    .split('\n')
    .pop()!;
  const panel = await openClassement(page, id);
  const editor = page.locator('.editor-backdrop');
  const save = editor.getByRole('button', { name: 'Enregistrer', exact: true });
  await editor.getByLabel('Marque').fill('Marque saisie avant');
  await panel.getByRole('button', { name: 'Proposer un classement' }).click();
  const fume = panel.getByTestId('classement-proposition').filter({ hasText: /^Fumé/ });
  await expect(fume).toBeVisible();

  // Relecture retardée puis en échec.
  let release = () => {};
  const held = new Promise<void>((resolve) => (release = resolve));
  let failed = false;
  await page.route(`**/gestion/api/collection/bottles/${id}`, async (route) => {
    if (route.request().method() !== 'GET' || failed) return route.continue();
    failed = true;
    await held;
    await route.fulfill({ status: 500, body: '{}' });
  });
  await fume.getByRole('button', { name: 'Utiliser « Fumé »' }).click();
  await expect(save).toBeDisabled();
  release();
  const stale = editor.getByTestId('classement-a-relire');
  await expect(stale).toBeVisible();
  await expect(save).toBeDisabled();

  await stale.getByRole('button', { name: 'Relire la fiche' }).click();
  await expect(stale).toHaveCount(0);
  await expect(editor.getByLabel('Marque')).toHaveValue('Marque saisie avant');
  await save.click();
  await expect(editor).toHaveCount(0);
  const row = artisan('tinker', `--execute=$b = App\\Models\\Bottle::query()->where("uuid", "${id}")->first(); echo $b->brand."|".$b->tags->pluck("label")->implode("|");`).split('\n').pop();
  expect(row).toBe('Marque saisie avant|Fumé');
});
