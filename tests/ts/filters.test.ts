import { describe, expect, it } from 'vitest';
import { activeCount, activeCriteria, ageKind, applyFilters, availableOptions, EMPTY_FILTERS, pruneFilters, sortBottles } from '../../resources/ts/guest/filters';
import { ficheFromUrl, position, swipeDirection } from '../../resources/ts/guest/navigation';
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

const list = [
  bottle({ name: 'Zéphyr', categoryKey: 'rhum', country: 'Jamaïque', abv: 46, addedAt: '2026-12-01', aromaFamilies: ['fruite', 'epice'] }),
  bottle({ name: 'alpha', categoryKey: 'whisky', country: 'Écosse', abv: 43, age: '18 ans', ageYears: 18, addedAt: '2026-11-01', aromaFamilies: ['fruite'],
    typeDetails: [{ key: 'peat_level', label: 'Tourbe', value: 'Non tourbé', code: 'none' }] }),
  bottle({ name: 'Brume', categoryKey: 'whisky', country: 'Écosse', abv: 57.1, age: 'NAS', addedAt: '2026-12-10',
    typeDetails: [{ key: 'peat_level', label: 'Tourbe', value: 'Fortement tourbé', code: 'heavy' }] }),
  bottle({ name: 'Éclat', categoryKey: 'gin', country: 'Suisse', abv: 40, age: null }),
];
const names = (b: PublicBottle[]) => b.map((x) => x.name);

describe('filtres « Affiner »', () => {
  it('combine catégorie, origine, degré, familles, style et âge', () => {
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, category: 'whisky' }))).toEqual(['alpha', 'Brume']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, countries: ['Écosse', 'Suisse'] }))).toEqual(['alpha', 'Brume', 'Éclat']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, abv: 'le40' }))).toEqual(['Éclat']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, abv: '40to46' }))).toEqual(['Zéphyr', 'alpha']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, abv: 'gt46' }))).toEqual(['Brume']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, families: ['fruite', 'epice'] }))).toEqual(['Zéphyr']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, styles: ['peat_level:heavy'] }))).toEqual(['Brume']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, age: 'with' }))).toEqual(['alpha']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, age: 'nas' }))).toEqual(['Brume']);
    expect(names(applyFilters(list, { ...EMPTY_FILTERS, age: 'unknown' }))).toEqual(['Zéphyr', 'Éclat']);
  });

  it('compte les filtres secondaires actifs', () => {
    expect(activeCount(EMPTY_FILTERS)).toBe(0);
    expect(activeCount({ ...EMPTY_FILTERS, category: 'gin', countries: ['Suisse'], abv: 'gt46' })).toBe(2);
  });

  it('ne propose que des options présentes', () => {
    const o = availableOptions(list.filter((b) => b.categoryKey === 'whisky'));
    expect(o.countries).toEqual(['Écosse']);
    expect(o.abv).toEqual(['40to46', 'gt46']);
    expect(o.styles.map((s) => s.label)).toEqual(['Fortement tourbé', 'Non tourbé']);
    expect(o.ages).toEqual(['with', 'nas']);
    expect(availableOptions([list[3]]).ages).toEqual(['unknown']);
  });
});

describe('âge inconnu ou sans mention', () => {
  it('distingue une mention, « NAS » déclaré et un âge non renseigné', () => {
    expect(ageKind(bottle({ age: 'XO' }))).toBe('with');
    expect(ageKind(bottle({ ageYears: 12 }))).toBe('with');
    for (const age of ['NAS', 'n.a.s.', 'Sans mention d’âge', 'sans âge']) expect(ageKind(bottle({ age }))).toBe('nas');
    expect(ageKind(bottle({ age: '  ' }))).toBe('unknown');
    expect(ageKind(bottle({ age: null }))).toBe('unknown');
  });
});

describe('critères invisibles et critères actifs', () => {
  it('retire après un changement de catégorie les critères qui ne sont plus proposés', () => {
    const f = { ...EMPTY_FILTERS, category: 'gin', countries: ['Écosse'], styles: ['peat_level:heavy'], abv: 'gt46' as const, age: 'nas' as const };
    expect(pruneFilters(f, availableOptions(list.filter((b) => b.categoryKey === 'gin')))).toEqual({ ...EMPTY_FILTERS, category: 'gin' });
    const whisky = { ...EMPTY_FILTERS, category: 'whisky', styles: ['peat_level:heavy'], abv: 'gt46' as const };
    expect(pruneFilters(whisky, availableOptions(list.filter((b) => b.categoryKey === 'whisky')))).toEqual(whisky);
  });

  it('liste chaque critère actif avec son retrait individuel', () => {
    const f = { ...EMPTY_FILTERS, countries: ['Écosse'], families: ['fruite'], styles: ['peat_level:heavy'], abv: 'gt46' as const, age: 'nas' as const };
    const c = activeCriteria(f, [{ key: 'fruite', label: 'Fruité' }], [{ value: 'peat_level:heavy', label: 'Fortement tourbé' }]);
    expect(c.map((x) => x.label)).toEqual(['Écosse', 'Fruité', 'Fortement tourbé', 'Plus de 46 %', 'Sans mention d’âge']);
    expect(c[0].remove(f).countries).toEqual([]);
    expect(c[4].remove(f).age).toBe('all');
  });
});

describe('tris', () => {
  it('alphabétique (accents et casse ignorés), par catégorie, récents d’abord', () => {
    expect(names(sortBottles(list, 'name', []))).toEqual(['alpha', 'Brume', 'Éclat', 'Zéphyr']);
    expect(names(sortBottles(list, 'category', ['whisky', 'rhum', 'gin']))).toEqual(['alpha', 'Brume', 'Zéphyr', 'Éclat']);
    expect(names(sortBottles(list, 'recent', []))).toEqual(['Brume', 'Zéphyr', 'alpha', 'Éclat']);
  });
});

describe('navigation entre fiches', () => {
  it('suit la liste d’origine sans boucler', () => {
    expect(position(['a', 'b', 'c'], 'a')).toEqual({ index: 0, total: 3, prev: null, next: 'b' });
    expect(position(['a', 'b', 'c'], 'c')).toEqual({ index: 2, total: 3, prev: 'b', next: null });
    expect(position(['a'], 'z')).toBeNull();
  });

  it('ne réagit qu’à un balayage horizontal net, jamais pendant un zoom', () => {
    expect(swipeDirection({ dx: -120, dy: 10, ms: 200, scale: 1 })).toBe('next');
    expect(swipeDirection({ dx: 120, dy: 10, ms: 200, scale: 1 })).toBe('prev');
    expect(swipeDirection({ dx: -120, dy: 100, ms: 200, scale: 1 })).toBeNull();
    expect(swipeDirection({ dx: -40, dy: 0, ms: 200, scale: 1 })).toBeNull();
    expect(swipeDirection({ dx: -120, dy: 0, ms: 200, scale: 2 })).toBeNull();
    expect(swipeDirection({ dx: -120, dy: 0, ms: 1500, scale: 1 })).toBeNull();
  });

  it('valide l’identifiant de fiche lu dans l’URL', () => {
    expect(ficheFromUrl('?fiche=0193b3a2-1111-7aaa-8bbb-123456789abc')).toBe('0193b3a2-1111-7aaa-8bbb-123456789abc');
    expect(ficheFromUrl('?fiche=<script>')).toBeNull();
    expect(ficheFromUrl('')).toBeNull();
  });
});
