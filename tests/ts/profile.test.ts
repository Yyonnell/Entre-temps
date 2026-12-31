import { describe, expect, it } from 'vitest';
import type { EnabledProfile, ProfileAxis } from '../../resources/ts/guest/notebook';
import { tasteSummary } from '../../resources/ts/guest/profile';

const axis = (key: string, effective: number | null, liked: number, disliked = 0, more: Partial<ProfileAxis> = {}): ProfileAxis => ({
  key, label: key, suggested: effective, trend: null, correction: null, effective, confidence: 'moyenne', liked: Array(liked).fill('x'), disliked: Array(disliked).fill('y'), ...more,
});
const profile = (liked: number, disliked: number, axes: ProfileAxis[], more: Partial<EnabledProfile> = {}): EnabledProfile => ({
  enabled: true, shared: true, liked: [], disliked: [], basis: { liked, disliked, unrated: 0, tastings: liked + disliked }, axes, families: { liked: [], disliked: [] }, perception: [], categories: [], types: [], confidence: 'moyenne', ...more,
});

describe('Synthèse du profil gustatif', () => {
  it('ne cite que les axes étayés, dit les avis partagés et n’invente rien', () => {
    const s = tasteSummary(profile(4, 2, [axis('Fumé', 5, 3), axis('Boisé', 4, 1), axis('Douceur', 1, 2, 1, { trend: 'down' }), axis('Fruité', 4, 2, 2), axis('Épices', 4, 0, 0, { correction: 4 }), axis('Fraîcheur', null, 2, 0, { correction: 'ignore' })]));
    expect(s).toMatchObject({ building: false, hidden: false, judged: 6, high: ['fumé', 'épices'], low: ['douceur'], mixed: ['fruité'] });
  });

  it('reste en construction avec trop peu d’avis, et sans échelles pour un type', () => {
    expect(tasteSummary(profile(1, 1, [axis('Fumé', 5, 1)]))).toMatchObject({ building: true, hidden: false });
    expect(tasteSummary(profile(2, 0, [axis('Fumé', 5, 2)], { type: { key: 'whisky', label: 'Whisky', min: 3 } }))).toMatchObject({ building: true, hidden: true });
    expect(tasteSummary(profile(0, 0, []))).toMatchObject({ building: true, hidden: true, judged: 0 });
  });
});
