/**
 * Détourage automatique local (décision 0029) : le modèle libre u2netp (U²-Net léger
 * des auteurs d'origine, Apache-2.0, fichier diffusé par rembg) s'exécute dans ce navigateur, en WebAssembly. Aucune photo ne quitte l'appareil vers
 * un service tiers : seul un MASQUE (PNG) est envoyé à l'application, qui compose elle-même le visuel
 * à partir de la photo originale. Ce module est chargé à la demande (admin seulement).
 */
import * as ort from 'onnxruntime-web/wasm';
import wasmUrl from 'onnxruntime-web/ort-wasm-simd-threaded.wasm?url';
import { inspect } from './integrity';
import type { Box } from './silhouette';

export const CUTOUT_MODEL = 'u2netp';
/** Réservé à l'administrateur connecté (route /gestion/modeles/…), jamais à une adresse publique. */
const MODEL_URL = `/gestion/modeles/detourage/${CUTOUT_MODEL}.onnx`;
const INPUT = 320;
const MEAN = [0.485, 0.456, 0.406];
const STD = [0.229, 0.224, 0.225];
/** Résolution de travail : le masque garde les proportions de la photo, 1024 px au plus sur le grand côté. */
const WORKING_SIDE = 1024;

let session: Promise<ort.InferenceSession> | null = null;
let queue: Promise<unknown> = Promise.resolve();

function model(): Promise<ort.InferenceSession> {
  if (!session) {
    ort.env.wasm.wasmPaths = { wasm: wasmUrl };
    // Un seul fil : pas besoin d'isolation inter-origines (SharedArrayBuffer).
    ort.env.wasm.numThreads = 1;
    session = ort.InferenceSession.create(MODEL_URL, { executionProviders: ['wasm'] }).catch((e: unknown) => {
      session = null;
      throw e;
    });
  }
  return session;
}

function canvas(w: number, h: number): [OffscreenCanvas, OffscreenCanvasRenderingContext2D] {
  const c = new OffscreenCanvas(w, h);
  const ctx = c.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error('Canvas indisponible sur cet appareil.');
  return [c, ctx];
}

/** `box`, `w`, `h` : cadre de la bouteille dans le masque ; `doubt` : pourquoi il ne s'applique pas sans relecture. */
export type CutoutMask = { mask: Blob; sha256: string; box: Box; w: number; h: number; doubt: string | null };

/**
 * Calcule le masque de la photo originale (dimensions connues, pour ne jamais décoder une photo de
 * plusieurs dizaines de mégapixels en pleine taille sur un téléphone).
 */
export async function computeMask(photo: string | Blob, width: number, height: number): Promise<CutoutMask> {
  // Photo encore sur l'appareil : lue directement (la politique de sécurité de la page refuse de charger une adresse « blob: »).
  let source: Blob;
  if (typeof photo === 'string') {
    const response = await fetch(photo, { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) throw new Error('Photo originale illisible.');
    source = await response.blob();
  } else source = photo;
  const bytes = await source.arrayBuffer();
  const digest = await crypto.subtle.digest('SHA-256', bytes);
  const sha256 = Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('');

  const scale = Math.min(1, WORKING_SIDE / Math.max(width, height));
  const w = Math.max(1, Math.round(width * scale));
  const h = Math.max(1, Math.round(height * scale));
  const bitmap = await createImageBitmap(new Blob([bytes]), { resizeWidth: w, resizeHeight: h, resizeQuality: 'high' });

  // Entrée du modèle : 320 × 320, normalisée comme rembg.
  const [, inCtx] = canvas(INPUT, INPUT);
  inCtx.drawImage(bitmap, 0, 0, INPUT, INPUT);
  const [, seenCtx] = canvas(w, h);
  seenCtx.drawImage(bitmap, 0, 0, w, h);
  bitmap.close();
  const px = inCtx.getImageData(0, 0, INPUT, INPUT).data;
  const n = INPUT * INPUT;
  let max = 1;
  for (let i = 0; i < px.length; i++) if (i % 4 !== 3 && px[i] > max) max = px[i];
  const data = new Float32Array(3 * n);
  for (let i = 0; i < n; i++) for (let k = 0; k < 3; k++) data[k * n + i] = (px[i * 4 + k] / max - MEAN[k]) / STD[k];

  const sess = await model();
  // Un calcul à la fois : l'aperçu peut être encore en cours quand la fiche vient d'être enregistrée.
  const run = queue.then(() => sess.run({ [sess.inputNames[0]]: new ort.Tensor('float32', data, [1, 3, INPUT, INPUT]) }));
  queue = run.catch(() => undefined);
  const out = await run;
  const m = out[sess.outputNames[0]].data as Float32Array;
  let lo = Infinity;
  let hi = -Infinity;
  for (let i = 0; i < n; i++) {
    if (m[i] < lo) lo = m[i];
    if (m[i] > hi) hi = m[i];
  }
  const range = hi - lo || 1;
  const [small, sCtx] = canvas(INPUT, INPUT);
  const img = sCtx.createImageData(INPUT, INPUT);
  for (let i = 0; i < n; i++) {
    const v = Math.round(((m[i] - lo) / range) * 255);
    img.data[i * 4] = img.data[i * 4 + 1] = img.data[i * 4 + 2] = v;
    img.data[i * 4 + 3] = 255;
  }
  sCtx.putImageData(img, 0, 0);

  // Masque aux proportions de la photo (luminance : blanc = bouteille).
  const [big, bCtx] = canvas(w, h);
  bCtx.imageSmoothingQuality = 'high';
  bCtx.drawImage(small, 0, 0, w, h);
  const lum = bCtx.getImageData(0, 0, w, h).data;
  const alpha = new Uint8Array(w * h);
  for (let i = 0; i < alpha.length; i++) alpha[i] = lum[i * 4];
  const { box, doubt } = inspect(alpha, seenCtx.getImageData(0, 0, w, h).data, w, h);
  return { mask: await big.convertToBlob({ type: 'image/png' }), sha256, box, w, h, doubt };
}
