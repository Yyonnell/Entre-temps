import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 9B (décision 0049) : classement contrôlé, propositions simulées, création justifiée, incohérences signalées. */
test.use({ storageState: ADMIN_STATE });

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
  await page.goto(`/gestion/collection?fiche=${id}`);
  const panel = page.getByTestId('classement');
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
    await expect(create).toBeDisabled();
    await gourmand.getByLabel('Pourquoi cette notion nouvelle ? (obligatoire)').fill('Descripteur utile pour les whiskies de dessert.');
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
});

test('contrôle qualité : incohérences du référentiel signalées sans correction automatique', async ({ page }) => {
  await page.goto('/gestion/qualite');
  const block = page.getByTestId('referentiel-incoherences');
  await expect(block.getByRole('heading', { name: 'Référentiel' })).toBeVisible();
  await expect(block).toContainText(/Aucune incohérence|Signalé seulement/);
});
