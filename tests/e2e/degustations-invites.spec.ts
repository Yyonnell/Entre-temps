import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { readFileSync, rmSync } from 'node:fs';
import { ADMIN_STATE, artisan, carnetHome, suggest } from './support';

/**
 * Lot 6e-2 : un invité identifié rejoint une dégustation à l'aveugle par son lien dédié, apprécie un
 * verre sans en connaître l'identité, puis Lionel voit les résultats du groupe.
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

test.setTimeout(90_000);

test('dégustation organisée : rejoindre par le lien, apprécier à l’aveugle, résultats pour Lionel', async ({ browser, baseURL }, testInfo) => {
  rmSync('storage/logs/e2e-mail.log', { force: true });
  const title = `Aveugle ${testInfo.project.name} ${Date.now() % 100000}`;
  const token = randomBytes(32).toString('base64url');
  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'aveugle', 'status' => 'en_cours']);` +
      ` foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $i => $n) { $b = App\\Models\\Bottle::where('name', $n)->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => $i + 1]); }` +
      ` $e->links()->create(['token_hash' => App\\Services\\CardAccess::hash('${token}')]);`,
  );

  const email = `aveugle-${testInfo.project.name}@exemple.invalid`;
  const cardUrl = path(artisan('card:link', `E2E aveugle ${testInfo.project.name}`));
  const guest = await browser.newContext({ baseURL });
  const page = await guest.newPage();
  await page.goto(cardUrl);
  await expect(page.locator('article.bottle').first()).toBeVisible();

  // QR scanné (nouvel onglet), carte ouverte mais sans carnet : la dégustation s'ouvre directement, puis il s'identifie.
  const scan = async () => {
    const tab = await guest.newPage();
    await tab.goto(`/#degustation=${token}`);
    return tab;
  };
  let tab = await scan();
  await expect(tab.getByTestId('evenement').getByRole('heading', { name: title })).toBeVisible();
  await tab.getByRole('button', { name: '‹ Mon carnet' }).click();
  await carnetHome(tab);
  await expect(tab.getByRole('button', { name: /^Reprendre ma dégustation/ })).toBeVisible();
  await tab.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await tab.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await tab.getByLabel('Ton adresse e-mail').fill(email);
  await tab.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(tab.getByRole('status').filter({ hasText: 'Si l’adresse est valide' })).toBeVisible();
  await tab.close();
  const mail = await guest.newPage();
  await mail.goto(await lastLink(email));
  await expect(mail.locator('.carnet-who')).toBeVisible();
  await mail.close();

  // Le QR de la dégustation, une fois identifié : inscription et verres numérotés.
  tab = await scan();
  const event = tab.getByTestId('evenement');
  await expect(event.getByRole('heading', { name: title })).toBeVisible();
  const glasses = event.getByTestId('verre');
  await expect(event.getByRole('navigation', { name: 'Verres' }).getByRole('button')).toHaveCount(2);
  await expect(glasses).toHaveCount(1); // un verre à la fois
  await expect(glasses.first()).toContainText('Verre 1');
  await expect(event).not.toContainText('Glen d’Or');
  await expect(event).not.toContainText('Kumo');
  expect(tab.url()).not.toContain(token);
  await glasses.first().getByLabel('Ton appréciation').selectOption('5');
  await glasses.first().getByLabel('Commentaire').fill('Tourbé et doux');
  await glasses.first().getByRole('button', { name: 'Enregistrer' }).click();
  await expect(glasses.first().getByTestId('mon-avis')).toContainText('Tourbé et doux');
  const overflow = await tab.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);

  // Pendant l'aveugle, « Me conseiller » est suspendu sans rien dévoiler.
  await tab.getByRole('button', { name: 'Fermer la dégustation' }).click();
  await tab.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(tab.getByTestId('conseil-en-pause')).toBeVisible();
  await tab.getByRole('button', { name: 'Mon carnet' }).click();
  await tab.getByRole('button', { name: /^Reprendre ma dégustation/ }).first().click();
  await expect(event.getByRole('heading', { name: title })).toBeVisible();

  // Autre invité sur le même appareil, sans sortie préalable : plus rien de l'invité précédent.
  const other = `bis-${testInfo.project.name}@exemple.invalid`;
  const elsewhere = await browser.newContext({ baseURL });
  const ask = await elsewhere.newPage();
  await ask.goto(cardUrl);
  await ask.getByRole('button', { name: 'Mon carnet' }).click();
  await ask.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await ask.getByRole('button', { name: 'Mot de passe oublié ?' }).click();
  await ask.getByLabel('Ton adresse e-mail').fill(other);
  await ask.getByRole('button', { name: 'Recevoir mon lien' }).click();
  await expect(ask.getByRole('status').filter({ hasText: 'Si l’adresse est valide' })).toBeVisible();
  await elsewhere.close();
  const switchTab = await guest.newPage();
  await switchTab.goto(await lastLink(other));
  await expect(switchTab.locator('.carnet-who')).toContainText('b•••@exemple.invalid');
  await switchTab.close();
  await event.getByRole('button', { name: 'Actualiser' }).click();
  await expect(tab.locator('.carnet-who')).toContainText('b•••@exemple.invalid');
  await expect(tab.getByTestId('evenement')).toHaveCount(0);
  // Seule reste la participation commencée sans compte sur cet appareil, jamais reliée à l'invité précédent.
  await carnetHome(tab);
  const left = tab.getByRole('list', { name: 'En cours' }).getByRole('listitem').filter({ hasText: title });
  await expect(left).toHaveCount(1);
  await left.getByRole('button').click();
  await expect(event.getByTestId('sans-compte')).toBeVisible();
  await expect(glasses.first().getByLabel('Ton appréciation')).toHaveValue('');
  await expect(event).not.toContainText('Tourbé et doux');
  await guest.close();

  // Lionel voit l'appréciation du groupe, sans nom.
  const admin = await browser.newContext({ baseURL, storageState: ADMIN_STATE });
  const ap = await admin.newPage();
  await ap.goto('/gestion/degustations');
  await ap.getByRole('button', { name: title, exact: true }).click();
  const editor = ap.getByTestId('degustation-editeur');
  await expect(editor.getByTestId('degustation-participation')).toContainText('Participants et accès · 2');
  await expect(editor.getByTestId('degustation-resultats').first()).toContainText('1 note, moyenne 5,0 / 5');
  await expect(editor).not.toContainText(email);
  await admin.close();
  // Fin de la dégustation : les autres tests retrouvent « Me conseiller ».
  artisan('tinker', `--execute=App\\Models\\TastingEvent::where('title', '${title}')->update(['status' => 'terminee']);`);
});

test('« Me conseiller » se met en pause dès qu’une dégustation à l’aveugle démarre, carte déjà ouverte', async ({ page }, testInfo) => {
  const title = `Démarrage ${testInfo.project.name} ${Date.now() % 100000}`;
  await page.goto(path(artisan('card:link', `E2E démarrage ${testInfo.project.name}`)));
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(page.getByTestId('conseil-en-pause')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /conseiller/i })).toBeVisible();

  // Lionel démarre la dégustation après l'ouverture de la carte, sans rechargement côté invité.
  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'aveugle', 'status' => 'en_cours']);` +
      ` $b = App\\Models\\Bottle::where('name', 'Kumo Harmony')->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => 1]);`,
  );
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(page.getByTestId('conseil-en-pause')).toBeVisible();

  // Fin de la dégustation : retour des suggestions à l'ouverture suivante.
  artisan('tinker', `--execute=App\\Models\\TastingEvent::where('title', '${title}')->update(['status' => 'terminee']);`);
  await page.getByRole('button', { name: 'La carte' }).click();
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(page.getByTestId('conseil-en-pause')).toHaveCount(0);
  await suggest(page);
  await expect(page.locator('.advisor-results')).toBeVisible();
});

test('« Me conseiller » : vérification de la pause en échec, aucune suggestion puis reprise au réessai', async ({ page }, testInfo) => {
  await page.goto(path(artisan('card:link', `E2E échec ${testInfo.project.name}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  // Panne à l'entrée : les suggestions restent indisponibles, sans attendre le rafraîchissement du catalogue.
  await page.route('**/api/card/conseil', (route) => route.fulfill({ status: 503, body: '{}' }));
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await expect(page.getByTestId('conseil-indisponible')).toBeVisible();
  await expect(page.locator('.advisor-item')).toHaveCount(0);
  // Retour du service : « Réessayer » rétablit les suggestions.
  await page.unroute('**/api/card/conseil');
  await page.getByTestId('conseil-indisponible').getByRole('button', { name: 'Réessayer' }).click();
  await expect(page.getByTestId('conseil-indisponible')).toHaveCount(0);
  await suggest(page);
  await expect(page.locator('.advisor-item').first()).toBeVisible();
});

test('« Me conseiller » : un catalogue ancien arrivé après la vérification ne lève pas la pause', async ({ page }, testInfo) => {
  const title = `Inversion ${testInfo.project.name} ${Date.now() % 100000}`;
  await page.goto(path(artisan('card:link', `E2E inversion ${testInfo.project.name}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  // Catalogue « d'avant » (sans pause), renvoyé avec retard à la prochaine revalidation complète.
  const stale = await page.evaluate(() => fetch('/api/card/bottles', { headers: { Accept: 'application/json' } }).then((r) => r.text()));
  expect(JSON.parse(stale).advisor_paused).toBe(false);
  await page.route('**/api/card/bottles', async (route) => {
    await new Promise((r) => setTimeout(r, 1500));
    await route.fulfill({ status: 200, contentType: 'application/json', body: stale });
  });
  await page.getByRole('button', { name: 'Me conseiller' }).click();
  await suggest(page);
  await expect(page.locator('.advisor-item').first()).toBeVisible();

  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'aveugle', 'status' => 'en_cours']);` +
      ` $b = App\\Models\\Bottle::where('name', 'Kumo Harmony')->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => 1]);`,
  );
  // Retour au premier plan : catalogue complet (retardé, ancien) et vérification légère (récente) se chevauchent.
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  await expect(page.getByTestId('conseil-en-pause')).toBeVisible();
  await page.waitForTimeout(2500);
  await expect(page.getByTestId('conseil-en-pause')).toBeVisible();
  await expect(page.locator('.advisor-item')).toHaveCount(0);

  await page.unroute('**/api/card/bottles');
  artisan('tinker', `--execute=App\\Models\\TastingEvent::where('title', '${title}')->update(['status' => 'terminee']);`);
});
