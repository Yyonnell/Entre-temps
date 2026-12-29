/**
 * Aperçu du détourage avant l'enregistrement (décision 0078) : même modèle local que `computeMask`, appliqué à la photo
 * choisie sur cet appareil. Rien n'est envoyé ; à l'enregistrement, le serveur compose le visuel depuis l'original.
 */
export async function previewCutout(photo: Blob, photoUrl: string): Promise<Blob> {
  const image = new Image();
  image.src = photoUrl;
  await image.decode();
  const { computeMask } = await import('./cutout');
  const { mask } = await computeMask(photo, image.naturalWidth, image.naturalHeight);
  const m = await createImageBitmap(mask);
  const c = new OffscreenCanvas(m.width, m.height);
  const ctx = c.getContext('2d', { willReadFrequently: true });
  if (!ctx) throw new Error('Canvas indisponible sur cet appareil.');
  ctx.drawImage(m, 0, 0);
  m.close();
  const alpha = ctx.getImageData(0, 0, c.width, c.height).data;
  ctx.drawImage(image, 0, 0, c.width, c.height);
  const out = ctx.getImageData(0, 0, c.width, c.height);
  let seen = 0;
  for (let i = 0; i < out.data.length; i += 4) {
    out.data[i + 3] = alpha[i];
    if (alpha[i] > 127) seen++;
  }
  // Masque presque vide ou presque plein : la bouteille n'a pas été trouvée.
  const part = seen / (out.data.length / 4);
  if (part < 0.02 || part > 0.95) throw new Error('Bouteille non trouvée.');
  ctx.putImageData(out, 0, 0);
  return c.convertToBlob({ type: 'image/png' });
}
