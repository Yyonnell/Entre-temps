import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Point 11 (décision 0054) : installation de la gestion seule, geste explicite, aucun service worker. */
test.use({ storageState: ADMIN_STATE });

test('installer la gestion depuis Paramètres, sans bandeau ni cache hors ligne', async ({ page, request }) => {
  await page.goto('/gestion/parametres');
  const block = page.getByTestId('installer-gestion');
  await expect(block).toBeVisible();
  await expect(block).toContainText('Rien n’est conservé hors ligne');
  await expect(block.getByRole('button', { name: 'Installer sur cet appareil' })).toHaveCount(0);

  // Le navigateur propose l'installation : elle n'est offerte que par le bouton, jamais d'office.
  const prevented = await page.evaluate(() => {
    const e = Object.assign(new Event('beforeinstallprompt', { cancelable: true }), {
      prompt: async () => undefined,
      userChoice: Promise.resolve({ outcome: 'accepted' as const }),
    });
    window.dispatchEvent(e);
    return e.defaultPrevented;
  });
  expect(prevented).toBe(true);
  await block.getByRole('button', { name: 'Installer sur cet appareil' }).click();
  await expect(block.getByRole('status')).toHaveText('Gestion installée sur cet appareil.');

  expect(await page.evaluate(async () => (await navigator.serviceWorker?.getRegistrations())?.length ?? 0)).toBe(0);
  const manifest = await request.get('/gestion.webmanifest');
  expect(manifest.ok()).toBe(true);
  expect((await manifest.json()).scope).toBe('/gestion');
  await page.screenshot({ path: `storage/e2e-results/pwa-gestion-${test.info().project.name}.png`, fullPage: true });
});

test('la carte des invités ne propose aucune installation', async ({ browser }) => {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto('/');
  await expect(page.locator('link[rel="manifest"]')).toHaveCount(0);
  await expect(page.locator('meta[name="apple-mobile-web-app-capable"]')).toHaveCount(0);
  await context.close();
});
