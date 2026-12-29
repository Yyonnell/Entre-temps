import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Décision 0065 : boutons du moteur réel, absents tant qu'il n'est pas activé. Aucune réponse réelle : tout est intercepté. */
test.use({ storageState: ADMIN_STATE });

test('moteur réel : boutons absents sans activation, puis lecture affichée sans rien écrire', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  await expect(page.getByRole('button', { name: 'Lecture du sommelier' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Lecture par l’IA' })).toHaveCount(0);

  // Sans moteur réel : le motif est dit, avec le chemin vers le réglage.
  await expect(page.getByTestId('ia-etat-note')).toContainText('coupée');
  await expect(page.getByTestId('ia-etat-note').getByRole('link', { name: 'Réglages de l’IA' })).toHaveAttribute('href', '/gestion/ia');

  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, status: 'disponible', message: 'Moteur réel prêt.', remaining_chf: 4.5 } }));
  await page.route('**/gestion/api/ia-directe/lecture', async (r) => {
    const local = await page.request.get('/gestion/api/conseils/lecture');
    const body = (await local.json()) as { reading: Record<string, unknown> };
    await r.fulfill({ json: { ...body, reading: { ...body.reading, source: 'Lecture rédigée par IA (Gemini)', sentences: ['Vous semblez plutôt aimer le fruité.'] } } });
  });
  await page.reload();
  await page.getByRole('button', { name: 'Lecture par l’IA' }).click();
  await expect(page.getByText('Vous semblez plutôt aimer le fruité.')).toBeVisible();
  await expect(page.getByText('Lecture rédigée par IA (Gemini)')).toBeVisible();
  await expect(page.getByTestId('ia-etat-note')).toHaveCount(0);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('moteur réel : accord demandé avant d’allumer, état et motif visibles', async ({ page }) => {
  let shared = false;
  const real = async (mine: boolean) => {
    const body = (await (await page.request.get('/gestion/api/ia')).json()) as { settings: object; trial: object; live: object };
    return {
      ...body,
      settings: { ...body.settings, enabled: shared, provider: 'api_gemini' },
      trial: { until: null, mine, hours: 4, lasting: true },
      live: { ...body.live, status: mine ? 'disponible' : 'recette', message: mine ? 'Moteur réel prêt : rien ne part sans votre demande.' : 'L’IA est fermée pour vous.' },
    };
  };
  let mine = false;
  const sent: string[] = [];
  await page.route('**/gestion/api/ia', async (r) => r.fulfill({ json: await real(mine) }));
  await page.route('**/gestion/api/ia/recette', async (r) => {
    sent.push(`${r.request().method()} ${r.request().postData() ?? ''}`);
    mine = r.request().method() === 'POST';
    await r.fulfill({ json: await real(mine) });
  });
  await page.goto('/gestion/ia');
  const power = page.getByRole('switch', { name: 'Utiliser l’IA' });
  // Réglage commun coupé : dit à part, avec son propre geste ; l'accord de l'hôte n'y touche pas.
  await expect(page.getByTestId('ia-etat')).toContainText('IA coupée pour les deux hôtes');
  await power.click();
  await page.getByTestId('ia-accord').getByRole('button', { name: 'J’accepte et j’allume' }).click();
  await expect(page.getByTestId('ia-commun')).toContainText('Votre accord est donné');
  await power.click();
  await expect(power).toHaveAttribute('aria-checked', 'false');
  expect(sent.splice(0)).toEqual(['POST {"accord":true}', 'DELETE ']);
  await page.route('**/gestion/api/ia/reglages', async (r) => {
    shared = (r.request().postDataJSON() as { enabled: boolean }).enabled;
    await r.fulfill({ json: await real(mine) });
  });
  await page.getByRole('button', { name: 'Rétablir pour les deux hôtes' }).click();
  await expect(page.getByTestId('ia-commun')).toHaveCount(0);
  await expect(page.getByTestId('ia-etat')).toContainText('IA fermée pour vous');
  await power.click();
  const consent = page.getByTestId('ia-accord');
  await expect(consent).toContainText('Jamais celles des invités');
  expect(sent).toEqual([]);
  await consent.getByRole('button', { name: 'J’accepte et j’allume' }).click();
  await expect(power).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByTestId('ia-etat')).toContainText('jusqu’à ce que vous l’éteigniez');
  // Éteindre ne demande rien.
  await power.click();
  await expect(power).toHaveAttribute('aria-checked', 'false');
  expect(sent).toEqual(['POST {"accord":true}', 'DELETE ']);
});
