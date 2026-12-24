import { describe, expect, it } from 'vitest';
import { buildSynonyms, editDistance, indexBottle, normalize, parseQuery, search, wordMatches } from '../../resources/ts/guest/search';
import type { PublicBottle } from '../../resources/ts/guest/types';

function bottle(over: Partial<PublicBottle>): PublicBottle {
  return {
    id: over.name ?? 'x', name: 'x', brand: null, expression: null, producer: null, distillery: null, bottler: null,
    bottlerType: null, category: null, categoryKey: null, subcategory: null, country: null, region: null, abv: null,
    age: null, ageYears: null, vintage: null, bottledYear: null, edition: null, batch: null, cask: null, volumeMl: null,
    character: null, description: null, nose: null, palate: null, finish: null, story: null, storyTitle: null,
    typeDetails: [], tags: [], aromaFamilies: [], signature: [], axes: {}, certainty: {}, sources: [], externalRatings: [],
    addedAt: null, photo: { thumb: null, detail: null, transparent: false }, ...over,
  };
}

const est = (value: number) => ({ value, certainty: 'estimated' as const });

const BOTTLES = [
  bottle({
    name: 'Glen d’Or 18 ans', category: 'Whisky', categoryKey: 'whisky', country: 'Écosse', age: '18 ans', ageYears: 18,
    tags: ['Fruité', 'Boisé', 'Vanille'], aromaFamilies: ['fruite', 'boise', 'gourmand'],
    typeDetails: [{ key: 'peat_level', label: 'Tourbe', value: 'Non tourbé', code: 'none' }],
    axes: { fume: est(0), boise: est(4), douceur: est(3) }, description: 'Fruits mûrs et bois doux, finale sur le Pedro Ximénez.',
  }),
  bottle({
    name: 'Islay Brume', category: 'Whisky', categoryKey: 'whisky', country: 'Écosse',
    typeDetails: [{ key: 'peat_level', label: 'Tourbe', value: 'Fortement tourbé', code: 'heavy' }],
    axes: { fume: est(5), boise: est(1) },
  }),
  bottle({
    name: 'Kumo Harmony', category: 'Whisky', categoryKey: 'whisky', country: 'Japon',
    typeDetails: [{ key: 'peat_level', label: 'Tourbe', value: 'Légèrement tourbé', code: 'light' }],
    axes: { fume: est(1) },
  }),
  bottle({ name: 'Highland Mystère', category: 'Whisky', categoryKey: 'whisky', country: 'Écosse', description: 'Une pointe de fumée.' }),
  bottle({
    name: 'Sierra de Niebla', category: 'Mezcal', categoryKey: 'mezcal', country: 'Mexique',
    tags: ['Fumé', 'Agave'], aromaFamilies: ['fume', 'mineral'], axes: { fume: est(5) },
  }),
  bottle({
    name: 'Port Royal Réserve', category: 'Rhum', categoryKey: 'rhum', country: 'Jamaïque',
    typeDetails: [{ key: 'added_sugar', label: 'Sucre ajouté', value: 'Sans sucre ajouté', code: 'none' }],
    axes: { douceur: est(4) },
  }),
  bottle({
    name: 'Rhum Doré Sucré', category: 'Rhum', categoryKey: 'rhum', country: 'Panama',
    typeDetails: [{ key: 'added_sugar', label: 'Sucre ajouté', value: 'Sucre ajouté', code: 'added' }],
    axes: { douceur: est(5) },
  }),
  bottle({ name: 'Casa Azur Reposado', category: 'Tequila', categoryKey: 'tequila', country: 'Mexique', age: 'Reposado' }),
  bottle({ name: 'Liqueur de Noix', category: 'Liqueurs', categoryKey: 'liqueurs', country: 'Suisse' }),
];

const entries = BOTTLES.map((b) => indexBottle(b));
const names = (q: string, syn = buildSynonyms()) => search(entries, q, syn).map((b) => b.name);

describe('normalisation et tolérance', () => {
  it('ignore casse, accents et apostrophes typographiques', () => {
    expect(normalize('GLEN d’Or — Écosse Œuvre')).toBe('glen d or ecosse oeuvre');
  });

  it('borne la distance d’édition', () => {
    expect(editDistance('reposado', 'reposdao', 2)).toBe(2);
    expect(editDistance('abc', 'xyzxyz', 1)).toBe(2);
  });

  it('applique 0 faute sous 4 lettres, 1 de 4 à 7, 2 au-delà', () => {
    expect(wordMatches('gim', 'gin')).toBe(false);
    expect(wordMatches('rhom', 'rhum')).toBe(true);
    expect(wordMatches('mexqiue', 'mexique')).toBe(false);
    expect(wordMatches('mexiqe', 'mexique')).toBe(true);
    expect(wordMatches('reposdao', 'reposado')).toBe(true);
  });

  it('trouve par mot partiel, casse, accents et faute', () => {
    expect(names('glen')).toEqual(['Glen d’Or 18 ans']);
    expect(names('ECOSSE')).toEqual(['Glen d’Or 18 ans', 'Islay Brume', 'Highland Mystère']);
    expect(names('jamaique')).toEqual(['Port Royal Réserve']);
    expect(names('reposdao')).toEqual(['Casa Azur Reposado']);
    expect(names('repos')).toEqual(['Casa Azur Reposado']);
  });

  it('combine les mots (tous requis)', () => {
    expect(names('whisky japon')).toEqual(['Kumo Harmony']);
    expect(names('rien du tout')).toEqual([]);
  });
});

describe('notions distinctes', () => {
  it('tourbé ≠ fumé : le mezcal fumé n’est pas tourbé', () => {
    expect(names('tourbé')).toEqual(['Islay Brume', 'Kumo Harmony']);
    expect(names('fumé')).toEqual(['Islay Brume', 'Highland Mystère', 'Sierra de Niebla']);
  });

  it('absent, faible et inconnu restent distincts', () => {
    // Fumé faible (1) : pas « fumé » en recherche positive…
    expect(names('fumé')).not.toContain('Kumo Harmony');
    // …mais écarté par une exclusion prudente, comme le tourbé.
    expect(names('whisky sans fumé')).toEqual(['Glen d’Or 18 ans']);
    // Fumée inconnue (pas d’axe) mais citée dans la description : exclue aussi.
    expect(names('sans fumée')).not.toContain('Highland Mystère');
  });

  it('douceur perçue ≠ sucre ajouté', () => {
    expect(names('sucré')).toEqual(['Rhum Doré Sucré', 'Liqueur de Noix']);
    expect(names('doux')).toEqual(['Port Royal Réserve', 'Rhum Doré Sucré']);
  });
});

describe('négations', () => {
  it('« sans tourbe » exclut les tourbés, même légèrement', () => {
    const r = names('whisky sans tourbe');
    expect(r).toContain('Glen d’Or 18 ans');
    expect(r).not.toContain('Islay Brume');
    expect(r).not.toContain('Kumo Harmony');
    // Tourbe inconnue : pas affirmée comme présente, donc conservée.
    expect(r).toContain('Highland Mystère');
  });

  it('« pas boisé » et « pas trop boisé »', () => {
    expect(names('pas boisé')).not.toContain('Glen d’Or 18 ans');
    expect(names('whisky pas trop boisé')).toEqual(['Islay Brume', 'Kumo Harmony', 'Highland Mystère']);
  });

  it('« sans tourbe ni sucre » exclut les deux', () => {
    const r = names('sans tourbe ni sucre');
    expect(r).not.toContain('Islay Brume');
    expect(r).not.toContain('Rhum Doré Sucré');
    expect(r).not.toContain('Liqueur de Noix');
    expect(r).toContain('Port Royal Réserve');
  });

  it('« -mot » vaut une exclusion, sans tolérance aux fautes', () => {
    expect(names('-mexique')).not.toContain('Sierra de Niebla');
    expect(names('-mexiqe')).toContain('Sierra de Niebla');
  });

  it('« sans âge » cherche les références sans mention d’âge', () => {
    expect(parseQuery('whisky sans âge')).toEqual({ terms: [{ term: 'whisky', negated: false }], noAgeStatement: true });
    expect(names('whisky sans âge')).toEqual(['Islay Brume', 'Kumo Harmony', 'Highland Mystère']);
  });
});

describe('synonymes', () => {
  it('abréviations intégrées (PX → Pedro Ximénez)', () => {
    expect(names('px')).toEqual(['Glen d’Or 18 ans']);
  });

  it('synonymes des mots-clés fournis par le serveur, dans les deux sens', () => {
    const syn = buildSynonyms([{ term: 'vanillé', tag: 'Vanille' }]);
    expect(names('vanillé', syn)).toEqual(['Glen d’Or 18 ans']);
  });

  it('requête vide : tout, dans l’ordre reçu', () => {
    expect(names('  ')).toHaveLength(BOTTLES.length);
    expect(names('de la')).toHaveLength(BOTTLES.length);
  });
});
