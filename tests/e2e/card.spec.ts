import { expect, test, type Page } from '@playwright/test';
import { artisan, CANARIES } from './support';

/** Collecte le contenu textuel de toutes les réponses reçues par la page (HTML, JS, CSS, JSON). */
function recordResponses(page: Page): () => Promise<string> {
  const bodies: Promise<string>[] = [];
  page.on('response', (response) => {
    const type = response.headers()['content-type'] ?? '';
    if (/json|javascript|html|css|text|svg/.test(type)) {
      bodies.push(response.text().catch(() => ''));
    }
  });
  return async () => (await Promise.all(bodies)).join('\n');
}

test('un lien valide ouvre la carte, sans jeton dans l’URL ni donnée privée (T8, T9, T11)', async ({ page }) => {
  const url = artisan('card:link', 'E2E carte');
  const all = recordResponses(page);

  await page.goto(url.replace(/^https?:\/\/[^/]+/, ''));
  await expect(page.getByRole('heading', { name: 'La carte des spiritueux' })).toBeVisible();
  await expect(page.locator('article.bottle')).toHaveCount(8);

  // Le jeton a disparu de la barre d'adresse.
  expect(page.url()).not.toContain('acces=');

  // Aucune valeur privée dans aucune réponse reçue par le navigateur.
  const received = await all();
  for (const canary of CANARIES) expect(received).not.toContain(canary);

  // Aucun accès à l'administration depuis la carte.
  await expect(page.locator('a[href*="/gestion"]')).toHaveCount(0);
  await expect(page.getByText('Vue invités')).toHaveCount(0);
  await page.screenshot({ path: `storage/e2e-results/carte-${test.info().project.name}.png`, fullPage: true });
});

test('« ?admin=1 » ne donne rien de plus (T11)', async ({ page }) => {
  await page.goto('/?admin=1');
  await expect(page.getByRole('alert')).toContainText('n’est pas ou plus valable');
  await expect(page.locator('a[href*="/gestion"], button:has-text("Collection")')).toHaveCount(0);
});

test('sans lien, la carte reste fermée (T4)', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('alert')).toContainText('n’est pas ou plus valable');
  await expect(page.locator('article.bottle')).toHaveCount(0);
});

for (const width of [360, 390, 768, 1280]) {
  test(`aucun débordement horizontal à ${width} px (T20)`, async ({ page }) => {
    await page.setViewportSize({ width, height: 800 });
    await page.goto(artisan('card:link', `E2E ${width}`).replace(/^https?:\/\/[^/]+/, ''));
    await expect(page.locator('article.bottle').first()).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(0);
  });
}
