/**
 * Aides à la saisie de l'identification (lot 8a) : dérivations sûres seulement, jamais d'invention.
 * - Code pays : déduit d'un nom de pays connu, sans ambiguïté ; sinon laissé tel quel (inconnu ou manuel).
 * - Âge : « 12 ans » ↔ 12 ; une mention non numérique (XO, NAS, VSOP…) n'est jamais remplacée.
 */
const fold = (s: string) =>
  s
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .toLowerCase()
    .replace(/[^a-z]+/g, ' ')
    .trim();

/** Noms usuels (français et anglais) → ISO 3166-1 alpha-2. Écosse, Angleterre, etc. relèvent du Royaume-Uni. */
const COUNTRIES: Record<string, string> = {
  france: 'FR', ecosse: 'GB', scotland: 'GB', angleterre: 'GB', england: 'GB', 'pays de galles': 'GB', wales: 'GB',
  'royaume uni': 'GB', 'united kingdom': 'GB', uk: 'GB', 'irlande du nord': 'GB', irlande: 'IE', ireland: 'IE',
  japon: 'JP', japan: 'JP', 'etats unis': 'US', usa: 'US', 'united states': 'US', canada: 'CA', suisse: 'CH',
  switzerland: 'CH', italie: 'IT', italy: 'IT', espagne: 'ES', spain: 'ES', portugal: 'PT', allemagne: 'DE',
  germany: 'DE', autriche: 'AT', austria: 'AT', belgique: 'BE', belgium: 'BE', 'pays bas': 'NL', netherlands: 'NL',
  suede: 'SE', sweden: 'SE', danemark: 'DK', denmark: 'DK', norvege: 'NO', norway: 'NO', finlande: 'FI', finland: 'FI',
  islande: 'IS', iceland: 'IS', pologne: 'PL', poland: 'PL', grece: 'GR', greece: 'GR', mexique: 'MX', mexico: 'MX',
  cuba: 'CU', jamaique: 'JM', jamaica: 'JM', barbade: 'BB', barbados: 'BB', guyana: 'GY', 'trinite et tobago': 'TT',
  'trinidad and tobago': 'TT', 'republique dominicaine': 'DO', 'dominican republic': 'DO', haiti: 'HT', venezuela: 'VE',
  guatemala: 'GT', nicaragua: 'NI', panama: 'PA', colombie: 'CO', colombia: 'CO', perou: 'PE', peru: 'PE', bresil: 'BR',
  brazil: 'BR', argentine: 'AR', argentina: 'AR', chili: 'CL', chile: 'CL', inde: 'IN', india: 'IN', taiwan: 'TW',
  australie: 'AU', australia: 'AU', 'nouvelle zelande': 'NZ', 'new zealand': 'NZ', 'afrique du sud': 'ZA',
  'south africa': 'ZA', philippines: 'PH', maurice: 'MU', 'ile maurice': 'MU', mauritius: 'MU', fidji: 'FJ', fiji: 'FJ',
};

export function countryCode(country: string | null): string | null {
  return country ? (COUNTRIES[fold(country)] ?? null) : null;
}

const YEARS = /^\s*(\d{1,3})\s*(ans?|years?|yo|y\.?o\.?)?\s*$/i;

/** Âge déduit d'une mention purement numérique (« 12 ans », « 12 », « 12 years ») ; sinon null. */
export function ageFromStatement(statement: string | null): number | null {
  const m = statement ? YEARS.exec(statement) : null;
  return m ? Number(m[1]) : null;
}

/** Mention proposée pour un âge, seulement si la mention est vide ou elle-même purement numérique. */
export function statementFor(age: number | null, current: string | null): string | null {
  if (current && ageFromStatement(current) === null) return current; // XO, NAS, VSOP… conservés
  return age === null ? null : `${age} ans`;
}

/** Âge et mention numérique contradictoires (« 12 ans » avec 15) : signalé, jamais corrigé d'office. */
export function ageConflicts(age: number | null, statement: string | null): boolean {
  const fromText = ageFromStatement(statement);
  return age !== null && fromText !== null && fromText !== age;
}

/**
 * Saisie de l'identification avec provenance (revue ChatGPT de la PR 64). Une valeur « automatique » a été
 * déduite d'un autre champ : elle suit ce champ et disparaît s'il ne permet plus de la déduire. Une valeur
 * saisie ou chargée est explicite : elle n'est jamais remplacée ; une contradiction est seulement signalée.
 */
export interface Identity {
  country: string | null;
  country_code: string | null;
  age_years: number | null;
  age_statement: string | null;
}
export interface Provenance {
  codeAuto: boolean;
  ageAuto: boolean;
  statementAuto: boolean;
}
export const EXPLICIT: Provenance = { codeAuto: false, ageAuto: false, statementAuto: false };

type Step = { identity: Identity; provenance: Provenance };

/** Une valeur peut être (re)déduite si elle est vide ou déjà automatique. */
const derivable = (value: unknown, auto: boolean) => value === null || auto;

export function withCountry(i: Identity, p: Provenance, country: string | null): Step {
  if (!derivable(i.country_code, p.codeAuto)) return { identity: { ...i, country }, provenance: p };
  const code = countryCode(country);
  return { identity: { ...i, country, country_code: code }, provenance: { ...p, codeAuto: code !== null } };
}

export function withCode(i: Identity, p: Provenance, code: string | null): Step {
  return { identity: { ...i, country_code: code ? code.toUpperCase() : null }, provenance: { ...p, codeAuto: false } };
}

export function withStatement(i: Identity, p: Provenance, statement: string | null): Step {
  const provenance = { ...p, statementAuto: false };
  if (!derivable(i.age_years, p.ageAuto)) return { identity: { ...i, age_statement: statement }, provenance };
  const age = ageFromStatement(statement);
  return { identity: { ...i, age_statement: statement, age_years: age }, provenance: { ...provenance, ageAuto: age !== null } };
}

export function withAge(i: Identity, p: Provenance, age: number | null): Step {
  const provenance = { ...p, ageAuto: false };
  if (!derivable(i.age_statement, p.statementAuto)) return { identity: { ...i, age_years: age }, provenance };
  const statement = age === null ? null : `${age} ans`;
  return { identity: { ...i, age_years: age, age_statement: statement }, provenance: { ...provenance, statementAuto: statement !== null } };
}
