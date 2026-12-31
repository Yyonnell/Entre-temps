/** D'où vient une valeur ; une saisie de l'hôte l'emporte toujours et n'est jamais remplacée. */
export type Origin = 'saisi' | 'nom' | 'maison' | 'fiche' | 'offre' | 'capture' | 'pages' | 'estime';
export type Field = 'category' | 'abv' | 'price' | 'volume' | 'profile';
/** Conditionnement d'une même bouteille : son total, et ce qu'il donne par bouteille. */
export interface Pack {
  quantity: number;
  price_chf: number | null;
  unit_chf: number | null;
}
export interface Form {
  offer: string;
  /** Nom de la bouteille quand le champ principal contient une adresse. */
  name: string;
  category: string;
  axes: Record<string, number>;
  families: string[];
  abv: string;
  price: string;
  volume: string;
  origin: Partial<Record<Field, Origin>>;
  /** Offre d'un lot : son montant est montré à part, jamais comme prix d'une bouteille. */
  lot: { price: number | null; quantity?: number; unit?: number | null; used?: boolean } | null;
}

export const EMPTY: Form = { offer: '', name: '', category: '', axes: {}, families: [], abv: '', price: '', volume: '', origin: {}, lot: null };
export const number = (v: string) => (v.trim() === '' ? null : Number(v.replace(/['’\s]/g, '').replace(',', '.')));

const FIELDS: Field[] = ['category', 'abv', 'price', 'volume', 'profile'];
/** Ce qui tient à l'offre ou à l'hôte ; le reste (nom, fiche, estimation) se déduit du nom. */
const OWN: Origin[] = ['saisi', 'offre', 'capture'];

const read = (f: Form, k: Field): Partial<Form> => (k === 'profile' ? { axes: f.axes, families: f.families } : { [k]: f[k] });

/** Ne garde que les valeurs des origines données. */
function only(f: Form, origins: Origin[]): Form {
  const next: Form = { ...EMPTY, offer: f.offer, name: f.name, lot: f.lot };
  for (const k of FIELDS) {
    const o = f.origin[k];
    if (o && origins.includes(o)) Object.assign(next, read(f, k), { origin: { ...next.origin, [k]: o } });
  }
  return next;
}

/** Même bouteille, nom corrigé ou confirmé : la saisie et ce que dit l'offre restent, ce qui venait du nom est relu. */
export const sameBottle = (f: Form): Form => only(f, OWN);

/** Avant une nouvelle identification : l'estimation précédente ne se mélange pas à la suivante. */
export const withoutEstimate = (f: Form): Form => only(f, ['saisi', 'nom', 'maison', 'fiche', 'offre', 'capture']);

/** Autre bouteille : rien de la précédente ne reste, même saisi. Avant toute analyse, la saisie attend son nom. */
export const otherBottle = (f: Form, described: boolean): Form => ({ ...(described ? { ...EMPTY, offer: f.offer, name: f.name } : only(f, ['saisi'])), lot: null });

/** Reprise demandée par l'hôte : complète seulement ce qui n'a pas été renseigné depuis. */
export function takeBack(f: Form, previous: Form): Form {
  const next: Form = { ...f, origin: { ...f.origin }, lot: f.lot ?? previous.lot };
  const kept = sameBottle(previous);
  for (const k of FIELDS) {
    if (!f.origin[k] && kept.origin[k]) {
      Object.assign(next, read(kept, k));
      next.origin[k] = kept.origin[k];
    }
  }
  return next;
}
export const hasOwn = (f: Form) => f.lot !== null || Object.keys(sameBottle(f).origin).length > 0;

interface Read {
  price_chf: number | null;
  volume_cl: number | null;
  abv: number | null;
  bundle: boolean;
  packs?: Pack[];
}
/** Prix d'une seule bouteille : celui de l'offre, ou celui qu'un lot attesté de bouteilles identiques donne au format connu. */
export const bottlePrice = (item: Read) => (item.bundle ? (item.volume_cl === null ? null : (item.packs?.[0]?.unit_chf ?? null)) : item.price_chf);

/** Article lu : le total d'un lot reste à part ; sans prix par bouteille ni format certains, ils restent inconnus. */
export function readItem(f: Form, item: Read, origin: 'offre' | 'capture'): Form {
  if (!item.bundle) return fill({ ...f, lot: null }, { price: item.price_chf, volume: item.volume_cl, abv: item.abv }, origin);
  const start: Form = { ...f, origin: { ...f.origin } };
  // Un montant saisi avant la lecture et égal à celui du lot était celui du lot.
  if (item.price_chf !== null && number(start.price) === item.price_chf) {
    start.price = '';
    delete start.origin.price;
  }
  const unit = bottlePrice(item);
  const pack = item.packs?.[0];
  const next = fill(start, { abv: item.abv, price: unit, volume: unit === null ? null : item.volume_cl }, origin);
  return { ...next, lot: { price: item.price_chf, quantity: pack?.quantity, unit: pack?.unit_chf, ...(unit !== null && next.origin.price === origin ? { used: true } : {}) } };
}

/** Déduit par l'IA, de mémoire ou de pages lues : jamais une valeur sûre. */
export const guess: (Origin | undefined)[] = ['estime', 'pages'];

/** Complète sans jamais remplacer une saisie ; une valeur absente reste inconnue. */
export function fill(f: Form, v: { category?: string | null; abv?: number | null; price?: number | null; volume?: number | null; axes?: Record<string, number>; families?: string[] }, origin: Origin, categoryOrigin: Origin = origin): Form {
  const next: Form = { ...f, origin: { ...f.origin } };
  // Une estimation, ou ce qu'en disent d'autres sites, ne remplace jamais ce qui est écrit dans le nom, sur l'offre ou dans une fiche.
  const free = (k: Field) => {
    const current = f.origin[k];
    return current !== 'saisi' && (!guess.includes(origin) || current === undefined || current === 'maison' || guess.includes(current));
  };
  if (v.category && free('category')) [next.category, next.origin.category] = [v.category, categoryOrigin];
  if (v.abv != null && free('abv')) [next.abv, next.origin.abv] = [String(v.abv), origin];
  if (v.price != null && free('price')) [next.price, next.origin.price] = [String(v.price), origin];
  if (v.volume != null && free('volume')) [next.volume, next.origin.volume] = [String(v.volume), origin];
  if ((Object.keys(v.axes ?? {}).length > 0 || (v.families ?? []).length > 0) && free('profile')) {
    next.axes = v.axes ?? {};
    next.families = v.families ?? [];
    next.origin.profile = origin;
  }
  return next;
}
