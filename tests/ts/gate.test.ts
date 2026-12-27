import { describe, expect, it } from 'vitest';
import { arbitrate } from '../../resources/ts/guest/gate';

/** Revue ChatGPT 2/2 de la PR 60 : réponses différées ou inversées entre vérification légère et catalogue. */
describe('Me conseiller : arbitrage de la pause', () => {
  it('vérification légère en vol au départ du catalogue, appliquée avant son retour : elle garde la pause (égalité)', () => {
    // Légère n°3 demandée, catalogue parti (startedAt = 3), légère n°3 répond « pause », puis le catalogue ancien arrive.
    expect(arbitrate(3, 3, 3)).toBe('light');
  });

  it('vérification légère demandée après le départ du catalogue et déjà appliquée : elle l’emporte', () => {
    expect(arbitrate(3, 4, 4)).toBe('light');
  });

  it('vérification légère plus récente encore en vol : le catalogue ne tranche pas', () => {
    expect(arbitrate(3, 4, 2)).toBe('pending');
  });

  it('aucune vérification depuis le départ du catalogue : il fait foi (y compris après un 401)', () => {
    expect(arbitrate(3, 3, 2)).toBe('catalog');
    expect(arbitrate(0, 0, null)).toBe('catalog');
  });
});
