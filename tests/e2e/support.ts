import { expect, type Locator } from '@playwright/test';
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

/**
 * Visuels de bouteilles de l'espace administratif : image entière (contain, sans
 * recadrage ni déformation), centrée dans sa boîte, sans fond ni cadre opaque.
 */
export async function expectWholeBottles(images: Locator, minCount = 1): Promise<void> {
  await expect.poll(() => images.count()).toBeGreaterThanOrEqual(minCount);
  for (const img of await images.all()) {
    await img.scrollIntoViewIfNeeded();
    await expect.poll(() => img.evaluate((i: HTMLImageElement) => i.complete && i.naturalWidth > 0)).toBe(true);
    const r = await img.evaluate((i: HTMLImageElement) => {
      const cs = getComputedStyle(i);
      const box = i.getBoundingClientRect();
      // Rectangle réellement peint par l'image (object-fit: contain, centrée).
      const scale = Math.min(box.width / i.naturalWidth, box.height / i.naturalHeight);
      const w = i.naturalWidth * scale;
      const h = i.naturalHeight * scale;
      const painted = { left: box.left + (box.width - w) / 2, top: box.top + (box.height - h) / 2, w, h };
      let clipped = false;
      for (let el = i.parentElement; el && el !== document.body; el = el.parentElement) {
        const s = getComputedStyle(el);
        if (s.overflow === 'visible' && s.overflowX === 'visible') continue;
        const c = el.getBoundingClientRect();
        if (painted.left < c.left - 0.5 || painted.top < c.top - 0.5 || painted.left + w > c.right + 0.5 || painted.top + h > c.bottom + 0.5) clipped = true;
      }
      const parent = getComputedStyle(i.parentElement!);
      return {
        fit: cs.objectFit,
        position: cs.objectPosition,
        imgBg: cs.backgroundColor,
        parentBg: parent.backgroundColor,
        clipped,
      };
    });
    expect(r.fit).toBe('contain');
    expect(r.position).toBe('50% 50%');
    expect(r.clipped).toBe(false);
    expect(r.imgBg).toBe('rgba(0, 0, 0, 0)');
    expect(r.parentBg).toBe('rgba(0, 0, 0, 0)');
  }
}
