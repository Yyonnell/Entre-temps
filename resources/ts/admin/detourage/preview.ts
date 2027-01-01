import { sameFrame } from './integrity';
import type { Box } from './silhouette';
import type { CutoutMask } from './cutout';

/** Le détourage ne s'applique pas seul : la photo entière reste, et l'hôte sait pourquoi. */
export class Doubtful extends Error {
  override name = 'Doubtful';
}

export type Preview = { blob: Blob; /** Masque entier, aux proportions de la photo. */ mask: Blob; box: Box; w: number; h: number };

/**
 * Un masque appliqué sans relecture doit montrer la bouteille entière et, si un aperçu a été montré, cadrer la même chose que lui
 * (décision 0092). Même contrôle à l'ajout et pour le détourage terminé après l'enregistrement.
 */
export function assertBottle(made: CutoutMask, shown?: Omit<Preview, 'blob'>): void {
  if (made.doubt) throw new Doubtful(made.doubt);
  if (shown && !sameFrame(shown, made)) throw new Doubtful('le détourage enregistré ne correspond pas à l’aperçu');
}

/**
 * Détourage montré avant l'enregistrement (décisions 0078 et 0084) : même modèle local que `computeMask`, appliqué à la photo
 * choisie sur cet appareil et rogné au cadre de la bouteille. Rien n'est envoyé ; à l'enregistrement, le serveur compose le
 * visuel depuis l'original.
 */
export async function previewCutout(photo: Blob, photoUrl: string): Promise<Preview> {
  const image = new Image();
  image.src = photoUrl;
  await image.decode();
  const { computeMask } = await import('./cutout');
  const made = await computeMask(photo, image.naturalWidth, image.naturalHeight);
  assertBottle(made);
  const { box, w, h } = made;
  const m = await createImageBitmap(made.mask);
  const c = new OffscreenCanvas(w, h);
  const ctx = c.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error('Canvas indisponible sur cet appareil.');
  ctx.drawImage(m, 0, 0);
  m.close();
  const alpha = ctx.getImageData(0, 0, w, h).data;
  ctx.drawImage(image, 0, 0, w, h);
  const out = ctx.getImageData(0, 0, w, h);
  for (let i = 0; i < out.data.length; i += 4) out.data[i + 3] = alpha[i];
  const cropped = new OffscreenCanvas(box.w, box.h);
  cropped.getContext('2d')?.putImageData(out, -box.x, -box.y);
  return { blob: await cropped.convertToBlob({ type: 'image/png' }), mask: made.mask, box, w, h };
}
