import { describe, expect, it } from 'vitest';
import {
  base64urlToBuffer,
  browserErrorMessage,
  bufferToBase64url,
  creationOptionsFromJSON,
  requestOptionsFromJSON,
} from '../../resources/ts/admin/webauthn';

const bytes = (b: ArrayBuffer) => Array.from(new Uint8Array(b));

describe('base64url', () => {
  it('fait l’aller-retour sans remplissage, y compris avec - et _', () => {
    const raw = new Uint8Array([0, 1, 2, 250, 251, 252, 253, 254, 255]);
    const encoded = bufferToBase64url(raw.buffer);
    expect(encoded).not.toMatch(/[+/=]/);
    expect(bytes(base64urlToBuffer(encoded))).toEqual(Array.from(raw));
  });

  it('accepte une vue partielle d’un tampon', () => {
    const raw = new Uint8Array([9, 8, 7, 6]);
    expect(bufferToBase64url(raw.subarray(1, 3))).toBe(bufferToBase64url(new Uint8Array([8, 7]).buffer));
  });
});

describe('conversion des options du serveur', () => {
  it('décode le défi, l’identifiant utilisateur et les clés exclues', () => {
    const options = creationOptionsFromJSON({
      challenge: 'AQID',
      rp: { id: 'localhost', name: 'L’Entre-Temps' },
      user: { id: 'BAUG', name: 'admin', displayName: 'Admin' },
      pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
      authenticatorSelection: { userVerification: 'required', residentKey: 'required' },
      excludeCredentials: [{ type: 'public-key', id: 'BwgJ' }],
    });
    expect(bytes(options.challenge as ArrayBuffer)).toEqual([1, 2, 3]);
    expect(bytes(options.user.id as ArrayBuffer)).toEqual([4, 5, 6]);
    expect(bytes(options.excludeCredentials![0].id as ArrayBuffer)).toEqual([7, 8, 9]);
    expect(options.authenticatorSelection?.userVerification).toBe('required');
  });

  it('exige la vérification de l’utilisateur transmise par le serveur', () => {
    const options = requestOptionsFromJSON({ challenge: 'AQID', rpId: 'localhost', userVerification: 'required' });
    expect(options.userVerification).toBe('required');
    expect(options.allowCredentials).toEqual([]);
  });
});

describe('messages d’erreur', () => {
  it('traduit l’annulation par l’utilisateur', () => {
    expect(browserErrorMessage(new DOMException('x', 'NotAllowedError'))).toMatch(/annulée/);
    expect(browserErrorMessage(new Error('x'))).toMatch(/Réessayez/);
  });
});
