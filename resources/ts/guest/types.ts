export interface AxisValue {
  value: number;
  certainty: 'estimated' | 'sourced' | 'verified_by_owner' | 'unknown';
}

/** Projection publique d'une référence (miroir de PublicBottleResource). */
export interface PublicBottle {
  id: string;
  name: string;
  brand: string | null;
  category: string | null;
  country: string | null;
  region: string | null;
  abv: number | null;
  age: string | null;
  description: string | null;
  nose: string | null;
  palate: string | null;
  finish: string | null;
  story: string | null;
  tags: string[];
  aromaFamilies: string[];
  axes: Record<string, AxisValue>;
  photo: { thumb: string | null; detail: string | null };
  owner?: { score: number | null; comment: string | null };
}
