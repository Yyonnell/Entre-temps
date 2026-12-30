import type { ReactNode } from 'react';
import { chf } from '../../shared/money';
import { type Analysis, AnalysisDetails, cap } from './AnalysisView';
import { type Market, type MarketOffer, type Opinion, type Point, day, delivery, priceInterest, signed } from './offerResult';

interface Props {
  analysis: Analysis;
  opinion: Opinion | null;
  /** Ce que la recherche ou la reconnaissance n'a pas pu donner, dit une seule fois. */
  notice: string | null;
  facts: { label: string; value: string }[];
  price: number | null;
  volume: number | null;
  otherPrice: number | null;
  market: Market | 'loading' | null;
  busy: boolean;
  onStandardFormat: () => void;
  children: ReactNode;
}

const Out = ({ href, children }: { href: string; children: ReactNode }) => (
  <a href={href} target="_blank" rel="noopener noreferrer nofollow">
    {children}
  </a>
);
const Points = ({ title, list }: { title: string; list: Point[] }) =>
  list.length === 0 ? null : (
    <div>
      <h4>{title}</h4>
      <ul>
        {list.map((p) => (
          <li key={p.text}>
            {p.text}
            {p.url && p.site && (
              <span className="small">
                {' '}
                <Out href={p.url}>{p.site}</Out>
              </span>
            )}
          </li>
        ))}
      </ul>
    </div>
  );

/** Un prix relevé, avec tout ce qui permet de le comparer : format, équivalent pour 70 cl, livraison, date et vendeur. */
export function MerchantPrice({ offer: o }: { offer: Omit<MarketOffer, 'comparable'> }) {
  return (
    <>
      <span className="amount">{chf(o.amount_chf)}</span>
      {o.volume_cl === null ? ' (format non précisé)' : ` les ${o.volume_cl} cl`}
      {o.per_70cl !== null && o.volume_cl !== 70 && (
        <>
          , soit <span className="amount">{chf(o.per_70cl)}</span> pour 70 cl
        </>
      )}{' '}
      chez <Out href={o.source_url}>{o.merchant}</Out>
      <span className="muted small">
        {' '}
        {o.abv === null ? 'degré non précisé' : `${o.abv} %`} · {o.status ?? 'disponibilité non précisée'} · {delivery(o.delivery_chf, chf)} · relevé le {day(o.observed_on)}
      </span>
    </>
  );
}

function PriceBlock({ price, volume, otherPrice, market, busy, onStandardFormat }: Pick<Props, 'price' | 'volume' | 'otherPrice' | 'market' | 'busy' | 'onStandardFormat'>) {
  const m = market === 'loading' ? null : market;
  const c = m?.comparison ?? null;
  return (
    <section className="offer-price" data-testid="offre-prix" aria-label="Prix" aria-busy={market === 'loading'}>
      <h4>Prix</h4>
      <dl className="offer-price-grid">
        <div>
          <dt>Votre prix</dt>
          <dd>
            {price === null ? '–' : <strong className="amount">{chf(price)}</strong>}
            <span className="muted small">{price === null ? 'non indiqué' : volume === null ? 'format à préciser' : `pour ${volume} cl`}</span>
            {c?.seen_chf != null && volume !== 70 && (
              <span className="muted small">
                soit <span className="amount">{chf(c.seen_chf)}</span> pour 70 cl
              </span>
            )}
          </dd>
        </div>
        <div>
          <dt>Prix relevés</dt>
          <dd>
            {m?.range ? (
              <>
                <strong>
                  {m.range.min === m.range.max ? <span className="amount">{chf(m.range.min)}</span> : <><span className="amount">{chf(m.range.min)}</span> à <span className="amount">{chf(m.range.max)}</span></>}
                </strong>
                <span className="muted small">pour 70 cl, {m.range.sources} vendeurs</span>
              </>
            ) : c ? (
              <>
                <strong className="amount">{chf(c.reference_chf)}</strong>
                <span className="muted small">pour 70 cl, un seul vendeur : ce n’est pas une fourchette</span>
              </>
            ) : (
              <>
                –<span className="muted small">{market === 'loading' ? 'recherche en cours…' : 'aucun prix comparable'}</span>
              </>
            )}
          </dd>
        </div>
        <div>
          <dt>Écart</dt>
          <dd>
            {c?.gap_chf != null && c.gap_percent != null ? (
              <>
                <strong className="amount">{signed(c.gap_chf, chf(Math.abs(c.gap_chf)))}</strong>
                <span className="muted small">
                  {signed(c.gap_percent, `${Math.abs(c.gap_percent)} %`)} pour 70 cl, par rapport {c.reference.startsWith('moyenne') ? 'à la' : 'au'} {c.reference}
                </span>
              </>
            ) : (
              <>
                –<span className="muted small">{market === 'loading' ? '' : price === null ? 'sans votre prix' : c ? 'format à préciser' : 'rien à comparer'}</span>
              </>
            )}
          </dd>
        </div>
      </dl>
      {otherPrice !== null && (
        <p className="small" data-testid="offre-prix-lu">
          Prix lu sur l’offre : <span className="amount">{chf(otherPrice)}</span>. Le prix que vous avez saisi est utilisé.
        </p>
      )}
      {price !== null && volume === null && (
        <p className="small">
          <button type="button" className="btn-link" disabled={busy} onClick={onStandardFormat}>
            C’est une bouteille de 70 cl
          </button>
        </p>
      )}
      {m?.message && <p className="muted small">{m.message}</p>}
      {m && m.observations.length > 0 && (
        <ul className="price-list" data-testid="offre-marchands">
          {m.observations.map((o) => (
            <li key={o.source_url}>
              <MerchantPrice offer={o} />
              {!o.comparable && <span className="muted small"> · non compté{o.doubt ? ' : édition à confirmer' : ''}</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

/**
 * Résultat unique d'une offre (décision 0085) : l'avis et sa raison, la bouteille, le prix, puis vos goûts et votre collection.
 * L'intérêt pour les goûts et celui du prix sont deux conclusions distinctes ; sources et calculs se déplient.
 */
export function OfferResult({ analysis: a, opinion, notice, facts, children, ...price }: Props) {
  const d = a.dimensions;
  const against = ['Peu d’intérêt pour ta collection', 'À découvrir avant de décider'].includes(a.verdict);
  const [reason] = against ? [...a.counter, ...a.reasons] : [...a.reasons, ...a.counter];
  return (
    <div className="advice-result" role="status">
      <h3>{a.name}</h3>
      <div data-testid="analyse-synthese">
        <p className="offer-verdict">
          <strong>{a.verdict}</strong>
          {reason ? <span>{reason}</span> : a.missing.length > 0 && <span className="muted">Pour trancher, il manque : {a.missing.join(', ')}.</span>}
        </p>
        <p className="small">Prix : {price.market === 'loading' ? 'comparaison en cours…' : priceInterest(price.price, price.market)}</p>
      </div>
      {notice && (
        <p className="notice small" data-testid="offre-notice">
          {notice}
        </p>
      )}
      {(opinion || facts.length > 0) && (
        <section data-testid="offre-avis" aria-label="La bouteille">
          <h4>La bouteille</h4>
          {opinion?.auto && <p className="small">Bouteille reconnue par l’IA d’après votre saisie : si ce n’est pas elle, corrigez le nom.</p>}
          {opinion?.about && <p>{opinion.about}</p>}
          {facts.length > 0 && (
            <dl className="offer-facts">
              {facts.map((f) => (
                <div key={f.label}>
                  <dt>{f.label}</dt>
                  <dd>{f.value}</dd>
                </div>
              ))}
            </dl>
          )}
          {opinion && <p className="muted small">{opinion.source}.</p>}
        </section>
      )}
      <PriceBlock {...price} />
      <section data-testid="offre-gouts" aria-label="Pour vous">
        <h4>Vos goûts</h4>
        <p>
          <strong>{d.affinite.level === 'inconnue' ? (d.affinite.bottle_profile === false ? 'Adéquation à préciser' : 'Adéquation inconnue') : `Adéquation ${d.affinite.level}`}</strong>{' '}
          <span className="muted small">
            {d.affinite.level === 'inconnue'
              ? d.affinite.bottle_profile === false
                ? 'Le goût de cette bouteille n’est pas connu.'
                : 'Vos évaluations ne permettent pas encore de comparer.'
              : `(fiabilité de vos goûts : ${d.affinite.confidence}${a.estimated ? ' ; profil de la bouteille estimé' : ''})`}
            {d.affinite.category_note && ` Repère : ${d.affinite.category_note}`}
          </span>
        </p>
        <h4>Votre collection</h4>
        <p>
          {cap(d.complementarite)}
          {d.diversification && <span className="muted small"> · {d.diversification}</span>}
        </p>
      </section>
      {opinion && (
        <>
          <Points title="Qualités" list={opinion.qualities} />
          <Points title="Points de vigilance" list={opinion.cautions} />
        </>
      )}
      <details className="advice-more">
        <summary>Sources et détail de l’analyse</summary>
        {opinion && opinion.sources.length > 0 && (
          <p className="small">
            Sites lus :{' '}
            {opinion.sources.map((s, i) => (
              <span key={s.url}>
                {i > 0 && ', '}
                <Out href={s.url}>{s.site}</Out>
              </span>
            ))}
          </p>
        )}
        {opinion && opinion.passages.length > 0 && (
          <ul className="small">
            {opinion.passages.map((p, i) => (
              <li key={`${p.label}-${i}`}>
                {p.label} : « {p.passage} » <Out href={p.url}>source</Out>
              </li>
            ))}
          </ul>
        )}
        <AnalysisDetails analysis={a} brief />
      </details>
      <p className="muted">La décision vous appartient.</p>
      {children}
    </div>
  );
}
