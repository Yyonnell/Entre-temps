import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { expect, test, type Browser, type Page } from '@playwright/test';
import { ADMIN_STATE, expectWholeBottles, openAdvancedSettings } from './support';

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
  await page.goto('/gestion/parametres');
  await openAdvancedSettings(page);
  await page.getByRole('link', { name: /^Imports/ }).click();
  await expect(page.getByRole('heading', { name: 'Mes imports', level: 1 })).toBeVisible();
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
    // Liste repliée sur téléphone, toujours dépliée sur ordinateur.
    const unfold = async () => {
      if (!(await list.isVisible())) await page.getByText(/^Fiches du dossier \(/).click();
    };
    await unfold();
    await expect(list.getByRole('heading', { name: /À vérifier/ })).toBeVisible();

    // Comparaison côte à côte : photo d'origine et visuel harmonisé, agrandissement.
    await list.getByRole('button', { name: "Val d'Ombre Réserve 12 ans" }).click();
    const panel = page.locator('article.import-item');
    await expect(panel.getByRole('img', { name: 'Photo d’origine' })).toBeVisible();
    const harmonized = panel.getByRole('img', { name: 'Visuel harmonisé' });
    await harmonized.scrollIntoViewIfNeeded();
    await expect(harmonized).toBeVisible();
    await expect.poll(() => harmonized.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
    // Bouteille entière, centrée, sans cadre opaque (demande du 24.12).
    await expectWholeBottles(panel.locator('.image-button img'), 2);
    await shot(page, isMobile ? 'import-revue-mobile' : 'import-revue');
    await panel.getByRole('button', { name: 'Visuel harmonisé : agrandir' }).click();
    const lightbox = page.getByRole('dialog', { name: 'Visuel harmonisé' });
    await lightbox.getByRole('button', { name: 'Agrandir (petits caractères)' }).click();
    // Après agrandissement, « Fermer » reste à l'écran (régression trouvée sur iPhone).
    await expect(lightbox.getByRole('button', { name: 'Fermer' })).toBeInViewport();
    await lightbox.getByRole('button', { name: 'Fermer' }).click();
    await expect(lightbox).toBeHidden();

    // Pas de défilement horizontal sur téléphone.
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(1);

    // Brouillon corrigé directement : la fiche est recontrôlée et devient applicable.
    await unfold();
    await list.getByRole('button', { name: /Anse Claire/ }).click();
    await expect(panel.getByText('brouillon de préparation')).toBeVisible();
    const fix = panel.locator('details.quick-edit');
    if ((await fix.getAttribute('open')) === null) await fix.locator('> summary').click();
    await panel.getByLabel('Lot').fill('Lot E2E');
    await panel.getByRole('button', { name: 'Enregistrer et marquer prête' }).click();
    await expect(panel.getByLabel(/Inclure cette fiche/)).toBeVisible();
    await panel.getByLabel(/Inclure cette fiche/).check();

    // Navigation rapide entre les fiches.
    await panel.getByRole('heading', { level: 2 }).click();
    await page.keyboard.press('ArrowRight');
    await expect(panel.getByRole('heading', { level: 2 })).toHaveText("Val d'Ombre Réserve 12 ans");
    await page.getByRole('button', { name: 'Fiche précédente' }).click();
    await expect(panel.getByRole('heading', { level: 2 })).toHaveText('Anse Claire Vieux');

    // Récapitulatif, puis application groupée (sans publication pour ne pas toucher la carte des autres tests).
    await page.getByRole('button', { name: 'Vérifier et appliquer…' }).click();
    const recap = page.getByRole('dialog', { name: 'Avant application' });
    await expect(recap).toContainText('2 fiches sélectionnées');
    await recap.getByLabel(/Publier sur la carte/).uncheck();
    await shot(page, isMobile ? 'import-recap-mobile' : 'import-recap');
    await recap.getByRole('button', { name: 'Appliquer 2 fiches' }).click();
    await expect(page.getByRole('status')).toContainText('2 fiche(s) appliquée(s)');
    await unfold();
    await expect(list.getByRole('heading', { name: /Traitées/ })).toBeVisible();

    // Aperçu avant annulation, puis annulation complète.
    await page.getByText('Actions du dossier').click();
    await page.getByRole('button', { name: 'Annuler cet import…' }).click();
    const revert = page.getByRole('dialog', { name: 'Annuler cet import ?' });
    await expect(revert).toContainText('Bouteilles retirées');
    await shot(page, isMobile ? 'import-annulation-mobile' : 'import-annulation');
    await revert.getByRole('button', { name: 'Annuler l’import' }).click();
    await expect(revert).toBeHidden();
    await expect(page.getByRole('button', { name: 'Annuler cet import…' })).toBeHidden();
  });
});
