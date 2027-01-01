import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { useOnReturn } from '../router';
import { requestJson } from '../../shared/http';
import { chf } from '../../shared/money';
import { todayInZurich } from '../../shared/today';
import { type Bar, Bars, type Column, Columns, type Open, Ring } from './charts';

interface Kpi {
  count: number;
  ids?: string[];
}
interface Ranked {
  id: string;
  name: string;
  value: number;
  host?: string | null;
  count?: number;
}
interface Period {
  count: number;
  totalChf: number | null;
  unpriced: number;
  ids: string[];
}

interface Stats {
  bottles: Record<string, { name: string; active: boolean; onCard: boolean; thumb: string | null }>;
  overview: { mean: number | null; scored: number; rated: Kpi; favorites: Kpi };
  collection: {
    kpis: { active: Kpi; finished: Kpi; onCard: Kpi; unpublished: Kpi };
    byCategory: Bar[];
    byCountry: Bar[];
    byAge: Bar[];
    byFamily: Bar[];
    byYear: Bar[];
  };
  tastes: {
    /** Type de spiritueux auquel ces chiffres se limitent ; null : tous. */
    type?: string | null;
    types?: { key: string; label: string }[];
    scope: 'moi' | 'couple';
    coupleAvailable: boolean;
    hosts: string[];
    kpis: { rated: Kpi; favorites: Kpi; repurchaseYes: Kpi; repurchaseMaybe: Kpi; repurchaseNo: Kpi };
    mean: number | null;
    scored: number;
    buckets: Bar[];
    liked: Bar[];
    disliked: Bar[];
    byCategory: { label: string; rated: number; mean: number; ids: string[] }[];
    topRated: Ranked[];
    bestValue: Ranked[];
  };
  purchases: {
    activeTotalChf: number | null;
    activePricedBottles: number;
    activeUnpricedBottles: number;
    activeUnpricedPurchases: number;
    allTotalChf: number | null;
    unpricedCount: number;
    count: number;
    pricedCount: number;
    undated: number;
    meanPriceChf: number | null;
    byYear: (Period & { year: number })[];
    byMonth: (Period & { month: string })[];
    history: { bottle: { id: string; name: string; active: boolean }; acquiredOn: string | null; priceChf: number | null; supplier: string | null }[];
    historyLimit: number;
  };
  guests: {
    notebookEnabled: boolean;
    kpis: { tastings: Kpi; guests: Kpi; favorites: Kpi; events: Kpi };
    ratings: Bar[];
    unrated: number;
    mostTasted: Ranked[];
    mostLiked: Ranked[];
    comparison: { id: string; name: string; guestMean: number; guestCount: number; hostScore: number }[];
  };
}

/** « gouts » reste l'adresse de l'onglet Évaluations : les anciens liens s'ouvrent au même endroit. */
type Tab = 'collection' | 'gouts' | 'achats' | 'invites';
const TABS: [Tab, string][] = [
  ['collection', 'Ma collection'],
  ['gouts', 'Évaluations'],
  ['achats', 'Achats'],
  ['invites', 'Invités'],
];

const decimal = (n: number) => String(n).replace('.', ',');
const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-CH');
const month = (ym: string) => new Date(`${ym}-15T12:00:00`).toLocaleDateString('fr-CH', { month: 'short', year: 'numeric' });
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

interface Selection {
  title: string;
  ids: string[];
  reviews?: boolean;
}

/**
 * Statistiques visuelles (lot 8c, CDC v0.19 §7 ; hiérarchie : décision 0072) : quatre onglets privés. Chaque chiffre clé et chaque barre
 * ouvre la liste des références concernées. Une donnée absente est montrée à part, jamais comme un zéro.
 */
export function StatisticsPage() {
  const [stats, setStats] = useState<Stats | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState<Tab>(() => {
    const t = new URLSearchParams(window.location.search).get('onglet');
    return TABS.some(([k]) => k === t) ? (t as Tab) : 'collection';
  });
  const [couple, setCouple] = useState(false);
  const [type, setType] = useState('');
  const [selection, setSelection] = useState<Selection | null>(null);
  // Seule la dernière requête lancée peut mettre à jour la page : une réponse plus ancienne (autre vue,
  // rechargement au retour au premier plan) qui arrive après est ignorée.
  const sequence = useRef(0);

  const load = useCallback(() => {
    const mine = ++sequence.current;
    const query = new URLSearchParams({ ...(couple ? { vue: 'couple' } : {}), ...(type ? { type } : {}) }).toString();
    requestJson<Stats>('GET', `/gestion/api/statistiques${query ? `?${query}` : ''}`)
      .then((s) => {
        if (mine !== sequence.current) return;
        setStats(s);
        setError(null);
      })
      .catch(() => mine === sequence.current && setError('Statistiques indisponibles.'));
  }, [couple, type]);

  const chooseScope = (next: boolean) => {
    if (next === couple) return;
    setSelection(null);
    setCouple(next);
  };
  const chooseType = (next: string) => {
    setSelection(null);
    setType(next);
  };

  useEffect(() => {
    load();
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [load]);
  useOnReturn(load);

  const choose = (t: Tab) => {
    setTab(t);
    setSelection(null);
    window.history.replaceState(window.history.state, '', t === 'collection' ? window.location.pathname : `?onglet=${t}`);
  };

  if (!stats) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const open = (title: string, ids: string[] | undefined, reviews = false) => ids && ids.length > 0 && setSelection({ title, ids, reviews });

  return (
    <section className="plus stats" aria-labelledby="stats-titre">
      <h1 id="stats-titre" className="card-title"><span>Statistiques</span></h1>
      <p className="muted small">Privé · détails depuis les chiffres et graphiques</p>

      <div className="stats-tabs" role="tablist" aria-label="Rubriques des statistiques">
        {TABS.map(([key, label]) => (
          <button key={key} type="button" role="tab" id={`tab-${key}`} aria-selected={tab === key} aria-controls={`panel-${key}`} onClick={() => choose(key)}>
            {label}
          </button>
        ))}
      </div>

      <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`} className="stats-panel">
        {tab === 'collection' && <CollectionTab s={stats} open={open} />}
        {tab === 'gouts' && <TastesTab s={stats} open={open} couple={couple} setCouple={chooseScope} type={type} setType={chooseType} error={error} />}
        {tab === 'achats' && <PurchasesTab s={stats} open={open} />}
        {tab === 'invites' && <GuestsTab s={stats} open={open} />}
      </div>

      {selection && <SelectionList s={stats} selection={selection} onClose={() => setSelection(null)} />}
    </section>
  );
}

function Tile({ label, kpi, open, hint }: { label: string; kpi: Kpi; open: Open; hint?: string }) {
  const clickable = (kpi.ids?.length ?? 0) > 0;
  const body = (
    <>
      <strong>{kpi.count}</strong>
      {clickable && <span className="stats-tile-go" aria-hidden="true">›</span>}
      <span>{label}</span>
      {hint && <span className="muted small">{hint}</span>}
    </>
  );
  return clickable ? (
    <button type="button" className="stats-tile" onClick={() => open(label, kpi.ids)}>
      {body}
    </button>
  ) : (
    <div className="stats-tile">{body}</div>
  );
}

/** Détail replié : même carte que les autres, ouverte sur geste. */
function Fold({ title, children }: { title: string; children: ReactNode }) {
  return (
    <details className="offer-card advice-more stats-fold">
      <summary>{title}</summary>
      {children}
    </details>
  );
}

const plural = (n: number, one: string, many = `${one}s`) => `${n} ${n > 1 ? many : one}`;

/** Miniature de la fiche ; sans visuel, un emplacement neutre garde l'alignement. */
function Thumb({ s, id }: { s: Stats; id: string }) {
  const url = s.bottles[id]?.thumb;
  return url ? <img className="stats-thumb" src={url} alt="" loading="lazy" /> : <span className="stats-thumb" aria-hidden="true" />;
}

function RankedList({ s, title, rows, unit, empty }: { s: Stats; title: string; rows: Ranked[]; unit: string; empty: string }) {
  return (
    <div className="stats-chart">
      <h3>{title}</h3>
      {rows.length === 0 ? (
        <p className="muted small">{empty}</p>
      ) : (
        <ol className="stats-ranked">
          {rows.map((r, i) => (
            <li key={`${r.id}-${r.host ?? ''}-${i}`}>
              <Thumb s={s} id={r.id} />
              <span className="stats-ranked-name">
                <a href={fiche(r.id)}>{r.name}</a>
                {(r.host || r.count !== undefined) && <span className="muted small">{[r.host, r.count !== undefined && `${r.count} avis`].filter(Boolean).join(' · ')}</span>}
              </span>
              <span className="stats-ranked-value">
                {decimal(r.value)}
                {unit}
              </span>
            </li>
          ))}
        </ol>
      )}
    </div>
  );
}

function CollectionTab({ s, open }: { s: Stats; open: Open }) {
  const c = s.collection;
  const o = s.overview;
  const guests = s.guests.kpis;
  return (
    <>
      <div className="stats-tiles key" data-testid="stats-ensemble">
        <Tile label="Disponibles" kpi={c.kpis.active} open={open} hint={`${c.kpis.onCard.count} sur la carte`} />
        <div className="stats-tile">
          <strong>{o.mean === null ? '—' : decimal(o.mean)}</strong>
          <span>Ma moyenne /100</span>
          <span className="muted small">{o.mean === null ? 'aucune note pour l’instant' : `${plural(o.scored, 'référence')} ${o.scored > 1 ? 'notées' : 'notée'}`}</span>
        </div>
        <Tile label="Mes favoris" kpi={o.favorites} open={open} />
        <Tile label="Dégustations d’invités" kpi={guests.tastings} open={(t, ids) => open(t, ids, true)} hint={s.guests.notebookEnabled ? undefined : 'Mon carnet non activé'} />
      </div>
      <h2 className="stats-section">Composition</h2>
      <div className="stats-grid">
        <Ring title="Par type de spiritueux" note="Références disponibles" rows={c.byCategory} open={open} empty="Aucune référence disponible." />
        <Bars title="Origines" note="Références disponibles" rows={c.byCountry} open={open} empty="Aucune origine renseignée." />
      </div>
      <Fold title="Répartition par âge">
        <Bars title="Âge (disponibles)" rows={c.byAge} open={open} empty="Aucun âge renseigné." />
      </Fold>
      <Fold title="Familles aromatiques">
        <Bars title="Familles aromatiques (disponibles)" rows={c.byFamily} open={open} empty="Aucune famille renseignée." />
      </Fold>
      <h2 className="stats-section">Évolution et détails</h2>
      <Fold title="Entrées dans la collection par année">
        <EntriesByYear rows={c.byYear} open={open} />
      </Fold>
      <Fold title="Sur la carte, non publiées, terminées">
        <div className="stats-tiles">
          <Tile label="Sur la carte" kpi={c.kpis.onCard} open={open} />
          <Tile label="Non publiées" kpi={c.kpis.unpublished} open={open} />
          <Tile label="Terminées" kpi={c.kpis.finished} open={open} />
        </div>
      </Fold>
      <Fold title="Toutes mes références évaluées">
        <div className="stats-tiles">
          <Tile label="Évaluées par moi" kpi={o.rated} open={open} />
        </div>
      </Fold>
    </>
  );
}

const references = (n: number) => `${n} référence${n > 1 ? 's' : ''}`;

/** Nouvelles références par année ; une année sans entrée est un vrai zéro, une référence sans achat daté reste à part. */
function EntriesByYear({ rows, open }: { rows: Bar[]; open: Open }) {
  const title = 'Entrées par année (premier achat daté)';
  const known = rows.filter((r) => !r.unknown);
  const undated = rows.find((r) => r.unknown);
  const years = known.map((r) => Number(r.label));
  const from = Math.min(...years);
  const span = known.length > 0 ? Math.max(...years) - from + 1 : 0;
  const listed = span <= 15 ? Array.from({ length: span }, (_, i) => from + i) : years;
  const columns: Column[] = listed.map((y) => {
    const r = known.find((k) => Number(k.label) === y);
    return { key: String(y), label: String(y), name: String(y), value: r?.count ?? 0, text: r ? references(r.count) : 'aucune entrée', ids: r?.ids ?? [] };
  });
  return (
    <figure className="stats-chart" aria-label={title}>
      <figcaption>{title}</figcaption>
      {columns.length === 0 ? <p className="muted small">Aucun achat daté : l’évolution n’est pas encore calculable.</p> : <Columns title={title} columns={columns} open={open} format={String} />}
      {undated && undated.count > 0 && (
        <button type="button" className="btn-link stats-more" onClick={() => open(`${title} · Non renseigné`, undated.ids)}>
          {references(undated.count)} sans achat daté
        </button>
      )}
    </figure>
  );
}

function TastesTab({ s, open, couple, setCouple, type, setType, error }: { s: Stats; open: Open; couple: boolean; setCouple: (v: boolean) => void; type: string; setType: (v: string) => void; error: string | null }) {
  const t = s.tastes;
  // Tant que la vue et le type demandés ne sont pas ceux des chiffres reçus, rien de l'ancien périmètre n'est affiché.
  const pending = t.scope !== (couple && t.coupleAvailable ? 'couple' : 'moi') || (t.type ?? '') !== type;
  const label = t.types?.find((x) => x.key === type)?.label;
  return (
    <>
      {(t.types?.length ?? 0) > 0 && (
        <label className="field stats-type">
          <span>Type de spiritueux</span>
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">Tous les spiritueux</option>
            {t.types!.map((x) => (
              <option key={x.key} value={x.key}>
                {x.label}
              </option>
            ))}
          </select>
        </label>
      )}
      {t.coupleAvailable && (
        <div className="stats-scope" role="group" aria-label="Vue">
          <button type="button" aria-pressed={!couple} onClick={() => setCouple(false)}>
            Mes chiffres
          </button>
          <button type="button" aria-pressed={couple} onClick={() => setCouple(true)}>
            Vue couple
          </button>
        </div>
      )}
      {pending && (error ? <p role="alert">{error}</p> : <p aria-live="polite">Chargement…</p>)}
      {!pending && label && t.kpis.rated.count === 0 && (
        <p className="muted" data-testid="stats-type-vide">
          Aucune évaluation en {label} pour l’instant : les chiffres ci-dessous ne concernent que ce type, jamais vos autres bouteilles.
        </p>
      )}
      {!pending && t.scope === 'couple' && <p className="muted small">Vue couple : dernières évaluations de {t.hosts.join(' et ')}, réunies ; chaque note reste celle de son auteur.</p>}
      {!pending && <TastesFigures s={s} open={open} />}
    </>
  );
}

function TastesFigures({ s, open }: { s: Stats; open: Open }) {
  const t = s.tastes;
  return (
    <>
      <div className="stats-tiles">
        <Tile label="Références évaluées" kpi={t.kpis.rated} open={open} />
        <div className="stats-tile">
          <strong>{t.mean === null ? '—' : decimal(t.mean)}</strong>
          <span>Moyenne /100</span>
          <span className="muted small">{t.mean === null ? 'Aucune note pour l’instant' : `Dernière note de ${plural(t.scored, 'évaluation')}`}</span>
        </div>
        <Tile label="Favoris" kpi={t.kpis.favorites} open={open} />
        <Tile label="À racheter" kpi={t.kpis.repurchaseYes} open={open} hint={`${t.kpis.repurchaseMaybe.count} peut-être · ${t.kpis.repurchaseNo.count} non`} />
      </div>
      <div className="stats-grid">
        <Bars title="Répartition des dernières notes" rows={t.buckets} open={open} empty="Aucune note pour l’instant." />
        {!t.type && (
        <Bars
          title="Catégories les mieux notées"
          rows={t.byCategory.map((c) => ({ label: c.label, count: c.mean, ids: c.ids, measured: true }))}
          open={open}
          empty="Aucune note pour l’instant."
          format={(r) => `${decimal(r.count)}/100 · ${t.byCategory.find((c) => c.label === r.label)?.rated ?? 0} réf.`}
        />
        )}
        <RankedList s={s} title="Les mieux notées" rows={t.topRated} unit="/100" empty="Aucune note pour l’instant." />
        <RankedList s={s} title="Meilleur rapport qualité-prix" rows={t.bestValue} unit="/10" empty="Aucun rapport qualité-prix renseigné." />
      </div>
      <Fold title="Détail des signaux dans mes évaluations">
        <Bars title="Ce que j’apprécie (signaux)" rows={t.liked} open={open} empty="Aucun signal positif enregistré." />
        <Bars title="Ce qui me gêne (signaux)" rows={t.disliked} open={open} empty="Aucun signal négatif enregistré." />
      </Fold>
    </>
  );
}

function PurchasesTab({ s, open }: { s: Stats; open: Open }) {
  const p = s.purchases;
  const total = (x: Period) => (x.totalChf === null ? 'prix inconnu' : chf(x.totalChf) + (x.unpriced > 0 ? ` (partiel : ${x.unpriced} sans prix)` : ''));
  return (
    <>
      <div className="stats-tile stats-cost">
        <span>Coût d’achat des bouteilles disponibles</span>
        <strong className="amount">{p.activeTotalChf === null ? '—' : chf(p.activeTotalChf)}</strong>
        <span className="muted small" data-testid="stats-active-total-hint">
          {p.activeTotalChf === null ? 'Aucun prix saisi' : `${plural(p.activePricedBottles, 'référence')} avec prix`}
          {p.activeTotalChf !== null && (p.activeUnpricedPurchases > 0 || p.activeUnpricedBottles > 0) && (
            <span className="stats-partial">
              {[
                'Somme partielle',
                p.activeUnpricedBottles > 0 && `${plural(p.activeUnpricedBottles, 'référence')} sans prix`,
                p.activeUnpricedPurchases > 0 && `${plural(p.activeUnpricedPurchases, 'achat')} sans prix`,
              ]
                .filter(Boolean)
                .join(' · ')}
            </span>
          )}
        </span>
      </div>
      <div className="stats-tiles">
        <div className="stats-tile">
          <strong>{p.count}</strong>
          <span>Achats enregistrés</span>
          <span className="muted small">{p.undated > 0 ? `${p.undated} sans date` : 'tous datés'}</span>
        </div>
        <div className="stats-tile">
          <strong className="amount">{p.meanPriceChf === null ? '—' : chf(p.meanPriceChf)}</strong>
          <span>Prix moyen</span>
          <span className="muted small">{p.meanPriceChf === null ? 'Aucun prix saisi' : `${plural(p.pricedCount, 'achat')} avec prix`}</span>
        </div>
      </div>
      <div className="stats-tile stats-total">
        <b>Total de tous les achats</b>
        <strong className="amount">{p.allTotalChf === null ? '—' : chf(p.allTotalChf)}</strong>
        <span className="muted small">{p.allTotalChf === null ? 'Aucun prix saisi' : p.unpricedCount > 0 ? `${p.unpricedCount} sans prix` : 'terminées comprises'}</span>
      </div>
      <p className="muted small">Coûts saisis, pas une valeur de marché. Le total compte aussi les bouteilles terminées.</p>
      <h2 className="stats-section">Évolution des achats</h2>
      <PurchaseEvolution p={p} open={open} total={total} />
      <h2 className="stats-section">Historique des achats</h2>
      {p.history.length === 0 ? (
        <p className="muted">Aucun achat enregistré. Ajoutez-en depuis la fiche d’une référence.</p>
      ) : (
        <ul className="stats-purchases">
          {p.history.map((h, i) => (
            <li key={`${h.bottle.id}-${i}`}>
              <Thumb s={s} id={h.bottle.id} />
              <span className="stats-ranked-name">
                <a href={fiche(h.bottle.id)}>{h.bottle.name}</a>
                <span className="muted small">
                  {[h.acquiredOn ? day(h.acquiredOn) : 'Date inconnue', h.supplier, !h.bottle.active && 'terminée'].filter(Boolean).join(' · ')}
                </span>
              </span>
              <span className={h.priceChf === null ? 'muted small' : 'amount'}>{h.priceChf === null ? 'prix inconnu' : chf(h.priceChf)}</span>
            </li>
          ))}
        </ul>
      )}
      {p.history.length >= p.historyLimit && <p className="muted">Les {p.historyLimit} achats les plus récents sont affichés.</p>}
    </>
  );
}

type PurchaseTotal = (x: Period) => string;

/** Douze derniers mois ou toutes les années : même graphique, coût d'achat saisi. Les tableaux gardent chaque valeur en clair. */
function PurchaseEvolution({ p, open, total }: { p: Stats['purchases']; open: Open; total: PurchaseTotal }) {
  const [by, setBy] = useState<'mois' | 'annee'>('mois');
  const text = (x: Period | undefined) => (x ? `${x.count} achat${x.count > 1 ? 's' : ''}, ${total(x)}` : 'aucun achat');
  // Un mois sans achat vaut 0 ; un mois dont aucun prix n'est saisi reste inconnu.
  const value = (x: Period | undefined) => (x ? x.totalChf : 0);
  const [year, now] = todayInZurich().split('-').map(Number);
  const months: Column[] = Array.from({ length: 12 }, (_, i) => {
    const index = year * 12 + now - 12 + i;
    const key = `${Math.floor(index / 12)}-${String((index % 12) + 1).padStart(2, '0')}`;
    const m = p.byMonth.find((x) => x.month === key);
    const initial = new Date(`${key}-15T12:00:00`).toLocaleDateString('fr-CH', { month: 'narrow' });
    return { key, label: initial, sub: i === 0 || index % 12 === 0 ? String(Math.floor(index / 12)) : undefined, name: month(key), value: value(m), text: text(m), ids: m?.ids ?? [] };
  });
  const known = [...p.byYear].reverse();
  const years: Column[] = known.map((y) => ({ key: String(y.year), label: String(y.year), name: String(y.year), value: value(y), text: text(y), ids: y.ids }));
  const rows = by === 'mois' ? p.byMonth.map((m) => ({ key: m.month, name: month(m.month), x: m as Period })) : p.byYear.map((y) => ({ key: String(y.year), name: String(y.year), x: y as Period }));
  const title = by === 'mois' ? 'Achats par mois' : 'Achats par année';
  const recent = months.some((m) => m.ids.length > 0);
  return (
    <figure className="stats-chart" aria-label="Évolution des achats">
      {p.byYear.length === 0 ? (
        <p className="muted small">Aucun achat daté.</p>
      ) : (
        <>
          <div className="stats-scope" role="group" aria-label="Période">
            <button type="button" aria-pressed={by === 'mois'} onClick={() => setBy('mois')}>
              12 derniers mois
            </button>
            <button type="button" aria-pressed={by === 'annee'} onClick={() => setBy('annee')}>
              Par année
            </button>
          </div>
          {by === 'mois' && !recent ? (
            <p className="muted small">Aucun achat daté ces douze derniers mois : voir « Par année ».</p>
          ) : (
            <Columns key={by} title={title} columns={by === 'mois' ? months : years} open={open} format={chf} />
          )}
          <details className="stats-details">
            <summary>{by === 'mois' ? 'Détail des mois avec achats' : 'Détail des années avec achats'}</summary>
            <ul className="stats-purchases plain">
              {rows.map((r) => (
                <li key={r.key}>
                  <button type="button" className="btn-link" onClick={() => open(`${title} · ${r.name}`, r.x.ids)}>
                    {r.name}
                  </button>
                  <span className="muted small">{r.x.count} achat{r.x.count > 1 ? 's' : ''}{r.x.totalChf !== null && r.x.unpriced > 0 && `, dont ${r.x.unpriced} sans prix`}</span>
                  <span className={r.x.totalChf === null ? 'muted small' : 'amount'}>{r.x.totalChf === null ? 'prix inconnu' : chf(r.x.totalChf)}</span>
                </li>
              ))}
            </ul>
          </details>
        </>
      )}
    </figure>
  );
}

function GuestsTab({ s, open }: { s: Stats; open: Open }) {
  const g = s.guests;
  const [all, setAll] = useState(false);
  return (
    <>
      {!g.notebookEnabled && <p className="muted small">Mon carnet n’est pas encore activé : les chiffres ci-dessous ne comptent que ce qui a déjà été enregistré.</p>}
      <div className="stats-tiles">
        <Tile label="Dégustations d’invités" kpi={g.kpis.tastings} open={(t, ids) => open(t, ids, true)} />
        <Tile label="Invités" kpi={g.kpis.guests} open={open} />
        <Tile label="Favoris d’invités" kpi={g.kpis.favorites} open={open} />
        <Tile label="Soirées terminées" kpi={g.kpis.events} open={open} />
      </div>
      <Bars title="Appréciations des invités" rows={g.ratings} open={(t, ids) => open(t, ids, true)} empty="Aucune appréciation d’invité." />
      {g.unrated > 0 && (
        <p className="muted small">
          {plural(g.unrated, 'dégustation')} sans appréciation, hors moyenne.
        </p>
      )}
      <div className="stats-grid">
        <RankedList s={s} title="Les plus dégustées" rows={g.mostTasted} unit=" fois" empty="Aucune dégustation d’invité." />
        <RankedList s={s} title="Les plus appréciées (dès 2 avis)" rows={g.mostLiked} unit="/5" empty="Pas encore deux avis sur une même référence." />
      </div>
      <h2 className="stats-section">Invités et hôtes</h2>
      <div className="stats-chart">
        {g.comparison.length === 0 ? (
          <p className="muted small">Comparaison disponible dès trois avis d’invités sur une référence que vous avez notée.</p>
        ) : (
          <>
            <p className="muted small">Échelles distinctes, sans conversion.</p>
            <ul className="stats-compare">
              {(all ? g.comparison : g.comparison.slice(0, 3)).map((c) => (
                <li key={c.id}>
                  <Thumb s={s} id={c.id} />
                  <a href={fiche(c.id)}>{c.name}</a>
                  <dl>
                    <div>
                      <dt>Invités · {c.guestCount} avis</dt>
                      <dd>{decimal(c.guestMean)}/5</dd>
                    </div>
                    <div>
                      <dt>Ma note</dt>
                      <dd>{c.hostScore}/100</dd>
                    </div>
                  </dl>
                </li>
              ))}
            </ul>
            {g.comparison.length > 3 && (
              <button type="button" className="btn-link stats-more" aria-expanded={all} onClick={() => setAll(!all)}>
                {all ? 'Réduire' : 'Voir les autres références ›'}
              </button>
            )}
          </>
        )}
      </div>
    </>
  );
}

function SelectionList({ s, selection, onClose }: { s: Stats; selection: Selection; onClose: () => void }) {
  const ref = useRef<HTMLElement>(null);
  useEffect(() => {
    ref.current?.scrollIntoView?.({ block: 'nearest' });
    ref.current?.focus();
  }, [selection]);
  return (
    <section ref={ref} tabIndex={-1} className="plus-block stats-selection" aria-label={`Références : ${selection.title}`} data-testid="stats-selection">
      <h2>
        {selection.title} <span className="muted small">({selection.ids.length})</span>
      </h2>
      <ul className="stats-history">
        {selection.ids.map((id) => (
          <li key={id}>
            <a href={fiche(id)}>{s.bottles[id]?.name ?? 'Référence'}</a>
            {s.bottles[id] && !s.bottles[id].active && ' (terminée)'}
            {selection.reviews && (
              <>
                {' · '}
                <a href={`/gestion/avis?bouteille=${id}`}>avis des invités</a>
              </>
            )}
          </li>
        ))}
      </ul>
      <button type="button" className="btn" onClick={onClose}>
        Fermer
      </button>
    </section>
  );
}
