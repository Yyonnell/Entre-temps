import { describe, expect, it } from 'vitest';
import { EMPTY_PREFS, MAX_RESULTS, recommend, recommendPicks, typeInText, typesInText } from '../../resources/ts/guest/advisor';
import { buildAssociations, buildSynonyms, indexBottle, search } from '../../resources/ts/guest/search';
import type { PublicBottle } from '../../resources/ts/guest/types';

function bottle(over: Partial<PublicBottle>): PublicBottle {
  return {
    id: over.name ?? 'x', name: 'x', brand: null, expression: null, producer: null, distillery: null, bottler: null,
    bottlerType: null, category: null, categoryKey: null, subcategory: null, country: null, region: null, abv: null,
    age: null, ageYears: null, vintage: null, bottledYear: null, edition: null, batch: null, cask: null, volumeMl: null,
    character: null, description: null, nose: null, palate: null, finish: null, story: null, storyTitle: null,
    typeDetails: [], tags: [], aromaFamilies: [], signature: [], axes: {}, certainty: {}, sources: [], externalRatings: [],
    addedAt: null, photo: { thumb: null, detail: null, transparent: false }, ...over,
  };
}

const sourced = (value: number) => ({ value, certainty: 'sourced' as const });
const AXES = [
  { key: 'fruite', label: 'Fruité' }, { key: 'douceur', label: 'Douceur perçue' }, { key: 'intensite', label: 'Intensité' },
  { key: 'fume', label: 'Fumé' }, { key: 'boise', label: 'Boisé' },
];

const peat = (code: string) => [{ key: 'peat_level', label: 'Tourbe', value: code, code }];
const CARD = [
  bottle({ name: 'Fruité doux', categoryKey: 'whisky', category: 'Whisky', typeDetails: peat('none'), axes: { fruite: sourced(5), douceur: sourced(4), fume: sourced(0) } }),
  bottle({ name: 'Tourbé fort', categoryKey: 'whisky', category: 'Whisky', typeDetails: peat('heavy'), axes: { fruite: sourced(1), fume: sourced(5) } }),
  bottle({ name: 'Inconnu', categoryKey: 'whisky', category: 'Whisky' }),
  bottle({ name: 'Rhum léger', categoryKey: 'rhum', category: 'Rhum', axes: { fruite: sourced(2), douceur: sourced(1), fume: sourced(0) } }),
];

const names = (r: ReturnType<typeof recommend>) => r.results.map((a) => a.bottle.name);

describe('goûts par type (décision 0083)', () => {
  const card = [
    bottle({ name: 'Whisky tourbé', categoryKey: 'whisky', category: 'Whisky', axes: { fume: sourced(5) } }),
    bottle({ name: 'Whisky net', categoryKey: 'whisky', category: 'Whisky', axes: { fume: sourced(0) } }),
    bottle({ name: 'Rhum tourbé', categoryKey: 'rhum', category: 'Rhum', axes: { fume: sourced(5) } }),
    bottle({ name: 'Rhum net', categoryKey: 'rhum', category: 'Rhum', axes: { fume: sourced(0) } }),
    bottle({ name: 'Gin net', categoryKey: 'gin', category: 'Gin', axes: { fume: sourced(3) } }),
  ];
  const profile = { axes: { fume: 3 }, byType: { whisky: { fume: 5 }, rhum: { fume: 1 } }, tasted: new Set<string>() } as const;

  it('compare chaque bouteille au goût pour son type, et les autres types au profil général', () => {
    const near = recommend(card, EMPTY_PREFS, AXES, undefined, {}, profile);
    expect(names(near).sort()).toEqual(['Gin net', 'Rhum net', 'Whisky tourbé']);
    const far = recommend(card, EMPTY_PREFS, AXES, undefined, {}, { ...profile, explore: true });
    expect(names(far).sort()).toEqual(['Rhum tourbé', 'Whisky net']);
    // Profil général vide : le goût d'un type suffit. Un curseur réglé à la main passe toujours devant.
    expect(names(recommend(card, EMPTY_PREFS, AXES, undefined, {}, { ...profile, axes: {} }))).toContain('Whisky tourbé');
    expect(names(recommend(card, { ...EMPTY_PREFS, axes: { fume: 1 } }, AXES, undefined, {}, profile))).toEqual(['Rhum net', 'Whisky net']);
  });

  it('reconnaît un seul type voulu, jamais un type refusé ni un fût', () => {
    const types = [{ key: 'whisky', label: 'Whisky' }, { key: 'rhum', label: 'Rhum' }, { key: 'cognac', label: 'Cognac' }];
    expect(typeInText('un rhum, sans whisky', types)).toBe('rhum');
    expect(typeInText('Whiskys fumés', types)).toBe('whisky');
    expect(typeInText('un whisky fini en fût de cognac', types)).toBe('whisky');
    expect(typeInText('whisky ou rhum', types)).toBeNull();
    expect(typeInText('fruité', types)).toBeNull();
    expect(typesInText('whisky ou rhum', types)).toEqual(['whisky', 'rhum']);
    expect(typeInText('un single malt', types)).toBe('whisky');
  });
  it('se tient aux types nommés, alias compris, sans dire que le mot est inconnu', () => {
    const card = [bottle({ name: 'W', categoryKey: 'whisky', category: 'Whisky' }), bottle({ name: 'R', categoryKey: 'rhum', category: 'Rhum' }), bottle({ name: 'G', categoryKey: 'gin', category: 'Gin' })];
    const names = (text: string, list: string[]) => recommend(card, { ...EMPTY_PREFS, text, types: list }, AXES);
    const scotch = names('un bon scotch', ['whisky']);
    expect(scotch.results.map((r) => r.bottle.name)).toEqual(['W']);
    expect(scotch.ignoredWords).not.toContain('scotch');
    expect(names('whisky ou rhum', ['whisky', 'rhum']).results.map((r) => r.bottle.name).sort()).toEqual(['R', 'W']);
  });
});

describe('Me conseiller : classement local', () => {
  it('sans préférence : sélection d’ouverture limitée, rien n’est écarté', () => {
    const r = recommend(CARD, EMPTY_PREFS, AXES);
    expect(r.neutral).toBe(true);
    expect(r.results.length).toBeLessThanOrEqual(MAX_RESULTS);
    expect(r.excluded).toBe(0);
  });

  it('un curseur élevé privilégie le profil marqué et explique la correspondance', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, axes: { fruite: 5 } }, AXES);
    expect(names(r)[0]).toBe('Fruité doux');
    expect(r.results[0].matches.join(' ')).toContain('Fruité');
    expect(names(r)).not.toContain('Tourbé fort');
  });

  it('un curseur faible privilégie un profil réellement faible, jamais un profil inconnu', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, axes: { douceur: 1 } }, AXES);
    expect(names(r)[0]).toBe('Rhum léger');
    expect(names(r)).not.toContain('Fruité doux');
    // Profil inconnu : non présenté comme faible (sous le seuil, ou signalé comme inconnu).
    const unknown = r.results.find((a) => a.bottle.name === 'Inconnu');
    if (unknown) expect(unknown.unknown.join(' ')).toContain('inconnu');
    expect(names(r).indexOf('Inconnu')).not.toBe(0);
  });

  it('exclusion explicite : « sans tourbe » écarte les références tourbées, signale l’incertitude', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, text: 'sans tourbe', category: 'whisky' }, AXES);
    expect(names(r)).not.toContain('Tourbé fort');
    expect(r.excluded).toBe(1);
    expect(r.considered).toBe(3);
    const unknown = r.results.find((a) => a.bottle.name === 'Inconnu');
    expect(unknown?.unknown.join(' ')).toContain('non confirmée');
  });

  it('type de spiritueux : seules les références de ce type', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, category: 'rhum', axes: { fruite: 2 } }, AXES);
    expect(names(r)).toEqual(['Rhum léger']);
  });

  it('résultat vide honnête quand rien ne correspond', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, category: 'rhum', axes: { fume: 5, fruite: 5 } }, AXES);
    expect(r.results).toEqual([]);
    expect(r.neutral).toBe(false);
  });

  it('mots inconnus de la carte : signalés, sans fausse correspondance', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, text: 'xylophone', axes: { fruite: 5 } }, AXES);
    expect(r.ignoredWords).toEqual(['xylophone']);
    expect(names(r)[0]).toBe('Fruité doux');
  });

  it('compromis dit sur la fiche', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, axes: { fruite: 5, douceur: 3 } }, AXES);
    const first = r.results.find((a) => a.bottle.name === 'Fruité doux');
    expect(first?.compromises.join(' ')).toContain('Douceur perçue un peu plus marqué');
  });

  it('exclusion d’un mot inconnu de la carte : signalée, jamais présentée comme absence garantie', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, text: 'sans vanille' }, AXES);
    expect(r.unusableExclusions).toEqual(['vanille']);
    expect(r.excluded).toBe(0);
    for (const a of r.results) expect(a.matches.join(' ')).not.toContain('vanille');
  });

  it('exclusion d’un mot présent ailleurs : écartée là où il figure, « non garantie » ailleurs', () => {
    const card = [...CARD, bottle({ name: 'Vanillé', categoryKey: 'rhum', description: 'Notes de vanille.', axes: { fruite: sourced(3) } })];
    const r = recommend(card, { ...EMPTY_PREFS, text: 'sans vanille' }, AXES);
    expect(names(r)).not.toContain('Vanillé');
    expect(r.excluded).toBe(1);
    const other = r.results.find((a) => a.bottle.name === 'Fruité doux');
    expect(other?.matches.join(' ')).not.toContain('vanille');
    expect(other?.unknown.join(' ')).toContain('absence non garantie');
  });

  it('notion structurée : absence attestée par la fiche distinguée de l’inconnu', () => {
    const r = recommend(CARD, { ...EMPTY_PREFS, text: 'sans tourbe', category: 'whisky' }, AXES);
    expect(r.results.find((a) => a.bottle.name === 'Fruité doux')?.matches.join(' ')).toContain('indiqué par la fiche');
    expect(r.results.find((a) => a.bottle.name === 'Inconnu')?.matches.join(' ') ?? '').not.toContain('sans tourbe');
  });

  it('« sans âge » : NAS déclaré retenu, âge renseigné (même XO sans chiffre) écarté, inconnu signalé', () => {
    const card = [
      bottle({ name: 'NAS', categoryKey: 'whisky', age: 'Sans mention d’âge' }),
      bottle({ name: 'Douze', categoryKey: 'whisky', age: '12 ans', ageYears: 12 }),
      bottle({ name: 'Cognac XO', categoryKey: 'cognac', age: 'XO' }),
      bottle({ name: 'Muet', categoryKey: 'whisky' }),
    ];
    const r = recommend(card, { ...EMPTY_PREFS, text: 'sans âge' }, AXES);
    expect(names(r).sort()).toEqual(['Muet', 'NAS']);
    expect(r.excluded).toBe(2);
    expect(r.results.find((a) => a.bottle.name === 'NAS')?.matches).toContain('sans mention d’âge (déclaré)');
    expect(r.results.find((a) => a.bottle.name === 'Muet')?.unknown).toContain('âge non renseigné');
  });
});

describe("Me conseiller : profil gustatif facultatif (lot 3d)", () => {
    it("sans profil, rien ne change ; avec profil, classement et repères proche, découverte, déjà dégusté", () => {
        expect(
            recommend(CARD, EMPTY_PREFS, AXES).results.every(
                (a) => a.kind === undefined,
            ),
        ).toBe(true);

        const profile = {
            axes: { fruite: 5 as const },
            tasted: new Set(["Rhum léger"]),
        };
        const r = recommend(CARD, EMPTY_PREFS, AXES, undefined, {}, profile);
        expect(r.neutral).toBe(false);
        expect(names(r)[0]).toBe("Fruité doux");
        expect(r.results[0].kind).toBe("close");
        expect(r.results[0].matches).toContain(
            "Fruité très marqué (ton profil)",
        );
        const kinds = Object.fromEntries(
            r.results.map((a) => [a.bottle.name, a.kind]),
        );
        expect(kinds["Inconnu"]).not.toBe("close"); // profil inconnu : jamais présenté comme proche
        expect(names(r)).not.toContain("Tourbé fort");
    });

    it("un curseur réglé à la main l’emporte sur le profil", () => {
        const profile = {
            axes: { fruite: 5 as const },
            tasted: new Set<string>(),
        };
        const r = recommend(
            CARD,
            { ...EMPTY_PREFS, axes: { fruite: 1 } },
            AXES,
            undefined,
            {},
            profile,
        );
        expect(names(r)[0]).toBe("Tourbé fort");
        expect(
            r.results
                .flatMap((a) => a.matches)
                .some((m) => m.includes("votre profil")),
        ).toBe(false);
    });

    it("une référence déjà dégustée est signalée comme telle", () => {
        const profile = {
            axes: { fruite: 5 as const },
            tasted: new Set(["Fruité doux"]),
            opinions: new Map([["Fruité doux", "Agréable"]]),
        };
        const r = recommend(CARD, EMPTY_PREFS, AXES, undefined, {}, profile);
        const known = r.results.find((a) => a.bottle.name === "Fruité doux");
        // La dernière appréciation s'ajoute au repère, elle ne le remplace pas.
        expect([known?.tasted, known?.kind]).toEqual(["Agréable", "close"]);
        expect(r.results.filter((a) => a.tasted !== undefined)).toHaveLength(1);
    });
});

describe('Mots-clés : synonymes et associations (lot 6d, revue ChatGPT de la PR 54)', () => {
  const card = [
    bottle({ name: 'Ambre vanillé', tags: ['Vanille'] }),
    bottle({ name: 'Sec', tags: ['Agrumes'] }),
    bottle({ name: 'Islay', categoryKey: 'whisky', typeDetails: peat('heavy'), axes: { fruite: sourced(1) } }),
  ];
  const synonyms = buildSynonyms([{ term: 'vanillé', tag: 'Vanille' }]);
  const associations = buildAssociations([
    { term: 'patissier', tag: 'Vanille' },
    { term: 'fume', tag: 'tourbe' },
  ]);

  it('une association rapproche une préférence positive, avec un crédit moindre et la raison', () => {
    const r = recommend(card, { ...EMPTY_PREFS, text: 'patissier' }, AXES, synonyms, {}, null, associations);
    expect(names(r)[0]).toBe('Ambre vanillé');
    expect(r.results[0].matches.join(' ')).toContain('proche de « patissier »');
  });

  it('elle vaut aussi pour une notion structurée : « fumé » rapproche une référence tourbée', () => {
    const r = recommend(card, { ...EMPTY_PREFS, text: 'fumé' }, AXES, synonyms, {}, null, associations);
    expect(names(r)[0]).toBe('Islay');
    expect(r.results[0].matches.join(' ')).toContain('proche de « fume » (tourbe)');
  });

  it('jamais une exclusion : « sans pâtissier » n’écarte pas une bouteille vanillée', () => {
    const r = recommend(card, { ...EMPTY_PREFS, text: 'sans patissier' }, AXES, synonyms, {}, null, associations);
    expect(r.excluded).toBe(0);
    expect(names(r)).toContain('Ambre vanillé');
  });

  it('et jamais la recherche de la carte, qui ne reçoit que les vrais synonymes', () => {
    const entries = card.map((b) => indexBottle(b));
    expect(search(entries, 'patissier', synonyms).map((b) => b.name)).toEqual([]);
    expect(search(entries, 'vanillé', synonyms).map((b) => b.name)).toEqual(['Ambre vanillé']);
  });
});

describe('Me conseiller : tolérance élargie (mandat du 27.12)', () => {
  const card = [
    bottle({ name: 'Pile', axes: { fruite: sourced(1.5), douceur: sourced(3) } }),
    bottle({ name: 'Voisin', axes: { fruite: sourced(3), douceur: sourced(3) } }),
    bottle({ name: 'Loin', axes: { fruite: sourced(5) } }),
    bottle({ name: 'Inconnu' }),
  ];
  const nearby = (r: ReturnType<typeof recommend>) => r.nearby.map((a) => a.bottle.name);

  it('axe isolé : la correspondance d’abord, le voisin (fruité 3 pour 2) en complément, ni l’inconnu ni le lointain', () => {
    const r = recommend(card, { ...EMPTY_PREFS, axes: { fruite: 2 } }, AXES);
    expect(names(r)).toEqual(['Pile']);
    expect(nearby(r)).toEqual(['Voisin']);
    expect(r.nearby[0].compromises.join(' ')).toContain('un peu plus marqué');
  });

  it('plusieurs axes : un voisin doit rester à un niveau près sur chaque axe et connu de la fiche', () => {
    const r = recommend(card, { ...EMPTY_PREFS, axes: { fruite: 2, douceur: 3 } }, AXES);
    expect(names(r)).toContain('Pile');
    expect([...names(r), ...nearby(r)]).not.toContain('Loin');
    expect(nearby(r)).not.toContain('Inconnu');
    expect(new Set([...names(r), ...nearby(r)]).size).toBe(names(r).length + nearby(r).length);
  });

  it('sans envie d’axe ou avec un mot qui ne correspond pas : aucun voisin', () => {
    expect(recommend(card, EMPTY_PREFS, AXES).nearby).toEqual([]);
    expect(recommend(card, { ...EMPTY_PREFS, text: 'tourbé', axes: { fruite: 2 } }, AXES).nearby).toEqual([]);
  });
});

describe('Me conseiller : rester dans son profil ou découvrir (décision 0066)', () => {
  const card = [
    bottle({ name: 'Habituel', axes: { fruite: sourced(4), fume: sourced(0) } }),
    bottle({ name: 'Dépaysant', typeDetails: peat('heavy'), axes: { fruite: sourced(1), fume: sourced(5) } }),
    bottle({ name: 'Connu', axes: { fruite: sourced(0), fume: sourced(5) } }),
    bottle({ name: 'Muet' }),
  ];
  const tasted = new Set([card[2].id]);
  const profile = { axes: { fruite: 4, fume: 1 }, tasted } as const;

  it('dans son profil : l’habituel d’abord ; ailleurs : ce qui s’en écarte, sans le déjà dégusté ni l’inconnu', () => {
    expect(names(recommend(card, EMPTY_PREFS, AXES, undefined, {}, profile))[0]).toBe('Habituel');
    const far = recommend(card, EMPTY_PREFS, AXES, undefined, {}, { ...profile, explore: true });
    expect(names(far)).toEqual(['Dépaysant']);
    expect(far.results[0].kind).toBe('discovery');
    expect(far.results[0].matches.join(' ')).toContain('plus marqué que tes habitudes : Fumé');
  });

  it('une envie satisfaite garde visible une fiche sans donnée commune, sans l’appeler découverte', () => {
    const muted = [...card, bottle({ name: 'Tourbé muet', typeDetails: peat('heavy') })];
    for (const axes of [profile.axes, {}]) {
      const r = recommend(muted, { ...EMPTY_PREFS, text: 'tourbé' }, AXES, undefined, {}, { axes, tasted, explore: true });
      const found = r.results.find((a) => a.bottle.name === 'Tourbé muet');
      expect(found).toBeDefined();
      expect(found!.kind).toBeUndefined();
      expect(r.results.filter((a) => a.kind === 'discovery').map((a) => a.bottle.name)).toEqual(Object.keys(axes).length > 0 ? ['Dépaysant'] : []);
    }
  });

  it('une exclusion ou une envie explicite reste prioritaire en découverte', () => {
    const far = { ...profile, explore: true };
    expect(names(recommend(card, { ...EMPTY_PREFS, axes: { fume: 1 } }, AXES, undefined, {}, far))).not.toContain('Dépaysant');
    expect(names(recommend(card, { ...EMPTY_PREFS, text: 'sans tourbe' }, AXES, undefined, {}, far))).not.toContain('Dépaysant');
  });
});

describe('Me conseiller : recommandations du sommelier IA replacées dans la carte (décision 0075)', () => {
  const picks = [
    { id: 'Rhum léger', reasons: ['Léger et net.'] },
    { id: 'Tourbé fort', reasons: ['Fumée franche.'] },
    { id: 'Fruité doux', reasons: ['Fruit mûr.'] },
    { id: 'Hors carte', reasons: ['Invention.'] },
  ];
  const place = (prefs: Parameters<typeof recommend>[1], profile: Parameters<typeof recommend>[5] = null) => recommendPicks(picks, CARD, prefs, AXES, undefined, {}, profile);
  const ids = (list: ReturnType<typeof place>) => list.map((a) => a.bottle.name);

  it('garde l’ordre de l’IA et ses raisons, même sous le seuil local, sans référence hors carte', () => {
    const r = place({ ...EMPTY_PREFS, axes: { fruite: 5 } });
    expect(ids(r)).toEqual(['Rhum léger', 'Tourbé fort', 'Fruité doux']);
    expect(r[1].ai).toEqual(['Fumée franche.']);
    expect(r[1].compromises.join(' ')).toContain('Fruité');
  });

  it('une référence répétée ne donne qu’une carte ; deux éditions distinctes en gardent deux', () => {
    const card = [bottle({ id: 'a', name: 'Même nom', abv: 40 }), bottle({ id: 'b', name: 'Même nom', abv: 46 })];
    const twice = ['a', 'b', 'a'].map((id) => ({ id, reasons: [id] }));
    expect(recommendPicks(twice, card, EMPTY_PREFS, AXES).map((a) => a.bottle.id)).toEqual(['a', 'b']);
  });

  it('retire ce que le type ou une exclusion écarte', () => {
    expect(ids(place({ ...EMPTY_PREFS, text: 'sans tourbe', category: 'whisky' }))).toEqual(['Fruité doux']);
  });

  it('avec un profil : l’ordre de l’IA reste ; « découvrir » retire ce qui est déjà au carnet', () => {
    const profile = { axes: { fruite: 5, douceur: 4 } as const, tasted: new Set(['Rhum léger']) };
    expect(ids(place(EMPTY_PREFS, profile))).toEqual(['Rhum léger', 'Tourbé fort', 'Fruité doux']);
    expect(ids(place(EMPTY_PREFS, { ...profile, explore: true }))).not.toContain('Rhum léger');
  });
});
