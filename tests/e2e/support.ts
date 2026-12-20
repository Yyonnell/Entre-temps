import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { e2eEnv } from '../../playwright.config';

export const ADMIN = {
  email: 'admin@e2e.invalid',
  password: 'e2e-mot-de-passe-123',
  totpSecret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
};

/** Valeurs privées injectées par E2eSeeder : ne doivent jamais atteindre un invité. */
export const CANARIES = ['CANARI-PRIVE-7f3a9c', 'CANARI-FOURNISSEUR-51be', '987654'];

export const ADMIN_STATE = 'storage/e2e-results/admin-state.json';

export function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], { env: { ...process.env, ...e2eEnv }, encoding: 'utf8' }).trim();
}

function base32Decode(input: string): Buffer {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of input.replace(/=+$/, '').toUpperCase()) {
    bits += alphabet.indexOf(char).toString(2).padStart(5, '0');
  }
  const bytes = bits.match(/.{8}/g) ?? [];
  return Buffer.from(bytes.map((b) => parseInt(b, 2)));
}

/** Code TOTP (RFC 6238, SHA-1, 6 chiffres, 30 s). */
export function totp(secret: string, at = Date.now()): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(at / 1000 / 30)));
  const hmac = createHmac('sha1', base32Decode(secret)).update(counter).digest();
  const offset = hmac[hmac.length - 1] & 0x0f;
  const code = (hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000;
  return code.toString().padStart(6, '0');
}
