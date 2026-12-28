import { expect, test } from '@playwright/test';
import { ADMIN_STATE } from './support';

/** Décision 0065 : boutons du moteur réel, absents tant qu'il n'est pas activé. Aucune réponse réelle : tout est intercepté. */
test.use({ storageState: ADMIN_STATE });

test('moteur réel : boutons absents sans activation, puis lecture affichée sans rien écrire', async ({ page }) => {
  await page.goto('/gestion/sommelier/gouts');
  await expect(page.getByRole('button', { name: 'Lecture du sommelier' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Lecture par l’IA' })).toHaveCount(0);

  await page.route('**/gestion/api/ia-directe', (r) => r.fulfill({ json: { active: true, remaining_chf: 4.5 } }));
  await page.route('**/gestion/api/ia-directe/lecture', async (r) => {
    const local = await page.request.get('/gestion/api/conseils/lecture');
    const body = (await local.json()) as { reading: Record<string, unknown> };
    await r.fulfill({ json: { ...body, reading: { ...body.reading, source: 'Lecture rédigée par IA (Gemini)', sentences: ['Vous semblez plutôt aimer le fruité.'] } } });
  });
  await page.reload();
  await page.getByRole('button', { name: 'Lecture par l’IA' }).click();
  await expect(page.getByText('Vous semblez plutôt aimer le fruité.')).toBeVisible();
  await expect(page.getByText('Lecture rédigée par IA (Gemini)')).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow).toBeLessThanOrEqual(1);
});

test('recette du moteur réel : fermée par défaut, attestation exigée', async ({ page }) => {
  await page.goto('/gestion/ia');
  const trial = page.getByTestId('ia-recette');
  await expect(trial).toContainText('Fermée');
  const open = trial.getByRole('button', { name: 'Ouvrir une recette' });
  await expect(open).toBeDisabled();
  await trial.getByRole('checkbox').check();
  await expect(open).toBeEnabled();
});
