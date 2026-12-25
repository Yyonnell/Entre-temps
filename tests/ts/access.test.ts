import { describe, expect, it } from 'vitest';
import { extractAccessToken, extractNotebookToken } from '../../resources/ts/guest/access';

// Jeton fictif de test, construit pour ne pas ressembler à un secret réel.
const token = 'jeton-de-test-'.padEnd(43, 'x');

describe('extractAccessToken', () => {
  it('lit le jeton dans le fragment', () => {
    expect(extractAccessToken(`#acces=${token}`)).toBe(token);
    expect(extractAccessToken(`acces=${token}`)).toBe(token);
  });

  it('ignore un fragment vide ou sans jeton', () => {
    expect(extractAccessToken('')).toBeNull();
    expect(extractAccessToken('#')).toBeNull();
    expect(extractAccessToken('#autre=1')).toBeNull();
  });

  it('refuse les jetons mal formés', () => {
    expect(extractAccessToken('#acces=court')).toBeNull();
    expect(extractAccessToken(`#acces=${token}<script>`)).toBeNull();
    expect(extractAccessToken(`#acces=${'a'.repeat(200)}`)).toBeNull();
  });
});

describe('extractNotebookToken (Mon carnet)', () => {
  it('lit le jeton du lien personnel, distinct de celui de la carte', () => {
    expect(extractNotebookToken(`#carnet=${token}`)).toBe(token);
    expect(extractNotebookToken(`#acces=${token}`)).toBeNull();
    expect(extractAccessToken(`#carnet=${token}`)).toBeNull();
  });

  it('refuse un jeton absent ou mal formé', () => {
    expect(extractNotebookToken('')).toBeNull();
    expect(extractNotebookToken('#carnet=court')).toBeNull();
    expect(extractNotebookToken(`#carnet=${token}!`)).toBeNull();
  });
});
