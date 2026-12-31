import { describe, expect, it } from 'vitest';
import { synthesis } from '../../resources/ts/admin/conseils/TastesPage';

/** « L'analyse de Charles » (décision 0096) : une phrase tirée des conclusions établies, aucune sans elles. */
describe('Mes goûts : phrase de synthèse calculée', () => {
  const c = (side: 'liked' | 'disliked', statement: string, family?: string) => ({ key: statement, side, statement, family });
  it('ne dit rien sans conclusion', () => {
    expect(synthesis([])).toBeNull();
  });
  it('réunit les familles et les tendances, sans rien ajouter', () => {
    expect(synthesis([c('liked', 'Famille fruité', 'fruite'), c('liked', 'Famille boisé', 'boise'), c('liked', 'Douceur présent'), c('disliked', 'Fumé marqué')])).toBe(
      'Vos préférences vont vers les arômes fruité et boisé, ainsi que « douceur présent ». Avec une réserve pour « fumé marqué ».',
    );
    expect(synthesis([c('disliked', 'Famille fumé', 'fume')])).toBe('Aucune préférence nette encore, mais une réserve pour les arômes fumé.');
  });
});
