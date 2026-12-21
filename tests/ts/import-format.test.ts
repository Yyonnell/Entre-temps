// @vitest-environment node
import { spawnSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync, appendFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';

const root = resolve(__dirname, '../..');
const example = join(root, 'docs/import/exemple/exemple-fictif.etimport');
const notesExample = join(root, 'docs/import/exemple/exemple-fictif-notes.etimport');
const n1 = 'notes/notes-val-ombre-reserve-12.json';
const r1 = 'records/val-ombre-reserve-12.json';
let dirs: string[] = [];

type Json = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

function copy(from = example): string {
  const base = mkdtempSync(join(tmpdir(), 'etif-'));
  const dir = join(base, 'test.etimport');
  cpSync(from, dir, { recursive: true });
  dirs.push(base);
  return dir;
}
function edit(dir: string, file: string, fn: (j: Json) => void): void {
  const p = join(dir, file);
  const j = JSON.parse(readFileSync(p, 'utf8')) as Json;
  fn(j);
  writeFileSync(p, JSON.stringify(j, null, 2));
  // L'empreinte de la fiche dans le manifeste n'est pas le sujet de ces tests.
  if (file.startsWith('records/') || file.startsWith('notes/')) {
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

describe('format d’import ETIF v1 (1.0 à 1.2)', () => {
  it('accepte le dossier d’exemple', () => {
    expect(run(example)).toMatchObject({ code: 0 });
  });

  it.each<[string, (j: Json) => void, RegExp]>([
    ['verified_by_owner interdit à l’import', (j) => (j.axes.fruite.certainty = 'verified_by_owner'), /axes\/fruite\/certainty/],
    ['valeur d’axe négative', (j) => (j.axes.boise.value = -1), /axes\/boise\/value/],
    ['caractéristique d’un autre type', (j) => (j.identity.type_details.botanicals = ['Genièvre']), /type_details\.botanicals n'est pas admis pour la catégorie whisky/],
    ['valeur de caractéristique inconnue', (j) => (j.identity.type_details.peat_level = 'volcanique'), /type_details\/peat_level/],
    ['version mineure non lue', (j) => (j.format_version = '1.3.0'), /plus récente que celles lues/],
    ['vermouth avant 1.2', (j) => ((j.identity.category = 'vermouths-et-aperitifs'), (j.identity.type_details = {})), /réservée à ETIF 1\.2/],
    ['données personnelles dans une fiche de catalogue 1.1', (j) => (j.private = { favorite: true }), /vont dans un dossier de notes séparé/],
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

  it('ETIF 1.1 : 0 = absent accepté, mais réservé aux fiches 1.1', () => {
    const dir = copy();
    edit(dir, r1, (j) => (j.axes.boise.value = 0));
    expect(run(dir)).toMatchObject({ code: 0 });
    edit(dir, r1, (j) => (j.format_version = '1.0.0'));
    const r = run(dir);
    expect(r.code).toBe(1);
    expect(r.out).toMatch(/axes\.boise : la valeur 0 \(absent\) est réservée à ETIF 1\.1/);
    expect(r.out).toMatch(/type_details réservé à ETIF 1\.1/);
  });

  it('accepte les décimaux usuels malgré la virgule flottante (44.4 % vol., 0.1 près)', () => {
    const dir = copy();
    edit(dir, r1, (j) => (j.identity.abv = 44.4));
    expect(run(dir)).toMatchObject({ code: 0 });
    edit(dir, r1, (j) => (j.identity.abv = 44.45));
    const r = run(dir);
    expect(r.code).toBe(1);
    expect(r.out).toMatch(/identity\/abv must be multiple of 0\.1/);
  });

  it('refuse un prix caché dans une extension x_ d’une fiche de catalogue', () => {
    const dir = copy();
    edit(dir, r1, (j) => (j.x_couleur = 'ambre'));
    const ok = run(dir);
    expect(ok.code).toBe(0);
    expect(ok.out).toMatch(/x_couleur : extension ignorée à l'import/);
    edit(dir, r1, (j) => (j.x_market_price_chf = 85));
    const r = run(dir);
    expect(r.code).toBe(1);
    expect(r.out).toMatch(/x_market_price_chf : donnée privée dans une extension de catalogue/);
  });

  it('ETIF 1.1 : catégories Calvados et Eaux-de-vie, appellation cohérente', () => {
    const dir = copy();
    edit(dir, r1, (j) => {
      j.identity.category = 'calvados';
      j.identity.type_details = { appellation: 'pays_d_auge' };
    });
    expect(run(dir).out).not.toMatch(/appellation|catégorie/);
    edit(dir, r1, (j) => (j.identity.type_details = { appellation: 'bas_armagnac' }));
    expect(run(dir).out).toMatch(/appellation bas_armagnac incohérente avec la catégorie calvados/);
  });

  it('ETIF 1.2 : catégorie Vermouths et apéritifs', () => {
    const dir = copy();
    edit(dir, r1, (j) => {
      j.format_version = '1.2.0';
      j.identity.category = 'vermouths-et-aperitifs';
      j.identity.type_details = {};
    });
    expect(run(dir).out).not.toMatch(/catégorie|vermouths/);
  });

  it('ETIF 1.2 : caractéristiques facultatives des vermouths', () => {
    const dir = copy();
    edit(dir, r1, (j) => {
      j.format_version = '1.2.0';
      j.identity.category = 'vermouths-et-aperitifs';
      j.identity.type_details = { vermouth_style: 'rosso', base_wine: 'Trebbiano', botanicals: ['absinthe', 'orange amère'], bitterness: 'marked', sweetness: 'medium' };
    });
    expect(run(dir).out).not.toMatch(/type_details|incohérente/);
    edit(dir, r1, (j) => (j.identity.type_details = { bitterness: 'forte' }));
    expect(run(dir).out).toMatch(/bitterness/);
  });

  it('une fiche 1.0 reste valide dans un dossier 1.1', () => {
    const m = JSON.parse(readFileSync(join(example, 'manifest.json'), 'utf8')) as Json;
    const old = JSON.parse(readFileSync(join(example, 'records/rhum-anse-claire-vieux.json'), 'utf8')) as Json;
    expect(m.format_version).toBe('1.1.0');
    expect(old.format_version).toBe('1.0.0');
    expect(run(example)).toMatchObject({ code: 0 });
  });

  it('signale la note qualité-prix sur 5 comme obsolète', () => {
    const dir = copy(notesExample);
    edit(dir, n1, (j) => {
      delete j.private.ratings[0].value_for_money_10;
      j.private.ratings[0].value_for_money = 4;
    });
    const r = run(dir);
    expect(r.code).toBe(0);
    expect(r.out).toMatch(/value_for_money \(1 à 5\) est obsolète/);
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
    const dir = copy(notesExample);
    edit(dir, 'manifest.json', (j) => (j.contains_private_data = false));
    expect(run(dir).out).toMatch(/contains_private_data doit valoir true/);
  });

  it('signale un visuel harmonisé par ChatGPT non déclaré generative_edit', () => {
    const dir = copy();
    edit(dir, r1, (j) => (j.prepared_by.tool = 'chatgpt'));
    const r = run(dir);
    expect(r.code).toBe(0);
    expect(r.out).toMatch(/à déclarer generative_edit/);
  });
});

describe('dossier de notes personnelles (ETIF 1.1)', () => {
  it('accepte l’exemple de notes rattachées', () => {
    expect(run(notesExample)).toMatchObject({ code: 0 });
  });

  it.each<[string, (j: Json) => void, RegExp]>([
    ['sans bouteille visée', (j) => delete j.target.catalogue_record_id, /target/],
    ['sans nom de contrôle', (j) => delete j.target.expected_name, /expected_name/],
    ['version 1.0', (j) => (j.format_version = '1.0.0'), /format_version/],
    ['bloc privé vide', (j) => (j.private = {}), /private/],
    ['prix de marché négatif', (j) => (j.private.market_price_chf = -1), /market_price_chf/],
    ['deux notes qualité-prix', (j) => (j.private.ratings[0].value_for_money = 4), /une seule des deux notes qualité-prix/],
    ['identité de bouteille dans des notes', (j) => (j.identity = { category: 'whisky', name: 'x' }), /additional properties/],
  ])('refuse : %s', (_label, mutate, expected) => {
    const dir = copy(notesExample);
    edit(dir, n1, mutate);
    const r = run(dir);
    expect(r.code).toBe(1);
    expect(r.out).toMatch(expected);
  });

  it('refuse deux fiches de notes pour la même bouteille', () => {
    const dir = copy(notesExample);
    const rec = JSON.parse(readFileSync(join(dir, n1), 'utf8')) as Json;
    rec.record_id = 'notes-val-ombre-bis';
    writeFileSync(join(dir, 'notes/notes-val-ombre-bis.json'), JSON.stringify(rec));
    edit(dir, 'manifest.json', (j) => j.records.push({ record_id: 'notes-val-ombre-bis', file: 'notes/notes-val-ombre-bis.json' }));
    expect(run(dir).out).toMatch(/même bouteille visée/);
  });

  it('refuse une fiche de catalogue dans un dossier de notes', () => {
    const dir = copy(notesExample);
    edit(dir, 'manifest.json', (j) => (j.records[0].file = 'records/notes-val-ombre-reserve-12.json'));
    expect(run(dir).out).toMatch(/les fichiers sont sous notes\//);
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
