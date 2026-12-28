import { describe, expect, it } from 'vitest';
import { offerUrl } from '../../resources/ts/admin/conseils/offer';
import { backLink, isHome } from '../../resources/ts/admin/sections';
import { longestWord } from '../../resources/ts/guest/names';

const em = (name: string) => Number((longestWord(name) as Record<string, string>)['--longest']);

describe('retouches du 28.12', () => {
  it('distingue une adresse d’un nom de bouteille', () => {
    expect(offerUrl('  https://exemple.test/offre?x=1 ')).toBe('https://exemple.test/offre?x=1');
    expect(offerUrl('www.exemple.test/a')).toBe('https://www.exemple.test/a');
    for (const name of ['Glen Exemple 12 ans', 'Rhum n° 5', 'https://moi:x@exemple.test/', 'javascript:alert(1)', 'http://', 'https://a b.test']) {
      expect(offerUrl(name)).toBeNull();
    }
  });

  it('mesure le mot le plus long, coupures aux espaces et traits d’union', () => {
    expect(em('Rhum agricole vieux')).toBe(em('agricole'));
    expect(em('Saint-Exemple')).toBe(em('Exemple'));
    expect(em('')).toBe(1);
  });

  it('ramène à l’espace de gestion depuis les écrans ouverts à l’accueil', () => {
    for (const path of ['statistiques', 'degustations', 'avis', 'acces', 'qualite', 'parametres']) {
      expect(backLink(`/gestion/${path}`)).toEqual({ to: '/gestion', label: 'Espace de gestion' });
      expect(isHome(`/gestion/${path}`)).toBe(false);
    }
  });
});
