import { afterEach, describe, expect, it } from 'vitest';
import { tokenFromLink } from '../../resources/ts/guest/access';
import { viewFromState } from '../../resources/ts/guest/carnetView';
import { unfinished } from '../../resources/ts/guest/unfinished';

const TOKEN = 'a'.repeat(43);

describe('lien collé dans l’application installée', () => {
  it('n’accepte qu’un lien de la carte de ce site', () => {
    expect(tokenFromLink(` https://carte.invalid/#acces=${TOKEN} `, 'https://carte.invalid')).toBe(TOKEN);
    expect(tokenFromLink(`https://ailleurs.invalid/#acces=${TOKEN}`, 'https://carte.invalid')).toBeNull();
    expect(tokenFromLink(`https://carte.invalid/#carnet=${TOKEN}`, 'https://carte.invalid')).toBeNull();
    expect(tokenFromLink('bonjour', 'https://carte.invalid')).toBeNull();
  });
});

describe('pages de Mon carnet', () => {
  it('lit la page dans l’historique, accueil par défaut', () => {
    expect(viewFromState({ carnet: 'profil' })).toBe('profil');
    for (const state of [null, {}, { carnet: 'inconnu' }, { carnet: 'favoris' }, { fiche: 'x' }]) expect(viewFromState(state)).toBe('accueil');
  });
});

describe('évaluations commencées', () => {
  afterEach(() => unfinished.clear());

  it('garde une saisie modifiée et la même clé d’enregistrement jusqu’au succès', () => {
    const start: { rating: number | null; comment: string } = { rating: null, comment: '' };
    unfinished.track('a', start, start);
    expect(unfinished.has('a')).toBe(false);
    unfinished.track('a', { rating: 4, comment: '' }, start);
    expect(unfinished.get('a')).toEqual({ rating: 4, comment: '' });
    const key = unfinished.attempt('a');
    expect(unfinished.attempt('a')).toBe(key);
    unfinished.forget('a');
    expect(unfinished.has('a')).toBe(false);
    expect(unfinished.attempt('a')).not.toBe(key);
  });

  it('oublie tout au changement d’invité', () => {
    unfinished.track('a', 1, 0);
    unfinished.clear();
    expect(unfinished.has('a')).toBe(false);
  });
});
