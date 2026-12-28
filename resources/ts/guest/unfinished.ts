/**
 * Évaluations commencées et non enregistrées : retrouvées en revenant sur la fiche, le carnet ou le verre. En mémoire
 * de la page seulement (rien d'un carnet identifié n'est gardé sur l'appareil), oubliées au changement d'invité.
 */
const store = new Map<string, unknown>();
/** Clé d'enregistrement de la saisie en cours : la même jusqu'au succès, donc jamais de doublon. */
const attempts = new Map<string, string>();

export const unfinished = {
  has: (key: string) => store.has(key),
  get: <T>(key: string) => store.get(key) as T | undefined,
  /** Garde la saisie si elle diffère du point de départ, l'oublie sinon. */
  track<T>(key: string, value: T, start: T): void {
    if (JSON.stringify(value) === JSON.stringify(start)) store.delete(key);
    else store.set(key, value);
  },
  attempt(key: string): string {
    const known = attempts.get(key);
    if (known) return known;
    const id = crypto.randomUUID();
    attempts.set(key, id);
    return id;
  },
  forget(key: string): void {
    store.delete(key);
    attempts.delete(key);
  },
  clear(): void {
    store.clear();
    attempts.clear();
  },
};
