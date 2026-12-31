import { describe, expect, it } from 'vitest';
import { EMPTY, fill } from '../../resources/ts/admin/conseils/offerForm';
import { type Market, type WebOffer, billed, evident, exploitable, foundSomething, fromPages, otherPrice, priceInterest, recommendation } from '../../resources/ts/admin/conseils/offerResult';

const none: WebOffer = { fields: [], classification: null, offer: null, conflicts: [], sources: [], sites: [{ site: 'autre.ch', state: 'autre' }], message: 'Aucun site.' };
const f = (field: string, value: string | number) => ({ field, value, url: 'https://un.ch/x', passage: String(value) });
const market = (sources: number, position: string | null): Market => ({ observations: [], range: sources > 1 ? { min: 70, max: 77, sources } : null, position, comparison: { reference: '', reference_chf: 70, seen_chf: 60, gap_chf: -10, gap_percent: -14.3, sources, unit: '' }, message: null, searched: true });

describe('résultat d’une offre', () => {
  it('ne retient une recherche que si des pages disent quelque chose', () => {
    expect([foundSomething(none), billed(none)]).toEqual([false, false]);
    expect(foundSomething({ ...none, fields: [f('country', 'Martinique')] })).toBe(true);
    expect(billed({ ...none, sites: [{ site: 'un.ch', state: 'lu' }] })).toBe(true);
  });
  it('range les faits lus, garde leurs sources et montre une contradiction sans trancher', () => {
    const r = fromPages('Rhum', {
      ...none,
      fields: [f('country', 'Martinique'), f('region', 'Nord'), f('age_years', 12), f('abv', '46.2'), f('nose', 'Vanille.')],
      offer: { axes: { boise: { value: 4, url: 'https://un.ch/x', passage: 'boisée' } }, category: { slug: 'rhum', name: 'Rhum' }, points: [{ side: 'qualite', text: 'Long fût.', url: 'https://un.ch/x', site: 'un.ch' }] },
      conflicts: [{ field: 'cask', values: [{ value: 'bourbon', site: 'un.ch', url: '' }, { value: 'sherry', site: 'deux.ch', url: '' }] }],
      sources: [{ url: 'https://un.ch/x', site: 'un.ch' }],
    });
    expect(r.opinion.facts).toEqual([{ label: 'Origine', value: 'Martinique, Nord' }, { label: 'Âge', value: '12 ans' }, { label: 'Nez', value: 'Vanille.' }]);
    expect(r.values).toEqual({ category: 'rhum', abv: 46.2, axes: { boise: 4 }, families: [] });
    expect(r.opinion.source).toContain('un seul site');
    expect(r.opinion.cautions[0]!.text).toContain('bourbon sur un.ch, sherry sur deux.ch');
  });
  it('garde le type lu sans IA et ne dit « intéressant » que si le prix l’est aussi', () => {
    const read = { category: { slug: 'whisky', name: 'Whisky', url: 'https://un.ch/x', site: 'un.ch' }, abv: { value: 43, url: 'https://deux.ch/x', site: 'deux.ch' } };
    expect(foundSomething({ ...none, read })).toBe(false);
    const plain = fromPages('Glen', { ...none, read });
    expect([plain.values.category, plain.values.abv, plain.opinion.sources.map((s) => s.site)]).toEqual(['whisky', 43, ['deux.ch', 'un.ch']]);
    // Réponse partielle de l'IA : le degré relevé reste ; un désaccord n'est pas tranché.
    const partial = { ...none, read, fields: [f('country', 'Écosse')] };
    expect(fromPages('Glen', partial).values.abv).toBe(43);
    expect(fromPages('Glen', { ...partial, conflicts: [{ field: 'abv', values: [] }] }).values.abv).toBeUndefined();
    const split = fromPages('Glen', { ...partial, offer: { axes: {}, category: { slug: 'rhum', name: 'Rhum' }, points: [] } });
    expect(split.values.category).toBeUndefined();
    expect(split.opinion.cautions[0]!.text).toContain('Rhum selon l’analyse, Whisky sur un.ch');
    expect(recommendation('Très pertinent', 60, market(2, 'sous la fourchette relevée'))).toBe('Achat intéressant');
    expect(recommendation('Très pertinent', 60, 'loading')).toContain('prix à juger');
    expect(recommendation('Très pertinent', 90, market(2, 'au-dessus de la fourchette relevée'))).toContain('prix à juger');
    expect(recommendation('Informations insuffisantes', 60, null)).toContain('insuffisante');
  });
  it('ne remplace jamais une saisie par ce que disent d’autres sites', () => {
    const form = fill({ ...EMPTY, abv: '40', category: 'gin', origin: { abv: 'saisi', category: 'estime' } }, { abv: 46, category: 'rhum' }, 'pages');
    expect([form.abv, form.category, form.origin.category]).toEqual(['40', 'rhum', 'pages']);
  });
  it('montre le prix lu seulement quand l’hôte en a saisi un autre', () => {
    expect([otherPrice(70, 'saisi', 59.9), otherPrice(59.9, 'saisi', 59.9), otherPrice(59.9, 'offre', 59.9), otherPrice(null, undefined, 59.9)]).toEqual([59.9, null, null, null]);
  });
  it('ne conclut sur le prix que face à plusieurs vendeurs au même format', () => {
    expect(priceInterest(null, market(2, null))).toContain('aucun avis');
    expect(priceInterest(60, null)).toContain('faute de prix');
    expect(priceInterest(60, market(1, null))).toContain('un seul prix');
    expect(priceInterest(60, market(2, null))).toContain('format');
    expect(priceInterest(60, market(2, 'sous la fourchette relevée'))).toContain('favorable, sous');
    expect(priceInterest(90, market(2, 'au-dessus de la fourchette relevée'))).toContain('peu favorable');
  });
  it('reconnaît un titre exploitable et une bouteille évidente, sans deviner', () => {
    for (const t of ['Maison Boréale Équinoxe 14 ans', 'Gin Fictif Doré']) expect(exploitable(t)).toBe(true);
    for (const t of ['Nos rhums', 'Whiskys', 'Gamme Boréale', 'Boutique en ligne', 'Accueil', 'Boréale']) expect(exploitable(t)).toBe(false);
    const c = (name: string, confidence = 'moyenne') => ({ name, confidence });
    expect(evident('boréale equinoxe', [c('Équinoxe Boréale'), c('Équinoxe Boréale 18 ans')])?.name).toBe('Équinoxe Boréale');
    expect(evident('Boréale', [c('Boréale Équinoxe', 'forte')])?.name).toBe('Boréale Équinoxe');
    expect(evident('Boréale', [c('Boréale Équinoxe')])).toBeNull();
    expect(evident('Boréale', [c('Boréale', 'faible')])).toBeNull();
    expect(evident('Boréale', [c('Boréale A', 'forte'), c('Boréale B', 'forte')])).toBeNull();
  });
  it('dit ce qui manque et les sites écartés, et prend le format lu', () => {
    const r = fromPages('Rhum', { ...none, fields: [f('country', 'Martinique'), f('volume_ml', 700)], conflicts: [{ field: 'cask', values: [] }] });
    expect(r.values.volume).toBe(70);
    expect(r.opinion.absent).toEqual(['l’âge', 'les notes de dégustation']);
    expect(r.opinion.aside).toEqual(['autre.ch (autre bouteille ou autre édition)']);
    expect(billed({ ...none, sites: [{ site: 'un.ch', state: 'lu' }], billed: false })).toBe(false);
  });
});
