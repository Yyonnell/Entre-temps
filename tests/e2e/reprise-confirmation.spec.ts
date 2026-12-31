import { expect, test, type Page } from '@playwright/test';
import { ADMIN_STATE } from './support';

/**
 * Reprise de l'action après la confirmation d'identité (décision 0091). La confirmation est simulée ici : un code
 * TOTP ne sert qu'une fois. Le parcours réel, avec une clé d'accès, est dans passkey-admin.spec.ts.
 */
test.use({ storageState: ADMIN_STATE });

async function guard(page: Page) {
  const seen = { asked: 0, done: 0, tokens: [] as string[] };
  let open = false;
  await page.route('**/gestion/confirmer', async (r) => {
    if (r.request().method() === 'GET') return r.fulfill({ json: { passkey: false } });
    const body = r.request().postDataJSON() as { code: string };
    if (body.code === '000000') return r.fulfill({ status: 422, json: { errors: { password: ['x'] } } });
    open = true;
    return r.fulfill({ json: { csrf: 'jeton-renouvele' } });
  });
  await page.route('**/gestion/api/ia/reglages', async (r) => {
    if (!open) {
      seen.asked++;
      return r.fulfill({ status: 423, json: { message: 'Password confirmation required.' } });
    }
    seen.done++;
    seen.tokens.push(r.request().headers()['x-csrf-token'] ?? '');
    return r.fulfill({ status: 503, json: { message: 'Réponse réelle du serveur.' } });
  });
  return seen;
}
const save = (page: Page) => page.locator('#ia-reglages').getByRole('button', { name: 'Enregistrer', exact: true });
const unfold = (page: Page) => page.locator('#ia-reglages > summary').click();
const confirm = async (page: Page, code: string) => {
  const dialog = page.getByRole('dialog', { name: 'Confirmez votre identité' });
  await dialog.getByLabel('Mot de passe').fill('fictif');
  await dialog.getByLabel('Code à 6 chiffres').fill(code);
  await dialog.getByRole('button', { name: 'Confirmer', exact: true }).dblclick();
};

test('réglages IA : la demande reprend une seule fois, avec le jeton renouvelé et la réponse réelle', async ({ page }) => {
  const seen = await guard(page);
  await page.goto('/gestion/ia');
  await unfold(page);
  await save(page).click();
  await confirm(page, '000000');
  await expect(page.getByRole('dialog').getByRole('alert')).toContainText('incorrect');
  expect(seen.done).toBe(0);
  await confirm(page, '123456');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByText('Réponse réelle du serveur.')).toBeVisible();
  expect(seen).toEqual({ asked: 1, done: 1, tokens: ['jeton-renouvele'] });
  // Rien ne traîne dans l'adresse ni dans le navigateur.
  expect(new URL(page.url()).search).toBe('');
  expect(await page.evaluate(() => JSON.stringify({ ...sessionStorage, ...localStorage }))).not.toMatch(/reglages|fictif|123456/);
});

test('annuler, actualiser ou revenir en arrière n’exécute rien', async ({ page }) => {
  const seen = await guard(page);
  await page.goto('/gestion/parametres');
  await page.getByRole('link', { name: /^IA et budget/ }).click();
  await unfold(page);
  await save(page).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByText(/Confirmation annulée : rien n’a été fait/)).toBeVisible();

  await save(page).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.reload();
  await unfold(page);
  await expect(page.getByRole('dialog')).toHaveCount(0);

  await save(page).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.goBack();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  expect(seen.done).toBe(0);
});

test('une demande laissée trop longtemps expire', async ({ page }) => {
  await page.clock.install();
  const seen = await guard(page);
  await page.goto('/gestion/ia');
  await unfold(page);
  await save(page).click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.clock.runFor(5 * 60 * 1000 + 1000);
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(page.getByText(/Confirmation expirée/)).toBeVisible();
  expect(seen.done).toBe(0);
});
