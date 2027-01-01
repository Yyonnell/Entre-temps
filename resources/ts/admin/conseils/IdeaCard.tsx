import { useRef, useState } from 'react';
import { Icon } from '../../shared/Icon';
import { chf } from '../../shared/money';
import { MerchantPrice } from './OfferResult';
import type { PricedOffer } from './offerResult';

/** La bouteille, entière : photo de la collection, sinon celle de l'offre exacte ; sinon un dessin neutre. `zoom` : nom, si elle s'agrandit. */
export function BottlePicture({ own, offer, zoom }: { own?: string | null; offer?: string | null; zoom?: string }) {
  const [failed, setFailed] = useState<string | null>(null);
  const dialog = useRef<HTMLDialogElement>(null);
  const src = own ?? offer ?? null;
  if (!src || failed === src)
    return (
      <span className="offer-photo">
        <Icon name="bottle" />
      </span>
    );
  const image = <img src={src} alt="" draggable={false} onError={() => setFailed(src)} />;
  if (!zoom) return <span className="offer-photo">{image}</span>;
  return (
    <>
      <button type="button" className="offer-photo" aria-label={`Agrandir la photo de ${zoom}`} onClick={() => dialog.current?.showModal()}>
        {image}
      </button>
      <dialog ref={dialog} className="photo-dialog" aria-label={`Photo de ${zoom}`} onClick={() => dialog.current?.close()}>
        <img src={src} alt={zoom} />
        <button type="button" className="round" aria-label="Fermer la photo">
          ×
        </button>
      </dialog>
    </>
  );
}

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
  /** Dernière note de l'hôte connecté, si c'est bien cette bouteille. */
  last_score?: number | null;
}
/** Ce que « Analyser » reprend : la référence exacte et l'offre vue. */
export interface Prefill {
  name: string;
  category: string | null;
  offer: PricedOffer | null;
}
const KNOWN = { collection: 'Déjà dans votre collection', terminee: 'Déjà eue, terminée', voisine: 'Proche d’une de vos bouteilles : vérifiez l’édition' };

/** Une bouteille suggérée (décision 0087) : ce qu'on en sait, pourquoi, et le prix trouvé. Aucun prix ni total deviné. */
export function IdeaCard({ idea: i, offer, reason, badge, onAnalyse }: { idea: Suggested; badge?: string; offer?: PricedOffer | null; reason?: string; onAnalyse: () => void }) {
  const abv = i.abv ?? offer?.abv ?? null;
  const facts = [i.type, abv === null ? null : `${String(abv).replace('.', ',')} %`].filter(Boolean).join(' · ');
  return (
    <li className="offer-card idea-card">
      <BottlePicture own={i.known === 'voisine' ? null : i.thumb} offer={offer?.image} />
      <div className="idea-body">
        {badge && <span className="idea-badge">{badge}</span>}
        <h4>{i.name}</h4>
        {facts && <p className="muted small">{facts}</p>}
        {i.known && <p className="idea-known small">{KNOWN[i.known]}{i.last_score != null && `, notée ${i.last_score}/100`}</p>}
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
          <button type="button" className="btn btn-primary" aria-label={`Analyser ${i.name}`} onClick={onAnalyse}>
            {offer ? 'Analyser cette offre' : 'Analyser'}
          </button>
        </div>
      </div>
    </li>
  );
}
