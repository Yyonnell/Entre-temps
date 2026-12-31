import { Icon } from '../../shared/Icon';
import { chf } from '../../shared/money';
import { MerchantPrice } from './OfferResult';
import type { PricedOffer } from './offerResult';

export interface Suggested {
  name: string;
  /** Type et degré : seulement ce que le nom écrit. */
  type?: string | null;
  abv?: number | null;
  why: string | null;
  check: string | null;
  /** Comparaison faite sur le serveur de l'hôte, jamais par l'IA. */
  known?: 'collection' | 'terminee' | 'voisine' | null;
  thumb?: string | null;
}
/** Ce que « Analyser » reprend : la référence exacte et l'offre vue. */
export interface Prefill {
  name: string;
  category: string | null;
  offer: PricedOffer | null;
}
const KNOWN = { collection: 'Déjà dans votre collection', terminee: 'Déjà eue, terminée', voisine: 'Proche d’une de vos bouteilles : vérifiez l’édition' };

/** Une bouteille suggérée (décision 0087) : ce qu'on en sait, pourquoi, et le prix trouvé. Aucun prix ni total deviné. */
export function IdeaCard({ idea: i, offer, reason, onAnalyse }: { idea: Suggested; offer?: PricedOffer | null; reason?: string; onAnalyse: () => void }) {
  const abv = i.abv ?? offer?.abv ?? null;
  const facts = [i.type, abv === null ? null : `${String(abv).replace('.', ',')} %`].filter(Boolean).join(' · ');
  return (
    <li className="offer-card idea-card">
      <span className="offer-photo">{i.thumb ? <img src={i.thumb} alt="" draggable={false} /> : <Icon name="bottle" />}</span>
      <div className="idea-body">
        <h4>{i.name}</h4>
        {facts && <p className="muted small">{facts}</p>}
        {i.known && <p className="idea-known small">{KNOWN[i.known]}</p>}
        {i.why && <p>{i.why}</p>}
        {offer && (
          <div className="idea-price">
            <p>
              <MerchantPrice offer={offer} />
            </p>
            {offer.delivery_chf === null ? (
              <p className="muted small">Livraison inconnue : total à vérifier chez le marchand.</p>
            ) : (
              offer.payable_chf !== offer.amount_chf && (
                <p>
                  Total : <strong className="amount">{chf(offer.payable_chf)}</strong>
                </p>
              )
            )}
          </div>
        )}
        {reason && <p className="muted small">{reason}</p>}
        {i.check && <p className="muted small">À vérifier : {i.check}</p>}
        <div className="idea-actions">
          {offer && (
            <a className="btn btn-pill" href={offer.source_url} target="_blank" rel="noopener noreferrer nofollow" aria-label={`Voir l’offre pour ${i.name}`}>
              Voir l’offre
            </a>
          )}
          <button type="button" className="btn btn-pill" aria-label={`Analyser ${i.name}`} onClick={onAnalyse}>
            Analyser
          </button>
        </div>
      </div>
    </li>
  );
}
