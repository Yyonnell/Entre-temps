import { expect, test, type Browser } from '@playwright/test';
import { ADMIN_STATE, artisan } from './support';

async function adminPage(browser: Browser, baseURL: string) {
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  page.on('dialog', (dialog) => void dialog.accept());
  await page.goto('/gestion/acces');
  await expect(page.getByRole('heading', { name: 'Accès à la carte', level: 1 })).toBeVisible();
  return page;
}

/** Depuis la décision 0103, aucun accès supplémentaire ne se crée à l'écran : ceux d'avant existent encore et restent gérables. */
function seedLink(label: string): string {
  return artisan('card:link', label).replace(/^https?:\/\/[^/]+/, '');
}

test.describe('Carte invités (admin)', () => {
  test.skip(({ isMobile }) => isMobile, 'Parcours admin vérifié sur ordinateur');

  test('révoquer un ancien accès coupe une session déjà ouverte (T6)', async ({ browser, baseURL }) => {
    const path = seedLink('E2E révocation');
    const admin = await adminPage(browser, baseURL!);

    const guest = await (await browser.newContext({ baseURL })).newPage();
    await guest.goto(path);
    await expect(guest.locator('article.bottle')).toHaveCount(8);

    const others = admin.getByTestId('autres-acces');
    if ((await others.getAttribute('open')) === null) await others.locator('summary').click();
    await others.getByRole('button', { name: 'Révoquer E2E révocation' }).click();
    await expect(others.getByRole('button', { name: 'Révoquer E2E révocation' })).toHaveCount(0);
    const revoked = admin.getByTestId('acces-revoques');
    await revoked.locator('summary').click();
    await expect(revoked.getByTestId('card-link').filter({ hasText: 'E2E révocation' })).toContainText('Révoqué le');

    await guest.reload();
    await expect(guest.getByRole('alert')).toContainText('n’est pas ou plus valable');
    await admin.screenshot({ path: 'storage/e2e-results/admin-acces.png', fullPage: true });
  });

  test('renouveler l’accès du bar invalide l’ancien QR et active le nouveau (T7)', async ({ browser, baseURL }) => {
    const oldPath = seedLink('E2E renouvellement');
    const admin = await adminPage(browser, baseURL!);
    await admin.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    const row = admin.getByTestId('card-link').filter({ hasText: 'E2E renouvellement' });
    await row.getByRole('button', { name: 'Choisir comme QR du bar' }).click();

    await admin.getByRole('button', { name: 'Renouveler le lien et le QR' }).click();
    await expect(admin.getByRole('status')).toContainText('Accès renouvelé');
    await admin.getByRole('button', { name: 'Copier le lien' }).click();
    await expect(admin.getByRole('status')).toContainText('Lien de la carte copié');
    const newPath = (await admin.evaluate(() => navigator.clipboard.readText())).replace(/^https?:\/\/[^/]+/, '');
    expect(newPath).not.toBe(oldPath);

    const guest = await (await browser.newContext({ baseURL })).newPage();
    await guest.goto(oldPath);
    await expect(guest.getByRole('alert')).toContainText('n’est pas ou plus valable');

    const guest2 = await (await browser.newContext({ baseURL })).newPage();
    await guest2.goto(newPath);
    await expect(guest2.locator('article.bottle')).toHaveCount(8);
  });

  test('l’administration est inaccessible sans connexion (T1)', async ({ browser, baseURL }) => {
    const page = await (await browser.newContext({ baseURL })).newPage();
    await page.goto('/gestion/acces');
    await expect(page).toHaveURL(/\/gestion\/login$/);
  });
});
