// @vitest-environment node
import { spawnSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync, appendFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';

const root = resolve(__dirname, '../..');
const example = join(root, 'docs/import/exemple/exemple-fictif.etimport');
const r1 = 'records/val-ombre-reserve-12.json';
let dirs: string[] = [];

type Json = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

function copy(): string {
  const base = mkdtempSync(join(tmpdir(), 'etif-'));
  const dir = join(base, 'test.etimport');
  cpSync(example, dir, { recursive: true });
  dirs.push(base);
  return dir;
}
function edit(dir: string, file: string, fn: (j: Json) => void): void {
  const p = join(dir, file);
  const j = JSON.parse(readFileSync(p, 'utf8')) as Json;
  fn(j);
  writeFileSync(p, JSON.stringify(j, null, 2));
  // L'empreinte de la fiche dans le manifeste n'est pas le sujet de ces tests.
  if (file.startsWith('records/')) {
    const mp = join(dir, 'manifest.json');
    const m = JSON.parse(readFileSync(mp, 'utf8')) as Json;
    m.records.forEach((r: Json) => delete r.sha256);
    writeFileSync(mp, JSON.stringify(m, null, 2));
  }
}
function run(dir: string): { code: number | null; out: string } {
  const r = spawnSync(process.execPath, [join(root, 'scripts/validate-import.mjs'), dir], { encoding: 'utf8' });
  return { code: r.status, out: r.stdout + r.stderr };
}

afterEach(() => {
  dirs.forEach((d) => rmSync(d, { recursive: true, force: true }));
  dirs = [];
});

describe('format d’import ETIF v1', () => {
  it('accepte le dossier d’exemple', () => {
    expect(run(example)).toMatchObject({ code: 0 });
  });

  it.each<[string, (j: Json) => void, RegExp]>([
    ['verified_by_owner interdit à l’import', (j) => (j.axes.fruite.certainty = 'verified_by_owner'), /axes\/fruite\/certainty/],
    ['valeur d’axe 0 (inconnu ≠ nul)', (j) => (j.axes.boise.value = 0), /axes\/boise\/value/],
    ['valeur nulle mais certitude affirmée', (j) => (j.axes.complexite.certainty = 'estimated'), /axes\/complexite\/certainty/],
    ['sourced sans source', (j) => delete j.axes.fruite.source_ids, /axes\/fruite/],
    ['anecdote sans source', (j) => (j.story.source_ids = []), /story\/source_ids/],
    ['source inconnue', (j) => (j.provenance['identity.abv'].source_ids = ['s9']), /source inconnue \(s9\)/],
    ['champ non prévu', (j) => (j.identity.quantite = 2), /additional properties/],
    ['harmonisé sans original', (j) => delete j.media[1].derived_from, /derived_from/],
    ['image externe sans droits', (j) => (j.media[0].origin = 'source_externe'), /rights/],
  ])('refuse : %s', (_label, mutate, expected) => {
    const dir = copy();
    edit(dir, r1, mutate);
    const r = run(dir);
    expect(r.code).toBe(1);
    expect(r.out).toMatch(expected);
  });

  it('détecte une image modifiée (SHA-256)', () => {
    const dir = copy();
    appendFileSync(join(dir, 'media/val-ombre-reserve-12/original-1.jpg'), 'x');
    expect(run(dir).out).toMatch(/SHA-256 incorrect/);
  });

  it('détecte un type d’image falsifié', () => {
    const dir = copy();
    edit(dir, r1, (j) => (j.media[0].mime = 'image/png'));
    expect(run(dir).out).toMatch(/type réel image\/jpeg/);
  });

  it('exige de déclarer les données privées', () => {
    const dir = copy();
    edit(dir, 'manifest.json', (j) => (j.contains_private_data = false));
    expect(run(dir).out).toMatch(/contains_private_data/);
  });

  it('signale un doublon interne sans bloquer', () => {
    const dir = copy();
    const rec = JSON.parse(readFileSync(join(dir, r1), 'utf8')) as Json;
    rec.record_id = 'val-ombre-copie';
    rec.media = [];
    writeFileSync(join(dir, 'records/val-ombre-copie.json'), JSON.stringify(rec));
    edit(dir, 'manifest.json', (j) => j.records.push({ record_id: 'val-ombre-copie', file: 'records/val-ombre-copie.json' }));
    const r = run(dir);
    expect(r.code).toBe(0);
    expect(r.out).toMatch(/doublon probable/);
  });
});
