import { expect, test, type Page } from '@playwright/test';
import { readFileSync, rmSync } from 'node:fs';
import { artisan } from './support';

/**
 * Lot 3b : identité invitée de Mon carnet. Lien personnel lu dans l'e-mail simulé (journal e2e),
 * ouverture sur un nouvel appareil sans accès à la carte,
 * appareil reconnu par l'authentificateur virtuel de Chromium, sortie et effacement.
 */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');

/** Ouverture d'un lien comme depuis une autre application (chargement complet, pas un simple changement de fragment). */
async function open(page: Page, url: string) {
  await page.goto('about:blank');
  await page.goto(url);
}

/** Dernier lien Mon carnet envoyé à cette adresse, lu dans le journal des e-mails e2e. */
async function lastLink(email: string): Promise<string> {
  let found: string | null = null;
  await expect
    .poll(() => {
      const log = readFileSync('storage/logs/e2e-mail.log', { encoding: 'utf8', flag: 'a+' });
      const blocks = log.split(/\[\d{4}-\d{2}-\d{2}[^\]]*\]/).filter((b) => b.includes(`To: ${email}`));
      const match = blocks.at(-1)?.match(/#carnet=([A-Za-z0-9_-]{43})/);
      found = match ? `/#carnet=${match[1]}` : null;
      return found;
    })
    .not.toBeNull();
  return found!;
}

async function openCarnet(page: Page) {
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  return page.locator('.carnet');
}

test.setTimeout(60_000);

test('mon carnet : lien e-mail sur un nouvel appareil, appareil reconnu, sortie et effacement', async ({ browser, baseURL, browserName }, testInfo) => {
  const email = `invite-${testInfo.project.name}@exemple.invalid`;
  rmSync('storage/logs/e2e-mail.log', { force: true });
  const cardUrl = path(artisan('card:link', `E2E carnet ${testInfo.project.name}`));

  // 1. Sur la carte, la demande de lien reçoit une réponse neutre.
  const first = await browser.newContext({ baseURL });
  const page = await first.newPage();
  await page.goto(cardUrl);
  await expect(page.locator('article.bottle')).toHaveCount(8);
  let carnet = await openCarnet(page);
  await carnet.getByLabel('Votre adresse e-mail').fill(email);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  await first.close();

  // 2. Nouvel appareil sans accès à la carte : le carnet est reconnu, la carte reste fermée.
  const link = await lastLink(email);
  expect(link).toMatch(/^\/#carnet=[A-Za-z0-9_-]{43}$/);
  const device = await browser.newContext({ baseURL });
  const phone = await device.newPage();
  await open(phone, link);
  await expect(phone.getByRole('alert')).toContainText('Votre carnet est reconnu sur cet appareil');
  await expect(phone.locator('article.bottle')).toHaveCount(0);
  expect(phone.url()).not.toContain('carnet=');

  // 3. Avec le lien de la carte, le carnet est retrouvé ; l'adresse est masquée.
  await open(phone, cardUrl);
  await expect(phone.locator('article.bottle')).toHaveCount(8);
  carnet = await openCarnet(phone);
  await expect(carnet.locator('.carnet-who')).toContainText(`Carnet de i•••@exemple.invalid`);

  // Le lien ne sert qu'une fois.
  await open(phone, link);
  await expect(phone.getByRole('alert').first()).toContainText('n’est plus valable');

  // 4. Appareil reconnu (Chromium : authentificateur virtuel), puis retour par empreinte.
  if (browserName === 'chromium') {
    await open(phone, cardUrl);
    const cdp = await device.newCDPSession(phone);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator', {
      options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
    });
    carnet = await openCarnet(phone);
    await carnet.getByLabel('Nom de cet appareil').fill(`Téléphone ${testInfo.project.name}`);
    await carnet.getByRole('button', { name: 'Reconnaître cet appareil' }).click();
    await expect(carnet.getByTestId('carnet-device')).toContainText(`Téléphone ${testInfo.project.name}`);

    await carnet.getByRole('button', { name: 'Quitter mon carnet sur cet appareil' }).click();
    await expect(carnet.getByRole('button', { name: 'Recevoir mon lien' })).toBeVisible();
    await carnet.getByRole('button', { name: 'Utiliser l’empreinte ou Face ID de cet appareil' }).click();
    await expect(carnet.locator('.carnet-who')).toContainText('Carnet de i•••@exemple.invalid');
  }

  // 5. Effacement : adresse et appareils supprimés, la carte reste ouverte.
  if (browserName !== 'chromium') {
    // Après la réutilisation refusée du lien, la page est rechargée : Mon carnet est rouvert.
    await open(phone, cardUrl);
    carnet = await openCarnet(phone);
    await expect(carnet.locator('.carnet-who')).toBeVisible();
  }
  phone.once('dialog', (d) => void d.accept());
  await carnet.getByRole('button', { name: 'Effacer mon carnet et mon adresse' }).click();
  await expect(carnet.getByRole('button', { name: 'Recevoir mon lien' })).toBeVisible();
  await expect(carnet.getByRole('alert')).toContainText('effacés');
  await phone.getByRole('button', { name: 'La carte' }).click();
  await expect(phone.locator('article.bottle')).toHaveCount(8);
  await device.close();
});
