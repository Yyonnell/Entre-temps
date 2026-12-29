/**
 * Adresse web saisie dans le champ unique « Analyser une offre » (mandat du 28.12), normalisée, ou null si c'est
 * un nom de bouteille. Une adresse n'est jamais appelée telle quelle (décision 0071) ; elle reste le lien de référence.
 */
export function offerUrl(text: string): string | null {
  const t = text.trim();
  if (/\s/.test(t) || !/^(https?:\/\/|www\.)/i.test(t)) return null;
  try {
    const u = new URL(/^www\./i.test(t) ? `https://${t}` : t);
    return u.hostname.includes('.') && !u.username && !u.password ? u.href : null;
  } catch {
    return null;
  }
}
