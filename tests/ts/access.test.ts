import { describe, expect, it } from 'vitest';
import { extractAccessToken } from '../../resources/ts/guest/access';

const token = '4G3m5LNV1mp8Fp2VmoAS-8loPIdnXvDCTtLbOJxJJ84';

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
