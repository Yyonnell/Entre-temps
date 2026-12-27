import { expect, test, type BrowserContext, type CDPSession, type Page } from '@playwright/test';
import { ADMIN_STATE } from './support';

/**
 * Sous-lot 1a+ : inscription d'une clé d'accès puis connexion par clé seule,
 * avec l'authentificateur virtuel WebAuthn de Chromium (empreinte simulée).
 * Les essais sur iPhone, Mac et Android réels se font en TEST.
 */

interface VirtualCredential {
  credentialId: string;
  isResidentCredential: boolean;
  rpId?: string;
  privateKey: string;
  userHandle?: string;
  signCount: number;
}

async function virtualAuthenticator(page: Page): Promise<{ cdp: CDPSession; authenticatorId: string }> {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2',
      transport: 'internal',
      hasResidentKey: true,
      hasUserVerification: true,
      isUserVerified: true,
      automaticPresenceSimulation: true,
    },
  });
  return { cdp, authenticatorId };
}

test.describe('clé d’accès administrateur', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', 'Authentificateur virtuel disponible seulement dans Chromium.');

  let fresh: BrowserContext | undefined;
  test.afterEach(async () => {
    await fresh?.close();
    fresh = undefined;
  });

  test('inscription puis connexion par clé seule, sans mot de passe ni code', async ({ browser, baseURL }, testInfo) => {
    // 1. Session confirmée par mot de passe + code (global-setup) : inscription autorisée.
    const adminContext = await browser.newContext({ storageState: ADMIN_STATE, baseURL });
    const admin = await adminContext.newPage();
    await admin.goto('/gestion/securite');
    const device = await virtualAuthenticator(admin);

    const name = `Clé e2e ${testInfo.project.name}`;
    await admin.getByLabel('Nom de la nouvelle clé').fill(name);
    await admin.getByRole('button', { name: 'Inscrire une clé sur cet appareil' }).click();
    await expect(admin.getByRole('status')).toContainText('inscrite');
    await expect(admin.getByTestId('passkey').filter({ hasText: name })).toBeVisible();

    const { credentials } = (await device.cdp.send('WebAuthn.getCredentials', { authenticatorId: device.authenticatorId })) as {
      credentials: VirtualCredential[];
    };
    expect(credentials).toHaveLength(1);
    expect(credentials[0].isResidentCredential).toBe(true);
    await adminContext.close();

    // 2. Nouvel appareil sans session, portant la même clé (passkey synchronisée).
    fresh = await browser.newContext({ baseURL });
    const page = await fresh.newPage();
    await page.goto('/gestion/login');
    const phone = await virtualAuthenticator(page);
    await phone.cdp.send('WebAuthn.addCredential', { authenticatorId: phone.authenticatorId, credential: credentials[0] });

    await page.getByRole('button', { name: 'Se connecter avec une clé d’accès' }).click();
    await page.waitForURL('**/gestion');
    await expect(page.getByRole('navigation', { name: 'Accès principaux' }).getByRole('link', { name: /^Collection/ })).toBeVisible();

    // 3. Confirmation récente par clé : autorisée pour les actions courantes.
    await page.goto('/gestion/confirmer?retour=securite');
    await page.getByRole('button', { name: 'Confirmer avec une clé d’accès' }).click();
    await page.waitForURL('**/gestion/securite');
    await expect(page.getByTestId('passkey').filter({ hasText: name })).toContainText('dernière utilisation');

    // 4. …mais pas pour inscrire une autre clé : mot de passe + code exigés.
    await page.getByRole('button', { name: 'Inscrire une clé sur cet appareil' }).click();
    await page.waitForURL('**/gestion/confirmer?retour=securite&fort=1');
    await expect(page.getByRole('button', { name: 'Confirmer avec une clé d’accès' })).toHaveCount(0);
    await expect(page.getByLabel('Code à 6 chiffres')).toBeVisible();
  });

  test('une clé inconnue ne connecte pas', async ({ browser, baseURL }) => {
    fresh = await browser.newContext({ baseURL });
    const page = await fresh.newPage();
    await page.goto('/gestion/login');
    await virtualAuthenticator(page); // aucune clé pour ce site

    await page.getByRole('button', { name: 'Se connecter avec une clé d’accès' }).click();
    await expect(page.locator('[data-passkey-error]')).not.toBeEmpty();
    await expect(page).toHaveURL(/\/gestion\/login$/);
  });
});
