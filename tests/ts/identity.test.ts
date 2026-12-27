import { describe, expect, it } from 'vitest';
import { ageConflicts, ageFromStatement, countryCode, statementFor } from '../../resources/ts/admin/collection/identity';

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
