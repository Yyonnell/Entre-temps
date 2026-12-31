import type { Affinity, Neighbour, Verdict } from './affinity';
import { Photo } from './CardView';

const TITLES: Record<'tu' | 'vous', Record<Verdict, string>> = {
  tu: {
    close: 'Dans tes goûts',
    mixed: 'En partie dans tes goûts',
    far: 'Loin de tes habitudes : à découvrir',
    unknown: 'Pas encore assez d’éléments pour le dire',
  },
  vous: {
    close: 'Dans vos goûts',
    mixed: 'En partie dans vos goûts',
    far: 'Loin de vos habitudes : à découvrir',
    unknown: 'Pas encore assez d’éléments pour le dire',
  },
};

/** Accord avec les goûts, calculé par l'application à partir des avis enregistrés : jamais présenté comme une réponse de l'IA. */
export function AffinitySection({ affinity: a, voice, basis }: { affinity: Affinity; voice: 'tu' | 'vous'; basis: string }) {
  return (
    <section className="fiche-section" aria-labelledby="accord-gouts" data-section="accord" data-testid="fiche-accord">
      <h3 id="accord-gouts">{voice === 'tu' ? 'Selon tes goûts' : 'Selon mes goûts'}</h3>
      <p>
        <strong>{TITLES[voice][a.verdict]}</strong>
      </p>
      {a.close.length > 0 && <p className="small">Comme {voice === 'tu' ? 'tu aimes' : 'vous aimez'} : {a.close.join(', ')}</p>}
      {a.apart.length > 0 && <p className="small">Différent : {a.apart.join(', ')}</p>}
      <p className="footnote">{basis}</p>
    </section>
  );
}

export function SimilarSection({ list, onOpen }: { list: Neighbour[]; onOpen: (id: string) => void }) {
  if (list.length === 0) return null;
  return (
    <section className="fiche-section" aria-labelledby="voisines" data-section="voisines" data-testid="fiche-voisines">
      <h3 id="voisines">Bouteilles similaires</h3>
      <ul className="similar-list">
        {list.map(({ bottle, why }) => (
          <li key={bottle.id}>
            <button type="button" onClick={() => onOpen(bottle.id)}>
              <Photo bottle={bottle} size="list" />
              <span>
                <strong>{bottle.name}</strong>
                <span className="muted small">{why.join(' · ')}</span>
              </span>
            </button>
          </li>
        ))}
      </ul>
    </section>
  );
}
