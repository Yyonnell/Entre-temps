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

test('recette du moteur réel : fermée par défaut, attestation exigée', async ({ page }) => {
  await page.goto('/gestion/ia');
  await expect(page.getByTestId('ia-etat')).toContainText('IA indisponible pour l’instant');
  await page.getByTestId('ia-etat').getByRole('link', { name: 'Aller aux réglages' }).click();
  await expect(page.locator('#ia-reglages')).toBeInViewport();
  const trial = page.getByTestId('ia-recette');
  await expect(trial).toContainText('Fermée');
  const open = trial.getByRole('button', { name: 'Ouvrir une recette' });
  await expect(open).toBeDisabled();
  await trial.getByRole('checkbox').check();
  await expect(open).toBeEnabled();
});
