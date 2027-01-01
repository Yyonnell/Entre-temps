import { expect, test, type Page } from '@playwright/test';
import { readFileSync, rmSync } from 'node:fs';
import { artisan, carnetPage } from './support';

/**
 * Lot 3b : identité invitée de Mon carnet. Lien personnel lu dans l'e-mail simulé (journal e2e),
 * ouverture sur un nouvel appareil sans accès à la carte,
 * mot de passe choisi juste après le lien (lot 3f), connexion par e-mail et mot de passe, sortie et effacement.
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

test('mon carnet : lien e-mail sur un nouvel appareil, mot de passe, sortie et effacement', async ({ browser, baseURL }, testInfo) => {
  const email = `invite-${testInfo.project.name}@exemple.invalid`;
  rmSync('storage/logs/e2e-mail.log', { force: true });
  const cardUrl = path(artisan('card:link', `E2E carnet ${testInfo.project.name}`));

  // 1. Sur la carte, la demande de lien reçoit une réponse neutre.
  const first = await browser.newContext({ baseURL });
  const page = await first.newPage();
  await page.goto(cardUrl);
  await expect(page.locator('article.bottle')).toHaveCount(8);
  let carnet = await openCarnet(page);
  await carnet.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await carnet.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await carnet.getByLabel('Ton adresse e-mail').fill(email);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  await first.close();

  // 2. Nouvel appareil sans accès à la carte : le carnet est reconnu, la carte reste fermée.
  const link = await lastLink(email);
  expect(link).toMatch(/^\/#carnet=[A-Za-z0-9_-]{43}$/);
  const device = await browser.newContext({ baseURL });
  const phone = await device.newPage();
  await open(phone, link);
  await expect(phone.getByRole('alert')).toContainText('Ton carnet est reconnu sur cet appareil');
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

  // 4. Mot de passe : proposé juste après le lien, puis connexion par e-mail et mot de passe (pas de passkey).
  await open(phone, cardUrl);
  carnet = await openCarnet(phone);
  await expect(carnet.getByRole('heading', { name: 'Choisis ton mot de passe' })).toBeVisible();
  await carnet.getByLabel('Nouveau mot de passe (10 caractères au moins)').fill('secret-de-test-e2e');
  await carnet.getByLabel('Afficher le mot de passe').check();
  await expect(carnet.getByLabel('Nouveau mot de passe (10 caractères au moins)')).toHaveAttribute('type', 'text');
  await carnet.getByRole('button', { name: 'Enregistrer le mot de passe' }).click();
  await expect(phone.locator('.toast')).toContainText('Mot de passe enregistré');
  await carnetPage(phone, 'Mes paramètres');
  await expect(carnet.getByText('Modifier mon mot de passe')).toBeVisible();
  await carnet.getByText('Qui voit mes informations ?').click();
  await expect(phone.getByText(/empreinte|Face ID|appareils reconnus/)).toHaveCount(0);

  await expect(carnet.getByTestId('carnet-visible-hotes')).toContainText('ce que tu consultes sur la carte n’est pas suivi');
  await carnet.getByRole('button', { name: 'Me déconnecter de cet appareil' }).click();
  await carnet.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await carnet.getByLabel('Ton adresse e-mail').fill(email);
  await carnet.getByLabel('Mot de passe', { exact: true }).fill('mauvais-secret');
  await carnet.getByRole('button', { name: 'Me connecter' }).click();
  await expect(carnet.getByRole('alert')).toContainText('Adresse e-mail ou mot de passe incorrect');
  await carnet.getByLabel('Mot de passe', { exact: true }).fill('secret-de-test-e2e');
  await carnet.getByRole('button', { name: 'Me connecter' }).click();
  await expect(carnet.locator('.carnet-who')).toContainText('Carnet de i•••@exemple.invalid');

  // Connexion récente avec le mot de passe : un seul champ pour en changer (décision 0066).
  await carnetPage(phone, 'Mes paramètres');
  await carnet.getByText('Modifier mon mot de passe').click();
  await expect(carnet.getByLabel('Nouveau mot de passe (10 caractères au moins)')).toBeVisible();
  await expect(carnet.getByLabel('Mot de passe actuel')).toHaveCount(0);

  // 5. Effacement : adresse et mot de passe supprimés, la carte reste ouverte.
  await carnetPage(phone, 'Mes paramètres');
  phone.once('dialog', (d) => void d.accept());
  await carnet.getByRole('button', { name: 'Effacer mon carnet et mon adresse' }).click();
  await expect(carnet.getByRole('form', { name: 'Créer mon carnet' })).toBeVisible();
  await expect(phone.locator('.toast')).toContainText('effacés');
  await phone.getByRole('button', { name: 'La carte' }).click();
  await expect(phone.locator('article.bottle')).toHaveCount(8);
  await device.close();
});
