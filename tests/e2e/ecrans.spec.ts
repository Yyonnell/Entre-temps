import { expect, test, type Browser, type Page } from '@playwright/test';
import { coveredAtEnd, defects, enlarge } from './ecran';
import { ADMIN_STATE, artisan } from './support';

/**
 * Tous les écrans, hôtes et invités, aux largeurs de téléphone et sur ordinateur, puis avec un texte agrandi (mandat du 02.01) :
 * rien ne déborde, n'est coupé, ne se recouvre ni ne se cache sous une barre, et chaque page s'ouvre en haut. Les largeurs sont
 * posées ici : un seul projet suffit.
 */
test.skip(({ isMobile }) => isMobile, 'Largeurs posées par l’essai lui-même');
test.describe.configure({ timeout: 240_000 });

const WIDTHS = [320, 360, 390, 430, 1280];
type Screen = [name: string, url: string, open?: (page: Page) => Promise<unknown>];

async function check(browser: Browser, baseURL: string | undefined, storageState: Parameters<Browser['newContext']>[0] extends infer O ? NonNullable<O extends { storageState?: infer S } ? S : never> : never, screens: Screen[], shots: string) {
  const found: string[] = [];
  for (const width of [...WIDTHS, 361]) {
    // 361 : même téléphone que 360, texte agrandi de 30 %.
    const large = width === 361;
    const context = await browser.newContext({ baseURL, storageState, viewport: { width, height: 780 }, isMobile: width < 700, hasTouch: width < 700 });
    const page = await context.newPage();
    for (const [name, url, open] of screens) {
      await page.evaluate(() => sessionStorage.clear()).catch(() => undefined);
      await page.goto(url);
      await page.waitForLoadState('networkidle');
      const say = (what: string) => found.push(`${name} à ${width}${large ? ' (texte agrandi)' : ''} : ${what}`);
      if ((await page.evaluate(() => window.scrollY)) !== 0) say('ne s’ouvre pas en haut');
      if (open) {
        await open(page);
        // Fenêtre chargée à la demande.
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(400);
      }
      if (large) await enlarge(page);
      for (const d of await defects(page)) say(d);
      if (width === 360 || width === 1280) await page.screenshot({ path: `storage/e2e-results/ecran-${shots}-${name}-${width}.png` });
      const hidden = await coveredAtEnd(page);
      if (hidden) say(`masqué tout en bas : ${hidden}`);
    }
    await context.close();
  }
  expect(found).toEqual([]);
}

test('écrans des hôtes', async ({ browser, baseURL }) => {
  // Un nom au mot très long, retiré à la fin.
  const long = 'Rhum fictif 1798853905386';
  artisan('tinker', `--execute=App\\Models\\Bottle::query()->orderBy("id")->first()->replicate()->fill(["uuid" => (string) Illuminate\\Support\\Str::uuid7(), "name" => "${long}", "published_at" => null])->save();`);
  try {
    await hosts(browser, baseURL);
  } finally {
    artisan('tinker', `--execute=App\\Models\\Bottle::query()->where("name", "${long}")->get()->each->delete();`);
  }
});

async function hosts(browser: Browser, baseURL: string | undefined) {
  const id = artisan('tinker', '--execute=echo App\\Models\\Bottle::query()->orderBy("id")->value("uuid");');
  const fiche = `/gestion/collection?fiche=${id}`;
  const act = (name: string) => (p: Page) => p.getByTestId('fiche-actions').getByText(name).first().click();
  const pages = ['', '/carte', '/collection', '/mes-degustations', '/degustations', '/sommelier', '/sommelier/gouts', '/sommelier/conseils', '/sommelier/envies', '/statistiques', '/ia', '/qualite', '/parametres', '/acces', '/invites', '/avis', '/sauvegarde', '/imports', '/securite', '/confirmer'];
  await check(browser, baseURL, ADMIN_STATE, [
    ...pages.map((p): Screen => [p.slice(1).replace('/', '-') || 'accueil', `/gestion${p}`]),
    ['ajout', '/gestion/collection?ajouter=1'],
    ['fiche', fiche],
    ['fiche-evaluations', fiche, (p) => p.locator('.fiche-tabs').getByRole('button', { name: 'Évaluations' }).click()],
    ['fiche-gestion', fiche, (p) => p.locator('.fiche-tabs').getByRole('button', { name: 'Gestion' }).click()],
    ['modifier', fiche, act('Modifier')],
    ['evaluer', fiche, act('Évaluer')],
    ['selection', '/gestion/collection', (p) => p.getByRole('button', { name: 'Sélection multiple' }).click()],
    ['preparer', '/gestion/degustations', (p) => p.getByRole('button', { name: /Nouvelle dégustation/ }).click()],
  ], 'hote');
}

test('écrans des invités', async ({ browser, baseURL, page }) => {
  await page.goto(artisan('card:link', 'E2E écrans').replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.locator('article.bottle')).toHaveCount(8);
  const session = await page.context().storageState();
  const tab = (name: string) => (p: Page) => p.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name }).click();
  const pick = async (p: Page, count: number) => {
    await tab('Comparer')(p);
    for (let i = 0; i < count; i++) await p.locator('article.bottle').nth(i).getByRole('button').first().click();
  };
  await check(browser, baseURL, session, [
    ['carte', '/'],
    ['carte-liste', '/', (p) => p.getByRole('button', { name: 'Liste' }).click()],
    ['filtres', '/', (p) => p.getByRole('button', { name: /^Filtres/ }).click()],
    ['fiche', '/', (p) => p.locator('article.bottle').first().getByRole('button').first().click()],
    ['selection', '/', (p) => pick(p, 4)],
    ['comparateur-2', '/', async (p) => (await pick(p, 2), p.getByRole('region', { name: 'Sélection à comparer' }).getByRole('button', { name: /^Comparer/ }).click())],
    ['comparateur-4', '/', async (p) => (await pick(p, 4), p.getByRole('region', { name: 'Sélection à comparer' }).getByRole('button', { name: /^Comparer/ }).click())],
    ['conseil', '/', tab('Me conseiller')],
    ['carnet', '/', tab('Mon carnet')],
  ], 'invite');
});
