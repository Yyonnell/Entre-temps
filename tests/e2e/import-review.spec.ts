import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { expect, test, type Browser, type Page } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Archive .zip du dossier d'exemple fictif (jamais de données réelles). */
function examplePackage(): string {
  mkdirSync('storage/e2e-results', { recursive: true });
  const out = `storage/e2e-results/exemple-fictif-${process.pid}.zip`;
  const php = `
    $root = realpath($argv[1]); $zip = new ZipArchive; $zip->open($argv[2], ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { $zip->addFile($f->getPathname(), substr($f->getPathname(), strlen($root) + 1)); }
    $zip->close();`;
  execFileSync('php', ['-r', php, 'docs/import/exemple/exemple-fictif.etimport', out]);
  return out;
}

async function openImports(browser: Browser, baseURL: string): Promise<Page> {
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  page.on('dialog', (dialog) => void dialog.accept());
  await page.goto('/gestion/plus');
  await page.getByRole('link', { name: 'Ouvrir les imports' }).click();
  await expect(page.getByRole('heading', { name: 'Imports', level: 1 })).toBeVisible();
  return page;
}

async function shot(page: Page, name: string) {
  // WebKit ne charge pas une image « lazy » hors de l'écran : on n'attend que les images chargées ou visibles.
  await page.waitForFunction(() => Array.from(document.images).every((i) => i.complete || i.loading === 'lazy'), null, { timeout: 10_000 });
  await page.screenshot({ path: `storage/e2e-results/${name}.png`, fullPage: true });
}

test.describe('Revue des imports (1c-2)', () => {
  test('recevoir, corriger un brouillon, comparer les visuels, appliquer puis annuler', async ({ browser, baseURL, isMobile }) => {
    const page = await openImports(browser, baseURL!);
    await page.locator('input[type="file"]').setInputFiles(examplePackage());
    await expect(page.getByRole('heading', { name: 'Exemple fictif — 2 fiches' })).toBeVisible();
    const list = page.getByRole('navigation', { name: 'Fiches du dossier' });
    await expect(list.getByRole('heading', { name: /À vérifier/ })).toBeVisible();

    // Comparaison côte à côte : photo d'origine et visuel harmonisé, agrandissement.
    console.log('étape 1', test.info().project.name);
    await list.getByRole('button', { name: "Val d'Ombre Réserve 12 ans" }).click();
    console.log('1.1', test.info().project.name);
    const panel = page.locator('article.import-item');
    await expect(panel.getByRole('img', { name: 'Photo d’origine' })).toBeVisible();
    console.log('1.2', test.info().project.name);
    const harmonized = panel.getByRole('img', { name: 'Visuel harmonisé' });
    await harmonized.scrollIntoViewIfNeeded();
    console.log('1.3', test.info().project.name);
    await expect(harmonized).toBeVisible();
    console.log('1.4', test.info().project.name);
    await expect.poll(() => harmonized.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
    console.log('1.5', test.info().project.name);
    await shot(page, isMobile ? 'import-revue-mobile' : 'import-revue');
    console.log('1.6', test.info().project.name);
    await panel.getByRole('button', { name: 'Visuel harmonisé : agrandir' }).click();
    console.log('1.7', test.info().project.name);
    const lightbox = page.getByRole('dialog', { name: 'Visuel harmonisé' });
    await lightbox.getByRole('button', { name: 'Agrandir (petits caractères)' }).click();
    console.log('1.8', test.info().project.name);
    await lightbox.getByRole('button', { name: 'Fermer' }).click();
    console.log('1.9', test.info().project.name);
    await expect(lightbox).toBeHidden();

    // Pas de défilement horizontal sur téléphone.
    console.log('étape 2', test.info().project.name);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);

    // Brouillon corrigé directement : la fiche est recontrôlée et devient applicable.
    console.log('étape 3', test.info().project.name);
    await list.getByRole('button', { name: /Anse Claire/ }).click();
    await expect(panel.getByText('brouillon de préparation')).toBeVisible();
    await panel.getByLabel('Lot').fill('Lot E2E');
    await panel.getByRole('button', { name: 'Enregistrer et marquer prête' }).click();
    await expect(panel.getByLabel(/Inclure cette fiche/)).toBeVisible();
    await panel.getByLabel(/Inclure cette fiche/).check();

    // Navigation rapide entre les fiches.
    console.log('étape 4', test.info().project.name);
    await panel.getByRole('heading', { level: 2 }).click();
    await page.keyboard.press('ArrowRight');
    await expect(panel.getByRole('heading', { level: 2 })).toHaveText("Val d'Ombre Réserve 12 ans");
    await page.getByRole('button', { name: 'Fiche précédente' }).click();
    await expect(panel.getByRole('heading', { level: 2 })).toHaveText('Anse Claire Vieux');

    // Récapitulatif, puis application groupée (sans publication pour ne pas toucher la carte des autres tests).
    console.log('étape 5', test.info().project.name);
    await page.getByRole('button', { name: 'Vérifier et appliquer…' }).click();
    const recap = page.getByRole('dialog', { name: 'Récapitulatif avant application' });
    await expect(recap).toContainText('2 nouvelle(s) bouteille(s)');
    await recap.getByLabel(/Publier sur la carte/).uncheck();
    await shot(page, isMobile ? 'import-recap-mobile' : 'import-recap');
    await recap.getByRole('button', { name: 'Appliquer 2 fiche(s)' }).click();
    await expect(page.getByRole('status')).toContainText('2 fiche(s) appliquée(s)');
    await expect(list.getByRole('heading', { name: /Traitées/ })).toBeVisible();

    // Aperçu avant annulation, puis annulation complète.
    console.log('étape 6', test.info().project.name);
    await page.getByRole('button', { name: 'Annuler cet import…' }).click();
    const revert = page.getByRole('dialog', { name: 'Annuler cet import ?' });
    await expect(revert).toContainText('Bouteilles retirées');
    await shot(page, isMobile ? 'import-annulation-mobile' : 'import-annulation');
    await revert.getByRole('button', { name: 'Annuler l’import' }).click();
    await expect(revert).toBeHidden();
    await expect(page.getByRole('button', { name: 'Annuler cet import…' })).toBeHidden();
  });
});
