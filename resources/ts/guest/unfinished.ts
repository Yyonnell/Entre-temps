/**
 * Évaluations commencées et non enregistrées : retrouvées en revenant sur la fiche, le carnet ou le verre, oubliées au
 * changement d'invité. En mémoire de la page ; sans carnet ouvert, aussi dans l'onglet (décision 0073) : la saisie
 * survit à un rechargement, et disparaît à la fermeture. Rien d'un carnet identifié n'est gardé sur l'appareil.
 */
const KEY = 'carte.evaluations-inachevees';
const HOURS = 12;

const store = new Map<string, unknown>();
/** Clé d'enregistrement de la saisie en cours : la même jusqu'au succès, donc jamais de doublon. */
const attempts = new Map<string, string>();
/** Verre d'une participation sans compte : par nature, elle appartient à cet appareil. */
const DEVICE = 'verre:appareil:';
/** Autres saisies : seulement quand le serveur a dit qu'aucun carnet n'est ouvert. */
let onDevice = false;
const keepable = ([key]: [string, unknown]) => onDevice || key.startsWith(DEVICE);

function write(): void {
  try {
    const saved = { at: Date.now(), store: [...store].filter(keepable), attempts: [...attempts].filter(keepable) };
    if (saved.store.length === 0 && saved.attempts.length === 0) window.sessionStorage.removeItem(KEY);
    else window.sessionStorage.setItem(KEY, JSON.stringify(saved));
  } catch {
    // Stockage refusé ou plein : la mémoire de la page suffit.
  }
}

/** Au chargement de la page : saisie laissée dans cet onglet par un invité sans carnet. Contenu illisible ou ancien : ignoré. */
function read(): void {
  try {
    const saved = JSON.parse(window.sessionStorage.getItem(KEY) ?? 'null') as { at?: unknown; store?: unknown; attempts?: unknown } | null;
    if (!saved || typeof saved.at !== 'number' || Date.now() - saved.at > HOURS * 3_600_000) return window.sessionStorage.removeItem(KEY);
    for (const [k, v] of saved.store as [string, unknown][]) if (typeof k === 'string' && v && typeof v === 'object') store.set(k, v);
    for (const [k, v] of saved.attempts as [string, unknown][]) if (typeof k === 'string' && typeof v === 'string') attempts.set(k, v);
  } catch {
    store.clear();
    attempts.clear();
  }
}
if (typeof window !== 'undefined') read();

export const unfinished = {
  /** Carnet ouvert ou non, selon le serveur : décide si la saisie peut rester dans l'onglet. */
  follow(identified: boolean): void {
    onDevice = !identified;
    write();
  },
  has: (key: string) => store.has(key),
  get: <T>(key: string) => store.get(key) as T | undefined,
  /** Garde la saisie si elle diffère du point de départ, l'oublie sinon. */
  track<T>(key: string, value: T, start: T): void {
    if (JSON.stringify(value) === JSON.stringify(start)) store.delete(key);
    else store.set(key, value);
    write();
  },
  attempt(key: string): string {
    const known = attempts.get(key);
    if (known) return known;
    const id = crypto.randomUUID();
    attempts.set(key, id);
    write();
    return id;
  },
  forget(key: string): void {
    store.delete(key);
    attempts.delete(key);
    write();
  },
  /** Changement d'invité ou accès à la carte fermé : seule reste la participation sans compte, qui suit l'appareil. */
  clear(): void {
    for (const map of [store, attempts]) for (const key of [...map.keys()]) if (!key.startsWith(DEVICE)) map.delete(key);
    write();
  },
};
