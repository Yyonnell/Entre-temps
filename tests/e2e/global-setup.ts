import { chromium, type FullConfig } from '@playwright/test';
import { ADMIN, ADMIN_STATE, artisan, totp } from './support';

/**
 * Base e2e remise à zéro, puis une seule connexion administrateur, confirmée
 * (mot de passe + code) et réutilisée par tous les tests : un code TOTP ne peut
 * pas être utilisé deux fois. La confirmation reste valable 10 minutes.
 */
export default async function globalSetup(config: FullConfig): Promise<void> {
  artisan('migrate:fresh', '--seed', '--seeder=E2eSeeder', '--force');

  const baseURL = config.projects[0].use.baseURL!;
  const browser = await chromium.launch(process.env.CI ? {} : { channel: 'chrome' });
  const page = await browser.newPage({ baseURL });
  await page.goto('/gestion/login');
  await page.getByLabel('Adresse e-mail').fill(ADMIN.email);
  await page.getByLabel('Mot de passe').fill(ADMIN.password);
  await page.getByRole('button', { name: 'Continuer' }).click();
  await page.getByLabel('Code de l’application d’authentification').fill(totp(ADMIN.totpSecret));
  await page.getByRole('button', { name: 'Valider' }).click();
  await page.waitForURL('**/gestion');

  // Confirmation récente (mot de passe + code), exigée pour les actions sensibles.
  // Code de la fenêtre suivante (acceptée par la tolérance ±1) : jamais celui de la connexion.
  await page.goto('/gestion/confirmer');
  await page.getByLabel('Mot de passe').fill(ADMIN.password);
  await page.getByLabel('Code à 6 chiffres').fill(totp(ADMIN.totpSecret, Date.now() + 30_000));
  await page.getByRole('button', { name: 'Confirmer' }).click();
  await page.waitForURL('**/gestion/acces');
  await page.context().storageState({ path: ADMIN_STATE });
  await browser.close();
}
