import { expect, test, type Page } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { ADMIN_STATE, artisan, carnetHome, carnetPage } from './support';

/** Décisions 0062 et 0063 : un seul scan, sans carte ni compte ; accès coupé par l'hôte ; invités et parcours au choix. */
const path = (url: string) => url.replace(/^https?:\/\/[^/]+/, '');
const noOverflow = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);

function createEvent(title: string, token: string) {
  artisan(
    'tinker',
    `--execute=$e = App\\Models\\TastingEvent::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'title' => '${title}', 'mode' => 'progressive', 'status' => 'en_cours']);` +
      ` foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $i => $n) { $b = App\\Models\\Bottle::where('name', $n)->first(); $e->items()->create(['bottle_id' => $b->id, 'bottle_name' => $b->name, 'position' => $i + 1]); }` +
      ` $e->links()->create(['token_hash' => App\\Services\\CardAccess::hash('${token}')]);`,
  );
}
const finish = (title: string) => 
  artisan('tinker', `--execute=$e = App\\Models\\TastingEvent::where('title', '${title}')->first(); $e->update(['status' => 'terminee']); $e->items()->update(['revealed_at' => now()]);`);

test.setTimeout(120_000);

test('un seul scan sur un téléphone neuf : apprécier, recharger, puis enregistrer dans Mon carnet', async ({ browser, baseURL }, testInfo) => {
  const title = `Scan ${testInfo.project.name} ${Date.now() % 100000}`;
  const token = randomBytes(32).toString('base64url');
  createEvent(title, token);
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();
  await page.goto(`/#degustation=${token}`);
  const event = page.getByTestId('evenement');
  await expect(event.getByRole('heading', { name: title })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Rubriques' })).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText('Glen d’Or');
  expect(page.url()).not.toContain(token);
  expect(await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }))).not.toContain(token);
  await event.getByLabel('Ton prénom pour ton hôte').fill('Camille');
  await event.getByRole('button', { name: 'Valider' }).click();
  await expect(event.getByRole('status')).toHaveText('Prénom enregistré.');
  const glass = event.getByTestId('verre').first();
  await glass.getByLabel('Ton appréciation').selectOption('5');
  await glass.getByLabel('Commentaire').fill('Miel et fumée');
  await glass.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(event.getByRole('button', { name: 'Actualiser' })).toBeEnabled();
  await noOverflow(page);
  await page.screenshot({ path: `storage/e2e-results/degustation-seule-${testInfo.project.name}.png`, fullPage: true });

  // Avis commencé sur le verre suivant, page rechargée : la saisie revient, sans avoir été envoyée (décision 0073).
  const pending = event.getByTestId('verre');
  const glasses = event.getByRole('navigation', { name: 'Verres' }).getByRole('button');
  await glasses.nth(1).click();
  await expect(pending.getByText('Verre 2', { exact: true })).toBeVisible();
  await pending.getByLabel('Commentaire').fill('Pas fini');
  await page.reload();
  await expect(pending.getByLabel('Commentaire')).toHaveValue('Pas fini');
  await pending.getByLabel('Commentaire').fill('');

  await page.reload();
  await expect(event.getByRole('heading', { name: title })).toBeVisible();
  // Le premier verre à évaluer est ouvert ; celui qui l'est déjà se relit et se modifie d'un geste.
  await glasses.nth(0).click();
  await expect(glass.getByTestId('mon-avis')).toContainText('Miel et fumée');
  await glass.getByRole('button', { name: 'Modifier mon avis' }).click();
  await expect(glass.getByLabel('Ton appréciation')).toHaveValue('5');
  await expect(page.getByTestId('enregistrer-degustation')).toHaveCount(0);

  finish(title);
  await event.getByRole('button', { name: 'Actualiser' }).click();
  await expect(glass).toContainText('Glen d’Or');
  await expect(glass.getByTestId('resultats')).toContainText('1 note');
  await page.getByRole('button', { name: 'Enregistrer cette dégustation dans Mon carnet' }).click();
  await page.screenshot({ path: `storage/e2e-results/degustation-enregistrer-${testInfo.project.name}.png`, fullPage: true });
  const email = `scan-${testInfo.project.name}-${Date.now()}@exemple.invalid`;
  const form = page.getByRole('form', { name: 'Créer mon carnet' });
  await form.getByLabel('Prénom').fill('Camille');
  await form.getByLabel('E-mail').fill(email);
  await form.getByLabel('Mot de passe (10').fill('souvenirs-de-cave');
  await form.getByLabel('Confirmation').fill('souvenirs-de-cave');
  await form.getByRole('button', { name: 'Créer mon carnet' }).click();
  await expect(event.getByRole('status')).toHaveText('Cette dégustation est dans ton carnet.');
  await expect(page.getByText('Carnet de Camille')).toBeVisible();

  // La carte s'ouvre ensuite avec son propre lien ; le souvenir est unique et privé.
  await page.goto('about:blank');
  await page.goto(path(artisan('card:link', `E2E scan ${testInfo.project.name}`)));
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await carnetPage(page, 'Mes dégustations');
  const entries = page.getByTestId('carnet-tasting');
  await expect(entries).toHaveCount(2);
  await expect(entries.filter({ hasText: 'Miel et fumée' })).toContainText('Privé', { ignoreCase: true });

  // Décision 0067 : le verre servi sans avis attend « À évaluer » ; l'entrée d'origine est complétée, sans doublon.
  // Retours du 29.12 : les filtres restent sur une ligne, sans débordement, même sur un petit écran.
  const size = page.viewportSize();
  for (const width of [320, size?.width ?? 390]) {
    await page.setViewportSize({ width, height: size?.height ?? 800 });
    const boxes = await page.getByRole('group', { name: 'Type de dégustation' }).getByRole('button').evaluateAll((els) => els.map((e) => e.getBoundingClientRect()).map((b) => ({ y: b.y, h: b.height, right: b.right })));
    expect(boxes).toHaveLength(3);
    expect(new Set(boxes.map((b) => Math.round(b.y))).size).toBe(1);
    expect(Math.min(...boxes.map((b) => b.h))).toBeGreaterThanOrEqual(44);
    expect(Math.max(...boxes.map((b) => b.right))).toBeLessThanOrEqual(width);
  }
  await page.getByRole('button', { name: 'À évaluer (1)' }).click();
  await expect(entries).toHaveCount(1);
  await expect(entries).toContainText('Kumo Harmony');
  // Une carte par soirée : le titre est porté par elle, ouverte par le filtre.
  await expect(page.getByTestId('carnet-soiree')).toContainText(title);
  await entries.getByRole('button', { name: 'Évaluer' }).click();
  await entries.getByText('Intensités perçues').click();
  await entries.getByRole('radiogroup', { name: 'Fumé' }).getByRole('radio', { name: 'Absent' }).check();
  await entries.getByRole('radiogroup', { name: 'Boisé' }).getByRole('radio', { name: 'Marqué', exact: true }).check();
  await entries.getByRole('radiogroup', { name: 'Fruité' }).getByRole('radio', { name: 'Moyen' }).check();
  await entries.getByRole('button', { name: 'Effacer Fruité' }).click();
  await expect(entries.getByRole('radiogroup', { name: 'Fruité' })).toContainText('Non renseigné');
  await noOverflow(page);
  await page.screenshot({ path: `storage/e2e-results/echelles-${testInfo.project.name}.png`, fullPage: true });
  await expect(page.getByLabel('Montrer à mes hôtes')).toHaveCount(0);
  await expect(entries.getByTestId('visibilite-avis')).toHaveText('Ton évaluation sera visible par les hôtes, jamais par les autres invités.');
  await entries.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(entries).toHaveCount(2);
  const kumo = entries.filter({ hasText: 'Kumo Harmony' });
  await expect(kumo).toContainText('Perçu : Boisé marqué · Fumé absent');
  await expect(kumo).toContainText('Dégusté · Sans évaluation');
  await expect(kumo).not.toContainText('Privé');
  await expect(kumo).toBeVisible();
  await page.getByRole('button', { name: 'Individuelles' }).click();
  await expect(page.getByText('Aucune dégustation ne correspond.')).toBeVisible();
  await page.getByRole('button', { name: 'Toutes' }).click();
  await page.screenshot({ path: `storage/e2e-results/carnet-soiree-${testInfo.project.name}.png`, fullPage: true });
  // Suivie sans compte, son bilan se retrouve depuis cet appareil, sans être relié au carnet.
  // Réseau lent : une attente, jamais l'ancienne liste ; puis la fenêtre, au-dessus du carnet resté en place.
  await page.route('**/degustations-organisees*', async (r) => {
    await new Promise((ok) => setTimeout(ok, 600));
    await r.continue();
  });
  const evening = page.getByTestId('carnet-soiree');
  const see = evening.getByRole('button', { name: 'Voir la dégustation' });
  const unfolded = await evening.evaluate((d: HTMLDetailsElement) => d.open);
  const window_ = page.getByTestId('fenetre-degustation');
  // Au milieu : sous la barre du bas, le clic ferait défiler la page après la mesure.
  await see.evaluate((b) => b.scrollIntoView({ block: 'center' }));
  const place = await page.evaluate(() => window.scrollY);
  await see.click();
  await expect(window_.getByRole('status')).toHaveText('Ouverture de la dégustation…');
  await expect(event.getByRole('heading', { name: title })).toBeVisible();
  await expect(event.getByTestId('sans-compte')).toBeVisible();
  await page.unroute('**/degustations-organisees*');
  // Fermeture, puis retour du téléphone : même soirée dépliée, même hauteur, focus rendu au bouton.
  for (const leave of [() => window_.getByRole('button', { name: '‹ Mes dégustations' }).click(), () => page.goBack()]) {
    await leave();
    await expect(window_).toBeHidden();
    await expect(see).toBeVisible();
    await expect(see).toBeFocused();
    expect(await evening.evaluate((d: HTMLDetailsElement) => d.open)).toBe(unfolded);
    expect(Math.abs((await page.evaluate(() => window.scrollY)) - place)).toBeLessThan(3);
    await see.click();
    await expect(event.getByRole('heading', { name: title })).toBeVisible();
  }
  // Un rechargement la rouvre ; fermée, elle ne revient plus d'elle-même.
  await page.reload();
  await expect(event.getByRole('heading', { name: title })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(window_).toBeHidden();
  await page.reload();
  await expect(page.locator('article.bottle').first()).toBeVisible();
  await expect(window_).toHaveCount(0);

  // Autre dégustation suivie sans compte, puis carnet ouvert : elle reste celle de l'appareil jusqu'à ce qu'on l'enregistre.
  const second = `Partagée ${testInfo.project.name} ${Date.now() % 100000}`;
  const secondToken = randomBytes(32).toString('base64url');
  createEvent(second, secondToken);
  const tablet = await browser.newContext({ baseURL });
  const shared = await tablet.newPage();
  await shared.goto(`/#degustation=${secondToken}`);
  const local = shared.getByTestId('evenement');
  await local.getByTestId('verre').first().getByLabel('Ton appréciation').selectOption('4');
  await local.getByTestId('verre').first().getByRole('button', { name: 'Enregistrer' }).click();
  await expect(local.getByRole('button', { name: 'Actualiser' })).toBeEnabled();
  await shared.goto('about:blank');
  await shared.goto(path(artisan('card:link', `E2E partage ${testInfo.project.name}`)));
  await expect(local.getByRole('heading', { name: second })).toBeVisible();
  await shared.getByRole('button', { name: '‹ Mon carnet' }).click();
  await carnetHome(shared);
  await shared.getByRole('button', { name: 'J’ai déjà un carnet' }).click();
  await shared.getByLabel('Ton adresse e-mail').fill(email);
  await shared.getByLabel('Mot de passe', { exact: true }).fill('souvenirs-de-cave');
  await shared.locator('.carnet').getByRole('button', { name: 'Me connecter' }).click();
  await expect(shared.locator('.carnet-who')).toBeVisible();
  await carnetHome(shared);
  await shared.getByRole('button', { name: /^Reprendre ma dégustation/ }).click();
  await expect(local.getByRole('heading', { name: second })).toBeVisible();
  finish(second);
  await expect(local.getByRole('heading', { name: second })).toBeVisible();
  await local.getByRole('button', { name: 'Actualiser' }).click();
  await expect(local.getByTestId('sans-compte')).toBeVisible();
  await noOverflow(shared);
  await shared.screenshot({ path: `storage/e2e-results/degustation-appareil-partage-${testInfo.project.name}.png`, fullPage: true });
  await local.getByRole('button', { name: 'Enregistrer cette dégustation dans Mon carnet' }).click();
  await expect(local.getByRole('status')).toHaveText('Cette dégustation est dans ton carnet.');
  await expect(local.getByTestId('sans-compte')).toBeVisible();
  await tablet.close();
  await context.close();
});

test('l’hôte choisit ses invités, compose avec leurs profils, puis coupe l’accès d’une personne ou de tous', async ({ browser, baseURL }, testInfo) => {
  const mark = `${testInfo.project.name}${Date.now() % 100000}`;
  const title = `Invitation ${mark}`;
  const email = `invitee-${mark}@exemple.invalid`;
  artisan(
    'tinker',
    `--execute=$g = App\\Models\\Guest::create(['uuid' => (string) Illuminate\\Support\\Str::uuid(), 'email' => '${email}', 'first_name' => 'Zoé${mark}']);` +
      ` $g->profile()->create(['enabled' => true, 'shared' => true]); $g->credential()->create(['password' => Illuminate\\Support\\Facades\\Hash::make('secret-de-test-e2e')]);`,
  );
  const admin = await browser.newContext({ baseURL, storageState: ADMIN_STATE });
  const desk = await admin.newPage();
  await desk.goto('/gestion/degustations/nouvelle');
  const wizard = desk.getByTestId('preparation');
  await wizard.getByLabel('Nom', { exact: true }).fill(title);
  await wizard.getByRole('button', { name: 'Suivant' }).click();
  await wizard.getByLabel('Rechercher un invité').fill(`zoe${mark}`);
  await wizard.getByRole('checkbox', { name: new RegExp(`Zoé${mark} .*profil partagé`) }).last().check();
  await noOverflow(desk);
  await desk.screenshot({ path: `storage/e2e-results/preparation-2-${testInfo.project.name}.png` });
  await wizard.getByRole('button', { name: 'Suivant' }).click();
  await wizard.getByText('Composition assistée').click();
  const route = wizard.getByTestId('parcours-propose');
  await route.getByLabel('Tenir compte des profils partagés').check();
  await route.getByRole('button', { name: 'Proposer un parcours' }).click();
  await expect(route).toContainText('profil');
  await expect(route.getByTestId('parcours-etape').first()).toBeVisible();
  await wizard.getByRole('button', { name: 'Récapitulatif ›' }).click();
  await wizard.getByRole('button', { name: 'Enregistrer' }).click();
  const editor = desk.getByTestId('degustation-editeur');
  await expect(editor.getByTestId('participant')).toContainText('pas encore venu');
  await desk.screenshot({ path: `storage/e2e-results/degustation-invites-gestion-${testInfo.project.name}.png`, fullPage: true });

  // Invitée : la dégustation est dans son carnet, sans QR.
  const phone = await browser.newContext({ baseURL });
  const page = await phone.newPage();
  await page.goto(path(artisan('card:link', `E2E invitée ${testInfo.project.name}`)));
  await page.getByTestId('bandeau-compte').getByRole('button', { name: 'Me connecter' }).click();
  await page.getByLabel('Ton adresse e-mail').fill(email);
  await page.getByLabel('Mot de passe', { exact: true }).fill('secret-de-test-e2e');
  await page.locator('.carnet').getByRole('button', { name: 'Me connecter' }).click();
  // Connexion terminée : son arrivée ramène à l'accueil du carnet.
  await expect(page.locator('.carnet-who')).toBeVisible();
  await carnetHome(page);
  await page.getByRole('list', { name: 'En cours' }).getByRole('listitem').filter({ hasText: title }).getByRole('button', { name: 'Ouvrir mon invitation' }).click();
  await expect(page.getByTestId('evenement')).toBeVisible();

  // Accès coupé puis rétabli pour elle seule, puis coupé pour tous.
  await desk.goto('/gestion/degustations');
  await desk.getByRole('button', { name: title, exact: true }).click();
  await editor.getByRole('button', { name: /^Couper l’accès : Zoé/ }).click();
  await expect(editor.getByTestId('participant')).toContainText('accès coupé');
  await page.getByRole('button', { name: 'Actualiser' }).click();
  await expect(page.getByRole('alert')).toHaveText('Ton hôte a fermé ton accès à cette dégustation.');
  await expect(page.getByTestId('evenement')).toHaveCount(0);
  await editor.getByRole('button', { name: /^Rétablir l’accès : Zoé/ }).click();
  await expect(editor.getByTestId('participant')).not.toContainText('accès coupé');
  await editor.getByRole('button', { name: 'Couper l’accès de tous' }).click();
  await expect(editor).toContainText('Accès coupé pour tous les participants.');
  await expect(editor.getByRole('button', { name: 'Créer le QR' })).toHaveCount(0);
  await editor.getByRole('button', { name: 'Rétablir l’accès', exact: true }).click();
  await expect(editor.getByRole('button', { name: 'Créer le QR' })).toBeVisible();
  await phone.close();
  await admin.close();
});

test('QR révoqué ou inconnu sans accès à la carte : message clair, rien d’autre', async ({ page }) => {
  await page.goto(`/#degustation=${randomBytes(32).toString('base64url')}`);
  await expect(page.getByRole('alert')).toContainText('Ce QR de dégustation n’est plus valable');
  await expect(page.getByTestId('evenement')).toHaveCount(0);
});
