export type Certainty = 'estimated' | 'sourced' | 'verified_by_owner' | 'unknown';

/** Valeur d'un axe sur 0 à 5 : 0 = absent. Un axe inconnu n'est pas envoyé. */
export interface AxisValue {
  value: number;
  certainty: Certainty;
}

export interface TypeDetail {
  key: string;
  label: string;
  value: string | string[];
  /** Code brut pour les choix fermés (style, tourbe…), null pour le texte libre. */
  code: string | boolean | null;
}

export interface PublicSource {
  type: string;
  title: string;
  publisher: string | null;
  url: string | null;
  retrievedAt: string | null;
}

export interface ExternalRating {
  score: number;
  scaleMax: number;
  reviewer: string | null;
  publication: string | null;
  ratedOn: string | null;
  source: { title: string; url: string | null } | null;
}

/** Projection publique d'une référence (miroir exact de PublicBottleResource). */
export interface PublicBottle {
  id: string;
  name: string;
  brand: string | null;
  expression: string | null;
  producer: string | null;
  distillery: string | null;
  bottler: string | null;
  bottlerType: 'official' | 'independent' | 'unknown' | null;
  category: string | null;
  categoryKey: string | null;
  subcategory: string | null;
  country: string | null;
  region: string | null;
  abv: number | null;
  age: string | null;
  ageYears: number | null;
  vintage: number | null;
  bottledYear: number | null;
  edition: string | null;
  batch: string | null;
  cask: string | null;
  volumeMl: number | null;
  character: string | null;
  description: string | null;
  nose: string | null;
  palate: string | null;
  finish: string | null;
  story: string | null;
  storyTitle: string | null;
  typeDetails: TypeDetail[];
  tags: string[];
  aromaFamilies: string[];
  signature: { family: string; descriptors: string[] }[];
  axes: Record<string, AxisValue>;
  certainty: Record<string, Certainty>;
  sources: PublicSource[];
  externalRatings: ExternalRating[];
  addedAt: string | null;
  /** `transparent` : visuel détouré (décision 0015), affiché sans fondu des bords. */
  photo: { thumb: string | null; detail: string | null; transparent: boolean };
  /** Lot 8b-2 : « L'avis des hôtes », un par hôte qui publie, sans moyenne. */
  hosts?: { key: string; name: string; score: number | null; comment: string | null; favorite: boolean | null }[];
}

export interface RefItem {
  key: string;
  label: string;
}

export interface Catalog {
  bottles: PublicBottle[];
  categories: RefItem[];
  axes: RefItem[];
  families: RefItem[];
  synonyms: { term: string; tag: string }[];
  /** Associations aromatiques (lot 6d) : suggestions de « Me conseiller » seulement, jamais la recherche. */
  associations?: { term: string; tag: string }[];
  /** Références d'une dégustation organisée en cours, écartées des suggestions (lot 6e-2). */
  suggestion_exclusions?: string[];
  /** Dégustation à l'aveugle en cours : « Me conseiller » est suspendu (lot 6e-2). */
  advisor_paused?: boolean;
  /** Lot 9D : « Demander au sommelier » activé. */
  ai_advisor?: boolean;
  /** Hôte connecté dont le moteur est momentanément indisponible : bouton présent, mais inactif. */
  ai_advisor_paused?: boolean;
}
