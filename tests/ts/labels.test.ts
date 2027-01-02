import { describe, expect, it } from 'vitest';
import { emptyForm } from '../../resources/ts/admin/collection/BottleEditor';
import { silhouette } from '../../resources/ts/admin/detourage/silhouette';
import { asked, choices, complete, confirmed, extras, gaps, known, origins, prefill, proofs, sameBottle, sources, withdraw, withdrawWeb, type Reading, type Research } from '../../resources/ts/admin/collection/labels';

const reading = (r: Partial<Reading> = {}): Reading => ({
  fields: [
    { field: 'name', value: 'Rhum Fictif 12 ans', origin: 'etiquette', confidence: 0.9 },
    { field: 'abv', value: 43.5, origin: 'etiquette', confidence: 0.9 },
    { field: 'volume_ml', value: 500, origin: 'page', confidence: 0.9 },
    { field: 'country', value: 'France', origin: 'deduit', confidence: 0.5 },
  ],
  category: 'rhum',
  subcategory: null,
  candidates: [],
  story: { title: null, text: 'La distillerie a rouvert en 1987.', origin: 'page' },
  page: null,
  page_message: null,
  message: null,
  ...r,
});
const fresh = { category: true, volume: true };

describe('préremplissage par les photos', () => {
  it('remplit la fiche vide, la catégorie et le code pays, sans valider l’histoire', () => {
    const r = prefill(emptyForm(), {}, reading(), fresh);
    expect(r.form).toMatchObject({ name: 'Rhum Fictif 12 ans', abv: 43.5, volume_ml: 500, country: 'France', country_code: 'FR', category: 'rhum', story_text: 'La distillerie a rouvert en 1987.', story_validated: false });
    expect(origins(r.form, r.filled)).toEqual({ name: 'etiquette', abv: 'etiquette', volume_ml: 'page', country: 'deduit', story_text: 'page' });
  });
  it('garde toute saisie de l’hôte et la signale ; une valeur corrigée perd son origine', () => {
    const mine = { ...emptyForm('whisky'), abv: 46, story_text: 'Mon histoire' };
    const r = prefill(mine, {}, reading(), { category: false, volume: false });
    expect(r.form).toMatchObject({ abv: 46, volume_ml: 700, category: 'whisky', story_text: 'Mon histoire' });
    expect(r.kept).toEqual(['abv', 'volume_ml']);
    expect(origins({ ...r.form, name: 'Corrigé' }, r.filled)).toEqual({ country: 'deduit' });
  });
  it('écrit sur l’étiquette : confirmé tant que l’hôte n’y touche pas ; un site qui dit autre chose est montré sans la remplacer', () => {
    const r = prefill(emptyForm(), {}, reading({ fields: [{ field: 'abv', value: 43.5, origin: 'etiquette', confidence: 0.95, passage: '43,5 % vol', certain: true }, { field: 'region', value: 'Islay', origin: 'etiquette', confidence: 0.9, passage: 'Islay', certain: true }, { field: 'name', value: 'Fictif', origin: 'etiquette', confidence: 0.6, certain: false }] }), fresh);
    expect(confirmed(r.form, r.filled)).toEqual(['abv', 'region']);
    expect(confirmed({ ...r.form, abv: 46 }, r.filled)).toEqual(['region']);
    expect(proofs(r.form, r.filled)).toMatchObject({ abv: '43,5 % vol' });
    const site = (field: 'abv' | 'region', value: string | number) => ({ field, value, origin: 'page' as const, confidence: 0.9, url: 'https://www.un-fictif.ch/a' });
    const after = complete(r.form, r.filled, { fields: [site('abv', 40), site('region', 'Islay, Écosse')], story: null, sources: [], message: null }, false);
    expect(after.form).toMatchObject({ abv: 43.5, region: 'Islay' });
    expect(after.conflicts).toEqual([{ field: 'abv', kept: true, values: [{ value: 43.5, site: 'votre étiquette', url: '' }, { value: 40, site: 'un-fictif.ch', url: 'https://www.un-fictif.ch/a' }] }]);
  });
  it('photo changée : les suggestions sont retirées, la saisie et les corrections restent', () => {
    const r = prefill({ ...emptyForm(), region: 'Ma région' }, {}, reading(), fresh);
    const back = withdraw({ ...r.form, abv: 46 }, r.filled);
    expect(back).toMatchObject({ name: '', abv: 46, volume_ml: 700, country: null, country_code: null, story_text: null, region: 'Ma région' });
  });
  it('une nouvelle lecture remplace la précédente, sans laisser ses restes', () => {
    const first = prefill(emptyForm(), {}, reading(), fresh);
    const second = prefill(first.form, first.filled, reading({ fields: [{ field: 'abv', value: 50, origin: 'etiquette', confidence: 0.9 }], story: null }), fresh);
    expect(second.form).toMatchObject({ name: '', abv: 50, country: null, volume_ml: 700, story_text: null });
  });
  it('Internet classe la fiche dans les listes de l’application, sans toucher aux choix de l’hôte ; tout se retire', () => {
    const start = { ...emptyForm('whisky'), name: 'Fictif', type_details: { peat_level: 'none' }, tags: ['Mon mot'] };
    const proof = (key: string, value: string, site = 'un-fictif.ch') => ({ key, label: key, value, url: `https://${site}/a`, site, passage: `passage ${key}` });
    const by = <T,>(value: T, ...keys: string[]) => ({ value, proofs: keys.map((k) => proof(k, 'Oui')) });
    const found: Research = {
      fields: [{ field: 'country', value: 'Écosse', origin: 'deduit', confidence: 0.5, url: 'https://un-fictif.ch/a', passage: 'Scotland' }],
      story: null,
      classification: { families: by(['fruite'], 'fruite'), tags: by(['Fruits secs'], 'Fruits secs'), subcategory: by('single-malt', 'single-malt'), type_details: by({ peat_level: 'heavy', cask_strength: true }, 'peat_level', 'cask_strength') },
      sources: [],
      message: null,
    };
    const r = complete(start, {}, found, false);
    expect(r.form).toMatchObject({ families: ['fruite'], tags: ['Mon mot'], subcategory: 'single-malt', type_details: { peat_level: 'none', cask_strength: true }, country: 'Écosse', country_code: 'GB' });
    expect(origins(r.form, r.filled)).toEqual({ country: 'deduit', families: 'deduit', subcategory: 'deduit', type_details: 'deduit' });
    expect(proofs(r.form, r.filled)).toEqual({ country: 'Scotland' });
    expect(choices(r.form, r.filled).families).toEqual([{ key: 'fruite', url: 'https://un-fictif.ch/a', passage: 'passage fruite' }]);
    expect(choices(r.form, r.filled).type_details.map((p) => p.key)).toEqual(['cask_strength']);

    // Relance partielle sur un autre site : la preuve déjà en place reste, la nouvelle valeur a la sienne.
    const again = (value: Record<string, unknown>, ...proofs: ReturnType<typeof proof>[]): Research => ({ fields: [], story: null, classification: { type_details: { value, proofs } }, sources: [], message: null });
    const more = complete(r.form, r.filled, again({ non_chill_filtered: true }, proof('non_chill_filtered', 'Oui', 'deux-fictif.ch')), false);
    expect(choices(more.form, more.filled).type_details.map((p) => [p.key, p.url])).toEqual([['cask_strength', 'https://un-fictif.ch/a'], ['non_chill_filtered', 'https://deux-fictif.ch/a']]);
    expect(more.conflicts).toEqual([]);
    // Un site contredit ce qu'un autre avait posé : la valeur est retirée, les deux sont montrées, puis plus rien ne tranche seul.
    const against = again({ cask_strength: false, peat_level: 'heavy' }, proof('cask_strength', 'Non', 'trois-fictif.ch'), proof('peat_level', 'Forte', 'trois-fictif.ch'));
    const split = complete(more.form, more.filled, against, false);
    expect(split.form.type_details).toEqual({ peat_level: 'none', non_chill_filtered: true });
    expect(split.conflicts).toEqual([
      { field: 'type_details', detail: 'cask_strength', label: 'cask_strength', values: [{ value: 'Oui', site: 'un-fictif.ch', url: 'https://un-fictif.ch/a' }, { value: 'Non', site: 'trois-fictif.ch', url: 'https://trois-fictif.ch/a' }] },
    ]);
    expect(complete(split.form, split.filled, against, false, ['cask_strength']).form.type_details).toEqual({ peat_level: 'none', non_chill_filtered: true });
    // Une caractéristique corrigée par l'hôte perd sa preuve, les autres la gardent.
    expect(choices({ ...more.form, type_details: { ...more.form.type_details, cask_strength: false } }, more.filled).type_details.map((p) => p.key)).toEqual(['non_chill_filtered']);
    // Une seconde page ne remplace pas une déduction déjà tirée d'une page.
    expect(complete(r.form, r.filled, { ...found, fields: [{ ...found.fields[0], value: 'Irlande' }] }, false).form.country).toBe('Écosse');
    expect(origins({ ...r.form, families: ['fruite', 'boise'] }, r.filled)).not.toHaveProperty('families');
    expect(withdrawWeb({ ...r.form, type_details: { ...r.form.type_details, still_type: 'pot' } }, r.filled).form).toMatchObject({
      families: [],
      tags: ['Mon mot'],
      subcategory: null,
      country: null,
      type_details: { peat_level: 'none', still_type: 'pot' },
    });
  });
  it('dit ce qui manque et ce qui est sans objet pour le type', () => {
    const has = { subcategories: false, details: ['peat_level', 'cask_strength'] };
    expect(gaps({ ...emptyForm('whisky'), type_details: { peat_level: 'none' } }, has).missing).toContain('type_details');
    expect(gaps({ ...emptyForm('whisky'), type_details: { peat_level: 'none', cask_strength: false } }, has).missing).not.toContain('type_details');
    const gin = gaps({ ...emptyForm('gin'), nose: 'Genièvre.' }, has);
    expect(gin.notApplicable).toEqual(['age_statement', 'cask']);
    expect(gin.missing).toContain('palate');
    expect(gin.missing).not.toContain('nose');
    expect(gin.missing).not.toContain('subcategory');
    expect(gaps({ ...emptyForm('whisky'), age_years: 12 }, has).missing).not.toContain('age_statement');
  });
  it('cadre la bouteille au plus près, sans se laisser élargir par un voile ou un point isolé', () => {
    const [w, h] = [100, 200];
    const alpha = new Uint8Array(w * h).fill(10);
    for (let y = 20; y < 180; y++) for (let x = 40; x < 60; x++) alpha[y * w + x] = 255;
    alpha[5 * w + 5] = 255;
    expect(silhouette(alpha, w, h)).toEqual({ x: 39, y: 19, w: 22, h: 162 });
    expect(silhouette(new Uint8Array(w * h), w, h)).toEqual({ x: 0, y: 0, w, h });
  });
  it('les intensités lues sont des estimations, posées seulement si l’hôte n’en a pas', () => {
    const found: Research = { fields: [], story: null, offer: { axes: { fruite: { value: 4, url: 'https://un-fictif.ch/a', passage: 'fruit confit' } } }, sources: [], message: null };
    const r = complete(emptyForm('rhum'), {}, found, true);
    expect(r.form.axes).toEqual({ fruite: { value: 4, certainty: 'estimated' } });
    expect(origins(r.form, r.filled)).toEqual({});
    expect(withdrawWeb(r.form, r.filled).form.axes).toEqual({});
    const own = { ...emptyForm('rhum'), axes: { fume: { value: 1, certainty: 'verified_by_owner' as const } } };
    expect(complete(own, {}, found, true).form.axes).toEqual(own.axes);
  });
  it('chaque intensité garde son propre passage ; corrigée par l’hôte, elle le perd et reste', () => {
    const axis = (value: number, site: string, passage: string) => ({ value, label: 'Axe', url: `https://${site}/a`, site, passage });
    const found: Research = { fields: [], story: null, offer: { axes: { fruite: axis(4, 'un-fictif.ch', 'fruit confit'), fume: axis(1, 'deux-fictif.ch', 'à peine fumé') } }, sources: [], message: null };
    const r = complete(emptyForm('rhum'), {}, found, true);
    expect(choices(r.form, r.filled).axes).toEqual([{ key: 'fruite', url: 'https://un-fictif.ch/a', passage: 'fruit confit' }, { key: 'fume', url: 'https://deux-fictif.ch/a', passage: 'à peine fumé' }]);
    expect(proofs(r.form, r.filled)).toEqual({});
    const mine = { ...r.form, axes: { ...r.form.axes, fruite: { value: 2, certainty: 'verified_by_owner' as const } } };
    expect(choices(mine, r.filled).axes.map((p) => p.key)).toEqual(['fume']);
    expect(withdrawWeb(mine, r.filled).form.axes).toEqual({ fruite: { value: 2, certainty: 'verified_by_owner' } });
  });
  it('compléter une fiche de 50 cl : sa contenance part avec la recherche et n’est jamais remplacée', () => {
    const stored = { ...emptyForm('rhum'), name: 'Rhum Fictif', volume_ml: 500 };
    const found: Research = { fields: [{ field: 'volume_ml', value: 700, origin: 'page', confidence: 0.9, url: 'https://un-fictif.ch/a', passage: '70 cl' }], story: null, sources: [], message: null };
    expect(asked(stored, {}, true).known).toMatchObject({ volume_ml: 500 });
    expect(complete(stored, {}, found, true).form.volume_ml).toBe(500);
    expect(complete({ ...stored, volume_ml: null }, {}, found, true).form.volume_ml).toBe(700);
  });
  it('Internet complète le vide et les déductions, sans toucher à l’étiquette ni à la saisie', () => {
    const photos = prefill({ ...emptyForm(), region: 'Ma région' }, {}, reading({ story: null }), fresh);
    expect(known(photos.form, photos.filled, false)).toEqual({ abv: 43.5, volume_ml: 500 });
    const page = (field: Research['fields'][number]['field'], value: string | number, url = 'https://un-fictif.ch/a') => ({ field, value, origin: 'page' as const, confidence: 0.9, url });
    const found: Research = {
      fields: [page('abv', 40), page('region', 'Autre'), page('country', 'Martinique'), page('cask', 'Fût de tokay', 'https://deux-fictif.ch/a')],
      story: { title: null, text: 'Rouverte en 1987.', origin: 'page', url: 'https://un-fictif.ch/a' },
      sources: [],
      message: null,
    };
    const r = complete(photos.form, photos.filled, found, false);
    expect(r.form).toMatchObject({ name: 'Rhum Fictif 12 ans', abv: 43.5, region: 'Ma région', country: 'Martinique', cask: 'Fût de tokay', story_text: 'Rouverte en 1987.', story_validated: false });
    expect(sources(r.form, r.filled)).toEqual({ country: 'https://un-fictif.ch/a', cask: 'https://deux-fictif.ch/a', story_text: 'https://un-fictif.ch/a' });
    expect(origins(r.form, r.filled)).toMatchObject({ abv: 'etiquette', cask: 'page', country: 'page' });
    expect(sources({ ...r.form, cask: 'Corrigé' }, r.filled)).not.toHaveProperty('cask');
    // Même bouteille tant que rien ne la redéfinit ; sinon, Internet est retiré, la photo et la saisie restent.
    const a = asked(photos.form, photos.filled, false);
    expect(sameBottle(a, r.form, r.filled)).toBe(true);
    expect(sameBottle(a, { ...r.form, nose: 'Mon nez', region: 'Corrigée' }, r.filled)).toBe(true);
    for (const change of [{ name: 'Autre' }, { category: 'gin' }, { abv: 46 }, { abv: null }, { age_years: 15 }, { age_statement: '15 ans' }, { vintage: 2010 }, { bottled_year: 2024 }, { cask: 'Corrigé' }, { edition: 'Brut' }, { batch: 'L2' }, { expression: 'Réserve' }, { distillery: 'Autre' }, { bottler: 'Autre' }])
      expect(sameBottle(a, { ...r.form, ...change }, r.filled)).toBe(false);
    const back = withdrawWeb({ ...r.form, abv: 46 }, r.filled);
    expect(back.form).toMatchObject({ name: 'Rhum Fictif 12 ans', abv: 46, volume_ml: 500, region: 'Ma région', cask: null, country: null, story_text: null });
    expect(Object.keys(back.filled).sort()).toEqual(['abv', 'name', 'volume_ml']);
  });

  it('reprend le type et le degré écrits sur la page, seulement si rien ne les dit déjà', () => {
    const page: Research = { fields: [], story: null, sources: [{ url: 'https://un-fictif.ch/a', site: 'un-fictif.ch' }], message: null, read: { category: { slug: 'rhum', url: 'https://un-fictif.ch/a', passage: 'Rhum' }, abv: { value: 57, url: 'https://un-fictif.ch/a', passage: '57 %' } } };
    const r = complete(emptyForm('whisky'), {}, page, false, [], true);
    expect([r.form.category, r.form.abv, r.filled.category?.origin, r.filled.abv?.passage]).toEqual(['rhum', 57, 'page', '57 %']);
    expect(sameBottle(asked(emptyForm('whisky'), {}, false, false), r.form, r.filled)).toBe(true);
    expect(asked(emptyForm('whisky'), {}, false, false).category).toBeNull();
    expect(complete({ ...emptyForm('whisky'), abv: 46 }, {}, page, false).form).toMatchObject({ category: 'whisky', abv: 46 });
    // Le jugement de l'IA contredit la page : le type reste à confirmer.
    expect(complete(emptyForm('whisky'), {}, { ...page, offer: { axes: {}, category: { slug: 'gin', name: 'Gin' } } }, false, [], true).filled.category).toBeUndefined();
    const guessed = complete(emptyForm('whisky'), {}, { ...page, read: null, offer: { axes: {}, category: { slug: 'gin', name: 'Gin' } } }, false, [], true);
    expect([guessed.form.category, guessed.filled.category?.origin]).toEqual(['gin', 'deduit']);
    expect(withdraw(r.form, r.filled)).toMatchObject({ category: 'rhum', abv: null });
  });

  it('une relance complète intensités, familles et mots-clés commencés par l’IA, jamais ceux de l’hôte', () => {
    const url = 'https://un-fictif.ch/a';
    const proofs = (...keys: string[]) => keys.map((k) => ({ key: k, label: k, value: k, url, site: 'un-fictif.ch', passage: k }));
    const say = (axes: string[], families: string[]): Research => ({ fields: [], story: null, sources: [], message: null, offer: { axes: Object.fromEntries(axes.map((k) => [k, { value: 3, url, passage: k }])) }, classification: { families: { value: families, proofs: proofs(...families) } } });
    const first = complete(emptyForm(), {}, say(['fruite'], ['fruite']), false);
    expect(extras(first.form, first.filled, false)).toEqual(expect.arrayContaining(['axes', 'families', 'volume_ml', 'vintage']));
    const second = complete(first.form, first.filled, say(['fruite', 'boise'], ['fruite', 'boise', 'epice', 'floral', 'fume']), false);
    expect(Object.keys(second.form.axes)).toEqual(['fruite', 'boise']);
    expect(second.form.families).toEqual(['fruite', 'boise', 'epice', 'floral']);
    expect(second.filled.axes?.proofs?.map((p) => p.key)).toEqual(['fruite', 'boise']);
    expect(second.filled.families?.proofs?.map((p) => p.key)).toEqual(['fruite', 'boise', 'epice', 'floral']);
    // Une valeur de l'hôte parmi elles : plus rien n'est ajouté.
    const own = { ...first.form, families: ['tourbe'], axes: { ...first.form.axes, sucre: { value: 1, certainty: null } } };
    const kept = complete(own, first.filled, say(['boise'], ['boise']), false);
    expect([kept.form.axes, kept.form.families]).toEqual([own.axes, ['tourbe']]);
    expect(extras(own, first.filled, true)).not.toContain('axes');
  });
});
