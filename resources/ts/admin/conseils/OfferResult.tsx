import { type ReactNode, useState } from 'react';
import { CHARLES } from '../../shared/charles';
import { Icon } from '../../shared/Icon';
import { chf } from '../../shared/money';
import { type Analysis, AnalysisDetails, cap } from './AnalysisView';
import { BottlePicture } from './IdeaCard';
import { TasteScales } from './TasteScales';
import { type Market, type MarketOffer, type Opinion, type Point, day, delivery, priceInterest, recommendation, signed } from './offerResult';

interface Props {
  analysis: Analysis;
  opinion: Opinion | null;
  /** Ce que la recherche ou la reconnaissance n'a pas pu donner, dit une seule fois. */
  notice: string | null;
  facts: { label: string; value: string }[];
  price: number | null;
  volume: number | null;
  otherPrice: number | null;
  /** Photo de l'offre exacte, quand l'hôte n'a pas la sienne. */
  picture: string | null;
  market: Market | 'loading' | null;
  busy: boolean;
  onStandardFormat: () => void;
  /** Rouvre la demande, prix compris. */
  onEdit: () => void;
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

function PriceBlock({ price, volume, otherPrice, market, busy, onStandardFormat, onEdit }: Pick<Props, 'price' | 'volume' | 'otherPrice' | 'market' | 'busy' | 'onStandardFormat' | 'onEdit'>) {
  const m = market === 'loading' ? null : market;
  const c = m?.comparison ?? null;
  return (
    <section className="offer-card offer-price" data-testid="offre-prix" aria-label="Prix" aria-busy={market === 'loading'}>
      <h4>Prix comparés</h4>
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
      <p className="offer-price-more">
        <button type="button" className="link-button" disabled={busy} onClick={onEdit}>
          {price === null ? 'Indiquer un prix' : 'Modifier le prix'}
        </button>
      </p>
      {m && m.observations.length > 0 && (
        <details className="offer-prices">
          <summary>Voir les prix relevés ({m.observations.length})</summary>
          {(
            [
              ['offre-marchands', null, m.observations.filter((o) => o.comparable)],
              ['offre-non-comparables', 'Offres proches, non comparées', m.observations.filter((o) => !o.comparable)],
            ] as const
          ).map(
            ([id, title, list]) =>
              list.length > 0 && (
                <div key={id}>
                  {title && <p className="small"><strong>{title}</strong></p>}
                  <ul className="price-list" data-testid={id}>
                    {list.map((o) => (
                      <li key={o.source_url}>
                        <MerchantPrice offer={o} />
                        {!o.comparable && <span className="muted small"> · non compté{o.doubt ? ' : édition à confirmer' : ''}</span>}
                      </li>
                    ))}
                  </ul>
                </div>
              ),
          )}
        </details>
      )}
    </section>
  );
}

/** Caractéristiques, dégustation, sources et vigilance : le même détail pour une offre et pour une envie gardée. */
export function BottleNotes({ analysis: a, opinion, details }: { analysis: Analysis; opinion: Opinion | null; details: { label: string; value: string }[] }) {
  return (
    <>
      <details className="offer-card advice-more" data-testid="offre-caracteristiques">
        <summary>Caractéristiques et dégustation</summary>
        {opinion?.about && <p>{opinion.about}</p>}
        {details.length > 0 && (
          <dl className="offer-facts">
            {details.map((f) => (
              <div key={f.label}>
                <dt>{f.label}</dt>
                <dd>{f.value}</dd>
              </div>
            ))}
          </dl>
        )}
        {opinion && <Points title="Qualités" list={opinion.qualities} />}
        {!opinion?.about && details.length === 0 && !opinion?.qualities.length && <p className="muted">Rien de plus n’est connu sur cette bouteille.</p>}
        {opinion?.read && (opinion.absent?.length ?? 0) > 0 && <p className="muted small">Non trouvé sur les sites lus : {opinion.absent!.join(', ')}. Ce n’est pas un défaut de la bouteille.</p>}
      </details>
      <details className="offer-card advice-more" data-testid="offre-sources">
        <summary>Sources et points de vigilance</summary>
        {opinion && <Points title="Points de vigilance" list={opinion.cautions} />}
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
        {(opinion?.aside?.length ?? 0) > 0 && <p className="muted small">Sites écartés : {opinion!.aside!.join(', ')}.</p>}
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
    </>
  );
}

/**
 * Résultat unique d'une offre (décisions 0085 et 0086) : la bouteille, la recommandation, le prix, vos goûts, votre collection ;
 * le détail et les sources se déplient. L'intérêt pour les goûts et celui du prix sont deux conclusions distinctes.
 */
export function OfferResult({ analysis: a, opinion, notice, facts, picture, children, ...price }: Props) {
  const d = a.dimensions;
  const [all, setAll] = useState(false);
  const against = ['Peu d’intérêt pour ta collection', 'Peu d’intérêt pour votre collection', 'À découvrir avant de décider'].includes(a.verdict);
  const [reason] = against ? [...a.counter, ...a.reasons] : [...a.reasons, ...a.counter];
  const value = (label: string) => facts.find((f) => f.label === label)?.value;
  const identity = [[value('Type'), value('Origine')], [value('Âge'), value('Degré')]].map((l) => l.filter(Boolean).join(' · ')).filter(Boolean);
  const details = facts.filter((f) => !['Type', 'Origine', 'Âge', 'Degré'].includes(f.label));
  const scales = a.scales ?? [];
  const compared = scales.some((s) => s.host !== null && s.bottle !== null);
  const near = all ? a.similar : a.similar.slice(0, 4);
  const taste = d.affinite.level === 'inconnue' ? 'à préciser' : d.affinite.level;
  const why = () => {
    if (d.affinite.bottle_profile === false) return 'Le goût de cette bouteille n’est pas connu.';
    if (d.affinite.scope === 'aucun') return '';
    if (d.affinite.level === 'inconnue') return compared ? 'Vos évaluations ne permettent pas encore de conclure.' : 'Vos évaluations ne permettent pas encore de comparer.';
    return `(fiabilité de vos goûts : ${d.affinite.confidence}${a.estimated ? ' ; profil de la bouteille estimé' : ''})`;
  };
  const partial = notice !== null || a.missing.length > 0;
  return (
    <div className="advice-result" role="status">
      <p className="small muted offer-state">{partial ? 'Analyse partielle' : 'Analyse complète'}</p>
      <header className="offer-card offer-id" data-testid="offre-avis">
        <BottlePicture own={a.own_thumb} offer={picture} zoom={a.name} />
        <div>
          <h3>{a.name}</h3>
          {identity.map((l) => (
            <p key={l}>{l}</p>
          ))}
          {opinion?.auto && <p className="small">Bouteille reconnue par l’IA d’après votre saisie : si ce n’est pas elle, corrigez le nom.</p>}
          {opinion && <p className="muted small">{opinion.source}.</p>}
        </div>
      </header>
      <section className="offer-card offer-verdict" data-testid="analyse-synthese" aria-label={`L’avis de ${CHARLES}`}>
        <h4 className="with-bow">
          <Icon name="bow" className="charles-bow" />
          L’avis de {CHARLES}
        </h4>
        <strong>{recommendation(a.verdict, price.price, price.market)}</strong>
        {reason ? <p>{reason}</p> : a.missing.length > 0 && <p className="muted">Pour trancher, il manque : {a.missing.join(', ')}.</p>}
        <p className="muted small">{opinion ? 'Calculé d’après vos évaluations, avec les informations réunies par l’IA.' : 'Calculé d’après vos évaluations, sans IA.'}</p>
        <ul className="offer-interests">
          <li>
            <span className="muted">Goût</span> {taste}
          </li>
          <li>
            <span className="muted">Prix</span> {price.market === 'loading' ? 'comparaison en cours…' : priceInterest(price.price, price.market)}
          </li>
        </ul>
      </section>
      {notice && (
        <p className="notice small" data-testid="offre-notice">
          {notice}
        </p>
      )}
      {/* Le goût d'abord, le prix ensuite (décision 0097). */}
      <section className="offer-card" data-testid="offre-gouts" aria-label="Adéquation à vos goûts">
        <h4>Adéquation à vos goûts</h4>
        <p>
          <strong className="offer-fit">{d.affinite.level === 'inconnue' ? (d.affinite.bottle_profile === false ? 'Adéquation à préciser' : 'Adéquation inconnue') : `Adéquation ${d.affinite.level}`}</strong>
        </p>
        <p className="small muted">
          {why()} {d.affinite.basis}
          {d.affinite.category_note && ` Repère : ${d.affinite.category_note}`}
        </p>
        {scales.length > 0 && (
          <details>
            <summary>Voir les {scales.length} axes comparés</summary>
            <TasteScales scales={scales} compare />
          </details>
        )}
      </section>
      <PriceBlock {...price} />
      <section className="offer-card" data-testid="offre-collection" aria-label="Dans votre collection">
        <h4>Dans votre collection</h4>
        {near.length > 0 && (
          <ul className="near-cards">
            {near.map((s) => (
              <li key={s.id}>
                <a href={`/gestion/collection?fiche=${s.id}`}>
                  <span className="offer-photo">{s.thumb ? <img src={s.thumb} alt="" loading="lazy" draggable={false} /> : <Icon name="bottle" />}</span>
                  <span>
                    {s.name}
                    <span className="muted small">{[s.score !== null && `${s.score}/100`, !s.active && 'terminée'].filter(Boolean).join(' · ')}</span>
                  </span>
                </a>
              </li>
            ))}
          </ul>
        )}
        {!all && a.similar.length > near.length && (
          <button type="button" className="btn-link" onClick={() => setAll(true)}>
            Voir les {a.similar.length} bouteilles proches
          </button>
        )}
        <p className="small">
          {cap(d.complementarite)}
          {d.diversification && <span className="muted"> · {d.diversification}</span>}
        </p>
      </section>
      <BottleNotes analysis={a} opinion={opinion} details={details} />
      {children}
    </div>
  );
}
