import { describe, expect, it } from 'vitest';
import { emptyForm } from '../../resources/ts/admin/collection/BottleEditor';
import { asked, complete, known, origins, prefill, sameBottle, sources, withdraw, withdrawWeb, type Reading, type Research } from '../../resources/ts/admin/collection/labels';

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
});
