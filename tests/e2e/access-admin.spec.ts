import { expect, test, type Browser, type Locator } from '@playwright/test';
import { ADMIN_STATE } from './support';

async function adminPage(browser: Browser, baseURL: string) {
  const context = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
  const page = await context.newPage();
  page.on('dialog', (dialog) => void dialog.accept());
  await page.goto('/gestion/acces');
  await expect(page.getByRole('heading', { name: 'Accès à la carte invités', level: 1 })).toBeVisible();
  return page;
}

/** Action du menu « … » d'un accès. */
async function more(row: Locator, action: string) {
  await row.getByRole('button', { name: /^Autres actions/ }).click();
  await row.getByRole('button', { name: action, exact: true }).click();
}

async function createLink(page: Awaited<ReturnType<typeof adminPage>>, label: string): Promise<string> {
  await page.getByRole('button', { name: '+ Créer un nouvel accès' }).click();
  await page.getByLabel('Nom du nouvel accès').fill(label);
  // Seul le QR du bar est mis en avant ; ces accès d'essai restent dans la liste.
  await page.getByRole('checkbox', { name: /En faire le QR du bar/ }).uncheck();
  await page.getByRole('button', { name: 'Créer l’accès' }).click();
  const row = page.getByTestId('card-link').filter({ hasText: label }).first();
  await more(row, 'Afficher l’adresse');
  const url = (await row.getByTestId('card-link-url').textContent())!.trim();
  return url.replace(/^https?:\/\/[^/]+/, '');
}

test.describe('Carte invités (admin)', () => {
  test.skip(({ isMobile }) => isMobile, 'Parcours admin vérifié sur ordinateur');

  test('révoquer coupe une session déjà ouverte (T6)', async ({ browser, baseURL }) => {
    const admin = await adminPage(browser, baseURL!);
    const path = await createLink(admin, 'E2E révocation');

    const guest = await (await browser.newContext({ baseURL })).newPage();
    await guest.goto(path);
    await expect(guest.locator('article.bottle')).toHaveCount(8);

    await more(admin.getByTestId('card-link').filter({ hasText: 'E2E révocation' }), 'Révoquer');
    await expect(admin.getByTestId('card-link').filter({ hasText: 'E2E révocation' })).toContainText('Révoqué');

    await guest.reload();
    await expect(guest.getByRole('alert')).toContainText('n’est pas ou plus valable');
    await admin.screenshot({ path: 'storage/e2e-results/admin-acces.png', fullPage: true });
  });

  test('renouveler invalide l’ancien QR et active le nouveau (T7)', async ({ browser, baseURL }) => {
    const admin = await adminPage(browser, baseURL!);
    const oldPath = await createLink(admin, 'E2E renouvellement');

    await more(admin.getByTestId('card-link').filter({ hasText: 'E2E renouvellement' }).first(), 'Renouveler');
    const rows = admin.getByTestId('card-link').filter({ hasText: 'E2E renouvellement' });
    await expect(rows).toHaveCount(2);
    await expect(rows.filter({ hasText: 'Révoqué' })).toHaveCount(1);
    const active = rows.filter({ hasText: 'Actif' });
    await expect(active).toHaveCount(1);
    // L'ancienne adresse révélée disparaît avec la révocation ; la nouvelle doit être révélée.
    await expect(rows.filter({ hasText: 'Révoqué' }).getByTestId('card-link-url')).toHaveCount(0);
    await more(active, 'Afficher l’adresse');
    const newPath = (await active.getByTestId('card-link-url').textContent())!.trim().replace(/^https?:\/\/[^/]+/, '');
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
