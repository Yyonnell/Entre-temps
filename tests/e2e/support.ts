import { expect, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { e2eEnv } from '../../playwright.config';

export const ADMIN = {
  email: 'admin@e2e.invalid',
  password: 'e2e-mot-de-passe-123',
  totpSecret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
};

/** Valeurs privées injectées par E2eSeeder : ne doivent jamais atteindre un invité. */
export const CANARIES = ['CANARI-PRIVE-7f3a9c', 'CANARI-FOURNISSEUR-51be', '987654'];

export const ADMIN_STATE = 'storage/e2e-results/admin-state.json';

export function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], { env: { ...process.env, ...e2eEnv }, encoding: 'utf8' }).trim();
}

function base32Decode(input: string): Buffer {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of input.replace(/=+$/, '').toUpperCase()) {
    bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
  }
  const bytes = bits.match(/.{8}/g) ?? [];
  return Buffer.from(bytes.map((b) => parseInt(b, 2)));
}

/** Code TOTP (RFC 6238, SHA-1, 6 chiffres, 30 s). */
export function totp(secret: string, at = Date.now()): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(at / 1000 / 30)));
  const hmac = createHmac('sha1', base32Decode(secret)).update(counter).digest();
  const offset = hmac[hmac.length - 1] & 0x0f;
  const code = (hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
  return code.toString().padStart(6, '0');
}

/**
 * Visuels de bouteilles de l'espace administratif : image entière (contain, sans
 * recadrage ni déformation), centrée dans sa boîte, sans fond ni cadre opaque.
 */
export async function expectWholeBottles(images: Locator, minCount = 1): Promise<void> {
  await expect.poll(() => images.count()).toBeGreaterThanOrEqual(minCount);
  for (const img of await images.all()) {
    await img.scrollIntoViewIfNeeded();
    await expect.poll(() => img.evaluate((i: HTMLImageElement) => i.complete && i.naturalWidth > 0)).toBe(true);
    const r = await img.evaluate((i: HTMLImageElement) => {
      const cs = getComputedStyle(i);
      const box = i.getBoundingClientRect();
      // Rectangle réellement peint par l'image (object-fit: contain, centrée).
      const scale = Math.min(box.width / i.naturalWidth, box.height / i.naturalHeight);
      const w = i.naturalWidth * scale;
      const h = i.naturalHeight * scale;
      const painted = { left: box.left + (box.width - w) / 2, top: box.top + (box.height - h) / 2, w, h };
      let clipped = false;
      for (let el = i.parentElement; el && el !== document.body; el = el.parentElement) {
        const s = getComputedStyle(el);
        if (s.overflow === 'visible' && s.overflowX === 'visible') continue;
        const c = el.getBoundingClientRect();
        if (painted.left < c.left - 0.5 || painted.top < c.top - 0.5 || painted.left + w > c.right + 0.5 || painted.top + h > c.bottom + 0.5) clipped = true;
      }
      const parent = getComputedStyle(i.parentElement!);
      return {
        fit: cs.objectFit,
        position: cs.objectPosition,
        imgBg: cs.backgroundColor,
        parentBg: parent.backgroundColor,
        clipped,
      };
    });
    expect(r.fit).toBe('contain');
    expect(r.position).toBe('50% 50%');
    expect(r.clipped).toBe(false);
    expect(r.imgBg).toBe('rgba(0, 0, 0, 0)');
    expect(r.parentBg).toBe('rgba(0, 0, 0, 0)');
  }
}

/**
 * Lot 8a : menu de la gestion selon l'écran. Ordinateur : « Gestion » en tête (Ma carte, Dégustations,
 * Mon sommelier, Paramètres) ; smartphone : barre fixe « Navigation principale » (Sommelier, Plus).
 */
const MOBILE_LABEL: Record<string, string> = { 'Mon sommelier': 'Sommelier', Paramètres: 'Plus' };
export async function sectionLink(page: Page, label: 'Ma carte' | 'Dégustations' | 'Mon sommelier' | 'Paramètres'): Promise<Locator> {
  const bar = page.getByRole('navigation', { name: 'Navigation principale' });
  if (await bar.isVisible()) return bar.getByRole('link', { name: MOBILE_LABEL[label] ?? label, exact: true });
  return page.getByRole('navigation', { name: 'Gestion' }).getByRole('link', { name: label, exact: true });
}

/** Lot 8a : l'ajout se fait depuis la tuile « Ajouter » de l'accueil (plus de bouton dans la liste). */
export async function openAddBottle(page: Page): Promise<void> {
  await page.goto('/gestion');
  await page.locator('.home').getByRole('link', { name: '+ Ajouter une bouteille' }).click();
  await expect(page.getByRole('dialog', { name: 'Ajouter une bouteille' })).toBeVisible();
}

/** Mandat du 28.12 : actions secondaires de la saisie, dans le menu « … » de la barre compacte. */
export async function editorAction(editor: Locator, label: string): Promise<void> {
  await editor.getByRole('button', { name: 'Autres actions' }).click();
  await editor.getByRole('group', { name: 'Autres actions' }).getByRole('button', { name: label, exact: true }).click();
}

/** Mandat ergonomie du 27.12 : une saisie non enregistrée demande confirmation avant de quitter. */
export async function leaveEditor(editor: Locator, button: 'Annuler' | 'Fermer'): Promise<void> {
  if (button === 'Annuler') await editorAction(editor, 'Annuler');
  else await editor.getByRole('button', { name: button }).click();
  await editor.getByTestId('quitter-sans-enregistrer').getByRole('button', { name: 'Quitter sans enregistrer' }).click();
  await expect(editor).toHaveCount(0);
}

/** Mandat du 28.12 : la photo se gère dans « Modifier ». Ajoute une photo fictive, enregistre, puis rouvre la saisie. */
export async function addPhotoThenEdit(page: Page, id: string): Promise<void> {
  const editor = page.locator('.editor-backdrop');
  const open = () => page.getByTestId('fiche-actions').getByRole('button', { name: 'Modifier' }).click();
  await page.goto(`/gestion/collection?fiche=${id}`);
  await open();
  await editor.locator('input[type="file"]:not([capture])').setInputFiles('tests/e2e/fixtures/bouteille-fictive.jpg');
  await editor.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(editor).toHaveCount(0);
  await open();
  await expect(editor.getByTestId('photo-outils')).toBeVisible();
}

/** Ouvre une page de Mon carnet (entrée de son accueil, ou « Mes paramètres ») depuis n'importe quelle rubrique. */
export async function carnetPage(page: Page, name: 'Mes dégustations' | 'Mes favoris' | 'Mon profil gustatif' | 'Mes paramètres') {
  await page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'Mon carnet' }).click();
  const back = page.locator('.carnet-back');
  if (await back.isVisible()) await back.click();
  const carnet = page.locator('.carnet');
  if (name === 'Mes paramètres') await carnet.getByRole('button', { name }).click();
  else await carnet.locator('.entry').filter({ has: page.getByText(name, { exact: true }) }).click();
  return carnet;
}

/** Accueil du carnet, d'où une dégustation se rejoint ou se reprend (décision 0094). */
export async function carnetHome(page: Page) {
  const evening = page.getByRole('button', { name: 'Fermer la dégustation' });
  if (await evening.isVisible()) await evening.click();
  await page.getByRole('navigation', { name: 'Rubriques' }).getByRole('button', { name: 'Mon carnet' }).click();
  const back = page.locator('.carnet-back');
  if (await back.isVisible()) await back.click();
  return page.getByTestId('carnet-rejoindre');
}

/** « Me conseiller » : le formulaire, puis ses résultats d'un seul geste (décision 0097). */
export const suggest = (page: Page) => page.getByTestId('me-conseiller').click();
export async function editRequest(page: Page): Promise<void> {
  const edit = page.getByRole('button', { name: 'Modifier ma demande' });
  if (await edit.isVisible()) await edit.click();
}

/** Page « Ma dégustation » de l'invité, par-dessus la fiche ou le carnet. */
export const tastingForm = (page: Page) => page.getByRole('dialog', { name: 'Ma dégustation' });

/** Arômes de « Me conseiller », repliés d'office (décision 0089) : dépliés s'ils ne le sont pas déjà. */
export async function openAromas(page: Page): Promise<void> {
  const box = page.locator('.advisor-aromas');
  if (!(await box.evaluate((d) => (d as HTMLDetailsElement).open))) await box.getByText('Plus de critères').click();
}

/** « Paramètres avancés » : une page à part, depuis le menu des paramètres (décision 0102). */
export async function openAdvancedSettings(page: Page): Promise<void> {
  await page.getByRole('link', { name: /^Paramètres avancés/ }).click();
  await expect(page.getByTestId('parametres-avances')).toBeVisible();
}
