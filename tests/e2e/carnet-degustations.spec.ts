import { expect, test, type Page } from '@playwright/test';
import { readFileSync, rmSync } from 'node:fs';
import { artisan, carnetPage } from './support';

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

  // 1. Sans compte : la dégustation est gardée sur l'appareil, sans écran d'identification.
  let fiche = await openGlen(page);
  let zone = fiche.locator('.notebook-zone');
  await zone.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone.getByLabel('Commentaire (facultatif)').fill('Belle découverte au coin du feu');
  await zone.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(zone.getByRole('status')).toContainText('gardée sur cet appareil');
  await expect(zone.locator('.notebook-mine')).toContainText('Dégusté · Sans évaluation');
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await page.getByTestId('proposer-sauvegarde').getByRole('button', { name: 'Sauvegarder mes dégustations' }).click();
  await page.locator('.carnet').getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await page.locator('.carnet').getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await page.locator('.carnet').getByLabel('Ton adresse e-mail').fill(email);
  await page.locator('.carnet').getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(page.locator('.carnet').getByRole('status')).toContainText('Si l’adresse est valide');

  // Le lien est ouvert dans un autre onglet du même navigateur : la dégustation rejoint le carnet.
  const tab = await context.newPage();
  await tab.goto(await lastLink(email));
  await expect(tab.locator('.carnet-who')).toContainText('d•••@exemple.invalid');
  await carnetPage(tab, 'Mes dégustations');
  await expect(tab.getByTestId('carnet-tasting')).toHaveCount(1);
  await tab.close();
  await page.goto('/');
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  await expect(page.locator('.carnet-who')).toBeVisible();
  await carnetPage(page, 'Mes dégustations');
  await expect(page.getByTestId('carnet-local')).toHaveCount(0);
  fiche = await openGlen(page);
  zone = fiche.locator('.notebook-zone');

  // 2. Favori.
  await zone.getByRole('button', { name: '♡ Ajouter aux favoris' }).click();
  await expect(zone.getByRole('button', { name: '♥ Favori' })).toHaveAttribute('aria-pressed', 'true');
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();

  // 3. Carnet : l'avis manquant est complété.
  await carnetPage(page, 'Mes favoris');
  await expect(page.getByTestId('carnet-favorite')).toContainText('Glen d’Or');
  await page.goBack();
  await expect(page.locator('.carnet-who')).toBeVisible();
  await carnetPage(page, 'Mes dégustations');
  const carnet = page.locator('.carnet');
  const entry = carnet.getByTestId('carnet-tasting');
  await expect(entry).toHaveCount(1);
  await expect(entry).toContainText('Dégusté · Sans évaluation');
  await expect(entry).toContainText('Belle découverte au coin du feu');
  await entry.getByRole('button', { name: 'Compléter mon avis' }).click();
  await entry.getByText('Très apprécié').click();
  await entry.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(entry).toContainText('Très apprécié');

  // 4. Second avis sur la même référence : distinct, l'ancien n'est pas écrasé. La première réponse
  //    se perd (enregistrée par le serveur, jamais reçue) : la relance garde la même clé, sans doublon.
  fiche = await openGlen(page);
  const zone2 = fiche.locator('.notebook-zone');
  await zone2.getByRole('button', { name: 'J’ai dégusté' }).click();
  await zone2.getByText('Coup de cœur').click();
  let lost = false;
  await page.route('**/api/card/moi/carnet/degustations', async (route) => {
    if (lost || route.request().method() !== 'POST') return route.continue();
    lost = true;
    await route.fetch();
    await route.abort('connectionreset');
  });
  await zone2.getByRole('button', { name: 'Enregistrer dans mon carnet' }).click();
  await expect(zone2.getByRole('status')).toContainText('L’action a échoué');
  await zone2.getByRole('button', { name: 'Enregistrer dans mon carnet' }).click();
  await expect(zone2.getByRole('status')).toContainText('Dégustation ajoutée');
  await page.unroute('**/api/card/moi/carnet/degustations');
  await expect(fiche.locator('.notebook-mine li')).toHaveCount(2);
  await fiche.getByRole('button', { name: 'Fermer la fiche' }).click();
  await page.getByRole('button', { name: 'Mon carnet' }).click();
  // La rubrique rouvre la page quittée.
  await expect(carnet.getByTestId('carnet-tasting')).toHaveCount(2);
  await carnet.getByRole('button', { name: 'Coups de cœur' }).click();
  await expect(carnet.getByTestId('carnet-tasting')).toHaveCount(2); // favori + coup de cœur
  await carnet.getByLabel('Rechercher dans mon carnet').fill('kumo');
  await expect(carnet.getByText('Aucune dégustation ne correspond.')).toBeVisible();
  await carnet.getByLabel('Rechercher dans mon carnet').fill('');

  // 5. Deux onglets : un autre carnet est ouvert dans le second ; le premier ne peut plus rien
  //    écrire au nom de l'ancien invité et n'affiche jamais ses données à côté du nouveau.
  const second = await context.newPage();
  await second.goto(cardUrl);
  await carnetPage(second, 'Réglages');
  await second.locator('.carnet').getByRole('button', { name: 'Quitter mon carnet sur cet appareil' }).click();
  const other = `autre-${testInfo.project.name}@exemple.invalid`;
  await second.locator('.carnet').getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await second.locator('.carnet').getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await second.locator('.carnet').getByLabel('Ton adresse e-mail').fill(other);
  await second.locator('.carnet').getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(second.locator('.carnet').getByRole('status')).toContainText('Si l’adresse est valide');
  await second.goto('about:blank');
  await second.goto(await lastLink(other));
  await expect(second.locator('.carnet-who')).toContainText('a•••@exemple.invalid');
  await expect(second.locator('.carnet')).toContainText('Aucune dégustation');

  // Le premier onglet affiche encore l'ancien carnet : sa tentative d'écriture est refusée.
  page.once('dialog', (d) => void d.accept());
  await carnet.getByTestId('carnet-tasting').first().getByRole('button', { name: 'Supprimer' }).click();
  await expect(page.locator('.carnet-who')).toContainText('a•••@exemple.invalid');
  await expect(page.locator('.carnet')).toContainText('Aucune dégustation');
  await expect(page.locator('.carnet')).not.toContainText('Belle découverte');

  // 6. Effacement depuis un onglet périmé : le second onglet rouvre le premier carnet ; le premier
  //    onglet, qui affiche encore « autre », demande l'effacement : refusé, rien n'est effacé.
  await carnetPage(second, 'Réglages');
  await second.locator('.carnet').getByRole('button', { name: 'Quitter mon carnet sur cet appareil' }).click();
  await second.locator('.carnet').getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await second.locator('.carnet').getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await second.locator('.carnet').getByLabel('Ton adresse e-mail').fill(email);
  await second.locator('.carnet').getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(second.locator('.carnet').getByRole('status')).toContainText('Si l’adresse est valide');
  await second.goto('about:blank');
  await second.goto(await lastLink(email));
  await expect(second.locator('.carnet-who')).toContainText('d•••@exemple.invalid');

  await carnetPage(page, 'Réglages');
  page.once('dialog', (d) => void d.accept());
  await page.locator('.carnet').getByRole('button', { name: 'Effacer mon carnet et mon adresse' }).click();
  await expect(page.locator('.toast')).toContainText('Un autre carnet a été ouvert dans ce navigateur');
  // Le premier onglet se recale sur l'invité réellement connecté, dont le carnet est intact.
  await expect(page.locator('.carnet-who')).toContainText('d•••@exemple.invalid');
  await carnetPage(page, 'Mes dégustations');
  await expect(page.getByTestId('carnet-tasting')).toHaveCount(2);

  await carnetPage(second, 'Réglages');
  await second.locator('.carnet').getByRole('button', { name: 'Quitter mon carnet sur cet appareil' }).click();
  await second.goto('about:blank');
  await second.locator('body').evaluate(() => undefined);
  await second.close();
  await context.close();
});
