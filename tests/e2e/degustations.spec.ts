import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Lot 6e-1 : dégustations organisées, côté gestion. */
test.use({ storageState: ADMIN_STATE });

const noOverflow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

test('préparer en quatre étapes, réordonner, dévoiler, terminer puis dupliquer', async ({ page }, testInfo) => {
  const title = `Soirée ${testInfo.project.name} ${Date.now() % 100000}`;
  const shot = (name: string) => page.screenshot({ path: `storage/e2e-results/preparation-${name}-${testInfo.project.name}.png` });
  await page.goto('/gestion/degustations');
  await page.getByRole('button', { name: 'Nouvelle dégustation' }).click();
  const wizard = page.getByTestId('preparation');
  const next = wizard.getByRole('button', { name: 'Suivant' });
  await expect(next).toBeDisabled(); // seul le nom est nécessaire
  await wizard.getByLabel('Nom', { exact: true }).fill(title);
  await wizard.getByRole('radio', { name: /À l’aveugle/ }).check();
  await wizard.getByText('Paramètres avancés').click();
  await wizard.getByLabel('Révéler dans l’ordre du parcours').check();
  await noOverflow(page);
  await shot('1');
  await next.click();
  await expect(wizard.getByRole('heading', { name: 'Les invités' })).toBeVisible();
  await next.click();

  // Bouteilles : recherche, ajout, ordre au clavier, par bouton et par glisser-déposer.
  for (const name of ['Glen d’Or 18 ans', 'Kumo Harmony']) {
    await wizard.getByLabel('Ajouter une bouteille').fill(name.slice(0, 5).toLowerCase());
    await wizard.getByRole('button', { name: `Ajouter ${name}` }).click();
    await expect(wizard.getByTestId('degustation-reference').filter({ hasText: name })).toBeVisible();
  }
  const chosen = wizard.getByTestId('degustation-reference');
  await expect(chosen).toHaveCount(2);
  await wizard.getByRole('button', { name: 'Monter Kumo Harmony' }).click();
  await expect(chosen.first()).toContainText('Kumo Harmony');
  await wizard.getByRole('button', { name: /^Déplacer Kumo Harmony/ }).press('ArrowDown');
  await expect(chosen.first()).toContainText('Glen d’Or');
  await expect(wizard.getByRole('button', { name: 'Descendre Glen d’Or 18 ans' })).toBeEnabled();
  const handle = wizard.getByRole('button', { name: /^Déplacer Kumo Harmony/ });
  await handle.scrollIntoViewIfNeeded();
  const from = (await handle.boundingBox())!;
  const to = (await chosen.first().boundingBox())!;
  await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
  await page.mouse.down();
  await page.mouse.move(from.x + from.width / 2, to.y + 4, { steps: 6 });
  await page.mouse.up();
  await expect(chosen.first()).toContainText('Kumo Harmony');
  await expect(wizard.getByRole('button', { name: 'Descendre Kumo Harmony' })).toBeEnabled();
  await noOverflow(page);
  await shot('3');
  const recap = wizard.getByRole('button', { name: 'Récapitulatif ›' });

  // Récapitulatif, modifiable étape par étape ; le brouillon survit à une fermeture.
  await recap.click();
  await expect(wizard.getByTestId('recapitulatif')).toContainText('Aucun invité choisi');
  await shot('4');
  await wizard.getByRole('button', { name: 'Modifier : La dégustation' }).click();
  await wizard.getByLabel('Thème (facultatif)').fill('Autour du fût');
  await next.click();
  await expect(wizard.getByRole('heading', { name: 'Les invités' })).toBeVisible();
  await page.reload();
  const board = page.getByTestId('degustation-editeur');
  await expect(board.getByRole('heading', { name: title })).toBeVisible();
  await expect(board).toContainText('Autour du fût');

  // Révélation dans l'ordre, puis fin confirmée.
  const refs = board.getByTestId('degustation-reference');
  await expect(refs.first()).toContainText('Kumo Harmony');
  await board.getByRole('button', { name: 'Démarrer la dégustation' }).click();
  await expect(board.getByText('En cours', { exact: true })).toBeVisible();
  await board.getByRole('button', { name: 'Dévoiler la suivante' }).click();
  await expect(refs.first()).toHaveAttribute('data-revealed', 'oui');
  await expect(refs.nth(1)).toHaveAttribute('data-revealed', 'non');
  await noOverflow(page);
  await page.screenshot({ path: `storage/e2e-results/tableau-${testInfo.project.name}.png`, fullPage: true });
  await board.getByRole('button', { name: 'Terminer' }).click();
  await board.getByRole('button', { name: 'Oui, terminer' }).click();
  await expect(refs.nth(1)).toHaveAttribute('data-revealed', 'oui');
  await expect(board.getByRole('button', { name: 'Modifier les bouteilles' })).toHaveCount(0);

  // Copie : nouveau brouillon, mêmes bouteilles, rien de la soirée.
  await board.getByRole('button', { name: 'Dupliquer' }).click();
  await expect(wizard.getByLabel('Nom', { exact: true })).toHaveValue(`${title} (copie)`);
  await wizard.getByRole('button', { name: /Récapitulatif/ }).click();
  await expect(wizard.getByTestId('recapitulatif')).toContainText('Kumo Harmony');
  await wizard.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(refs.first()).toHaveAttribute('data-revealed', 'non');
  await page.goto('/gestion/degustations');
  await expect(page.getByTestId('degustation-carte').filter({ hasText: title })).toHaveCount(2);
  await noOverflow(page);
});

test('composition assistée depuis les références autorisées, appliquée seulement sur geste explicite (lot 9F)', async ({ page }, testInfo) => {
  const title = `Parcours ${testInfo.project.name} ${Date.now() % 100000}`;
  await page.goto('/gestion/degustations/nouvelle');
  const wizard = page.getByTestId('preparation');
  await wizard.getByLabel('Nom', { exact: true }).fill(title);
  await wizard.getByRole('button', { name: 'Suivant' }).click();
  await wizard.getByRole('button', { name: 'Suivant' }).click();
  await wizard.getByText('Composition assistée').click();

  const route = wizard.getByTestId('parcours-propose');
  // Catégorie stricte, même avec trop peu de bouteilles ; un choix modifié retire la proposition sans rien demander.
  const asked: string[] = [];
  page.on('request', (r) => r.url().includes('/parcours') && asked.push(r.url()));
  const category = route.getByLabel('Catégorie');
  await expect(category.locator('option').first()).toHaveText('Tous les spiritueux');
  await category.selectOption('rhum');
  await route.getByLabel('Étapes du parcours').selectOption('8');
  expect(asked).toEqual([]);
  await route.getByRole('button', { name: 'Proposer un parcours' }).click();
  await expect(route).toContainText('Aucune autre catégorie n’est ajoutée');
  for (const step of await route.getByTestId('parcours-etape').allTextContents()) expect(step).toContain('Rhum');
  await category.selectOption('');
  await expect(route.getByTestId('parcours-etape')).toHaveCount(0);
  expect(asked).toHaveLength(1);
  await route.getByLabel('Étapes du parcours').selectOption('4');
  await route.getByRole('button', { name: 'Proposer un parcours' }).click();
  await expect(route).toContainText('Moteur simulé');
  const steps = route.getByTestId('parcours-etape');
  await expect(steps).toHaveCount(4);
  await expect(steps.first()).toContainText('Ouverture : intensité');
  await expect(wizard.getByTestId('degustation-reference')).toHaveCount(0); // rien n'est écrit avant le geste
  const names = await steps.locator('strong').allTextContents();
  await route.getByRole('button', { name: 'Utiliser ce parcours' }).click();
  await expect(wizard.getByTestId('degustation-reference')).toHaveCount(4);
  await expect(wizard.getByTestId('degustation-reference').locator('strong')).toHaveText(names);

  // Sélection existante : un nouveau parcours ne l'écrase pas.
  await route.getByRole('button', { name: 'Proposer un parcours' }).click();
  await expect(route).toContainText('La sélection actuelle est conservée');
  await expect(route.getByRole('button', { name: 'Utiliser ce parcours' })).toHaveCount(0);
  await page.screenshot({ path: `storage/e2e-results/parcours-${testInfo.project.name}.png`, fullPage: true });

  await wizard.getByRole('button', { name: 'Récapitulatif ›' }).click();
  await wizard.getByRole('button', { name: 'Enregistrer' }).click();
  const board = page.getByTestId('degustation-editeur');
  await board.getByRole('button', { name: 'Supprimer la dégustation' }).click();
  await board.getByRole('button', { name: 'Oui, supprimer' }).click();
  await expect(page.getByRole('button', { name: 'Nouvelle dégustation' })).toBeVisible();
  await expect(page.getByTestId('degustation-editeur')).toHaveCount(0);
});
