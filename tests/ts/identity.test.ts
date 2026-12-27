import { describe, expect, it } from 'vitest';
import { ageConflicts, ageFromStatement, countryCode, EXPLICIT, type Identity, statementFor, withAge, withCode, withCountry, withStatement } from '../../resources/ts/admin/collection/identity';

describe('identification (lot 8a) : dérivations sûres seulement', () => {
  it('déduit le code pays d’un nom connu, sans accents ni casse', () => {
    expect(countryCode('Écosse')).toBe('GB');
    expect(countryCode('  japon ')).toBe('JP');
    expect(countryCode('États-Unis')).toBe('US');
    expect(countryCode('Trinité-et-Tobago')).toBe('TT');
  });
  it('n’invente rien pour un nom inconnu ou ambigu', () => {
    expect(countryCode('Caraïbes')).toBeNull();
    expect(countryCode('')).toBeNull();
    expect(countryCode(null)).toBeNull();
  });
  it('relie âge et mention numérique, sans jamais remplacer XO ou NAS', () => {
    expect(ageFromStatement('12 ans')).toBe(12);
    expect(ageFromStatement('18 years')).toBe(18);
    expect(ageFromStatement('XO')).toBeNull();
    expect(ageFromStatement('NAS')).toBeNull();
    expect(statementFor(12, null)).toBe('12 ans');
    expect(statementFor(15, '12 ans')).toBe('15 ans');
    expect(statementFor(15, 'XO')).toBe('XO');
    expect(statementFor(null, 'NAS')).toBe('NAS');
    expect(statementFor(null, '12 ans')).toBeNull();
  });
  it('signale une contradiction sans la corriger', () => {
    expect(ageConflicts(15, '12 ans')).toBe(true);
    expect(ageConflicts(12, '12 ans')).toBe(false);
    expect(ageConflicts(15, 'XO')).toBe(false);
    expect(ageConflicts(null, '12 ans')).toBe(false);
  });
});

describe('identification : provenance des valeurs déduites (revue ChatGPT de la PR 64)', () => {
  const blank: Identity = { country: null, country_code: null, age_years: null, age_statement: null };
  const type = (text: string, start = { identity: blank, provenance: EXPLICIT }) => {
    let s = start;
    for (let n = 1; n <= text.length; n++) s = withStatement(s.identity, s.provenance, text.slice(0, n));
    return s;
  };

  it('suit la frappe progressive de la mention (« 1 » puis « 12 ans »)', () => {
    expect(type('12 ans').identity.age_years).toBe(12);
    expect(type('12 ans').provenance.ageAuto).toBe(true);
  });
  it('efface un âge déduit devenu obsolète (passage à NAS), garde un âge saisi', () => {
    const nas = type('NAS', type('12 ans'));
    expect(nas.identity.age_statement).toBe('NAS');
    expect(nas.identity.age_years).toBeNull();
    const typedAge = withAge(blank, EXPLICIT, 15);
    const s = type('12 ans', { identity: { ...typedAge.identity, age_statement: null }, provenance: typedAge.provenance });
    expect(s.identity.age_years).toBe(15);
    expect(ageConflicts(s.identity.age_years, s.identity.age_statement)).toBe(true);
  });
  it('propose la mention d’un âge saisi sans écraser une mention explicite', () => {
    const a = withAge(blank, EXPLICIT, 12);
    expect(a.identity.age_statement).toBe('12 ans');
    expect(withAge(a.identity, a.provenance, 15).identity.age_statement).toBe('15 ans');
    const xo = withStatement(blank, EXPLICIT, 'XO');
    expect(withAge(xo.identity, xo.provenance, 20).identity.age_statement).toBe('XO');
    const typed = withStatement(blank, { ...EXPLICIT, ageAuto: false }, '12 ans');
    const conflict = withAge(typed.identity, typed.provenance, 15);
    expect(conflict.identity.age_statement).toBe('12 ans');
    expect(ageConflicts(15, conflict.identity.age_statement)).toBe(true);
  });
  it('remplace ou efface un code pays déduit, jamais un code saisi', () => {
    const fr = withCountry(blank, EXPLICIT, 'France');
    expect(fr.identity.country_code).toBe('FR');
    expect(withCountry(fr.identity, fr.provenance, 'Japon').identity.country_code).toBe('JP');
    expect(withCountry(fr.identity, fr.provenance, 'Caraïbes').identity.country_code).toBeNull();
    const manual = withCode(fr.identity, fr.provenance, 'gb');
    expect(manual.identity.country_code).toBe('GB');
    expect(withCountry(manual.identity, manual.provenance, 'Japon').identity.country_code).toBe('GB');
    // Valeur chargée d'une fiche existante : explicite.
    expect(withCountry({ ...blank, country_code: 'CH' }, EXPLICIT, 'France').identity.country_code).toBe('CH');
  });
});
