import { expect, test, type Page } from '@playwright/test';
import { readFileSync, rmSync } from 'node:fs';
import { artisan } from './support';

/**
 * Lot 3c : « J'ai dégusté » depuis la fiche (identification proposée à l'enregistrement, saisie
 * conservée), carnet chronologique, avis complété puis second avis distinct, favori, isolation.
 */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');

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

async function openGlen(page: Page) {
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.locator('article.bottle').filter({ hasText: 'Glen d’Or' }).getByRole('button').first().click();
  const fiche = page.getByRole('dialog');
  await expect(fiche).toBeVisible();
  return fiche;
}

test.setTimeout(90_000);

test('mon carnet : dégusté sans avis, identification sans perte, avis complété, second avis, favori, isolation', async ({ browser, baseURL }, testInfo) => {
  rmSync('storage/logs/e2e-mail.log', { force: true });
  const email = `degustation-${testInfo.project.name}@exemple.invalid`;
  const cardUrl = path(artisan('card:link', `E2E dégustations ${testInfo.project.name}`));
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(cardUrl);
  await expect(page.locator('article.bottle')).toHaveCount(8);

  // 1. Non identifié : la saisie est gardée pendant l'identification par lien e-mail.
  let fiche = await openGlen(page);
  const zone = fiche.locator('.notebook-zone');
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByLabel('Commentaire (facultatif)').fill('Belle découverte au coin du feu');
  await zone.getByRole('button', { name: 'Enregistrer dans mon carnet' }).click();
  await expect(zone.getByText('Votre saisie est conservée.')).toBeVisible();
  await zone.getByLabel('Votre adresse e-mail').fill(email);
  await zone.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(zone.getByRole('status')).toContainText('Si l’adresse est valide');

  // Le lien est ouvert dans un autre onglet du même navigateur, puis l'invité revient sur la fiche.
  const tab = await context.newPage();
  await tab.goto(await lastLink(email));
  // Même navigateur, carte déjà ouverte : le carnet s'affiche directement.
  await expect(tab.locator('.carnet-who')).toContainText('d•••@exemple.invalid');
  await tab.close();
  await zone.getByRole('button', { name: 'Enregistrer maintenant' }).click();
  await expect(zone.getByRole('status')).toContainText('Dégustation ajoutée');
  await expect(zone.locator('.notebook-mine')).toContainText('Dégusté · Sans évaluation');

  // 2. Favori.
  await zone.getByRole('button', { name: '♡ Ajouter aux favoris' }).click();
  await expect(zone.getByRole('button', { name: '♥ Favori' })).toHaveAttribute('aria-pressed', 'true');
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();

  // 3. Carnet : l'avis manquant est complété.
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  const carnet = page.locator('.carnet');
  const entry = carnet.getByTestId('carnet-tasting');
  await expect(entry).toHaveCount(1);
  await expect(entry).toContainText('Dégusté · Sans évaluation');
  await expect(entry).toContainText('Belle découverte au coin du feu');
  await entry.getByRole('button', { name: 'Compléter mon avis' }).click();
  await entry.getByText('Très apprécié').click();
  await entry.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(entry).toContainText('Très apprécié');
  await expect(carnet.locator('.carnet-favorites')).toContainText('Glen d’Or');

  // 4. Second avis sur la même référence : distinct, l'ancien n'est pas écrasé.
  fiche = await openGlen(page);
  await fiche.locator('.notebook-zone').getByRole('button', { name: 'J’ai dégusté' }).click();
  await fiche.locator('.notebook-zone').getByText('Coup de cœur').click();
  await fiche.locator('.notebook-zone').getByRole('button', { name: 'Enregistrer dans mon carnet' }).click();
  await expect(fiche.locator('.notebook-mine li')).toHaveCount(2);
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(carnet.getByTestId('carnet-tasting')).toHaveCount(2);
  await carnet.getByRole('button', { name: 'Coups de cœur' }).click();
  await expect(carnet.getByTestId('carnet-tasting')).toHaveCount(2); // favori + coup de cœur
  await carnet.getByLabel('Rechercher dans mon carnet').fill('kumo');
  await expect(carnet.getByText('Aucune dégustation ne correspond.')).toBeVisible();
  await carnet.getByLabel('Rechercher dans mon carnet').fill('');

  // 5. Un autre invité sur le même appareil ne voit rien du carnet précédent.
  await carnet.getByRole('button', { name: 'Quitter mon carnet sur cet appareil' }).click();
  await expect(carnet.getByRole('button', { name: 'Recevoir mon lien' })).toBeVisible();
  const other = `autre-${testInfo.project.name}@exemple.invalid`;
  await carnet.getByLabel('Votre adresse e-mail').fill(other);
  await carnet.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(carnet.getByRole('status')).toContainText('Si l’adresse est valide');
  await page.goto('about:blank');
  await page.goto(await lastLink(other));
  await expect(page.locator('.carnet-who')).toContainText('a•••@exemple.invalid');
  await page.goto('about:blank');
  await page.goto(cardUrl);
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(page.locator('.carnet-who')).toContainText('a•••@exemple.invalid');
  await expect(page.locator('.carnet')).toContainText('Votre carnet est vide');
  await expect(page.locator('.carnet')).not.toContainText('Belle découverte');
  await context.close();
});
