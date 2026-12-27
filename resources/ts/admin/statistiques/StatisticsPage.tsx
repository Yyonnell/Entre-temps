import { useCallback, useEffect, useRef, useState } from 'react';
import { requestJson } from '../../shared/http';

interface Kpi {
  count: number;
  ids?: string[];
}
interface Bar {
  label: string;
  count: number;
  ids: string[];
  unknown?: boolean;
  /** Mesure (moyenne…) : 0 est une vraie valeur, affichée ; sinon `count` est un effectif et 0 = rien à montrer. */
  measured?: boolean;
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
  bottles: Record<string, { name: string; active: boolean; onCard: boolean }>;
  collection: {
    kpis: { active: Kpi; finished: Kpi; onCard: Kpi; unpublished: Kpi };
    byCategory: Bar[];
    byCountry: Bar[];
    byAge: Bar[];
    byFamily: Bar[];
    byYear: Bar[];
  };
  tastes: {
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

type Tab = 'collection' | 'gouts' | 'achats' | 'invites';
const TABS: [Tab, string][] = [
  ['collection', 'Collection'],
  ['gouts', 'Mes goûts'],
  ['achats', 'Achats'],
  ['invites', 'Invités'],
];

const chf = (n: number) => new Intl.NumberFormat('fr-CH', { style: 'currency', currency: 'CHF' }).format(n);
const day = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-CH');
const month = (ym: string) => new Date(`${ym}-15T12:00:00`).toLocaleDateString('fr-CH', { month: 'short', year: 'numeric' });
const fiche = (id: string) => `/gestion/collection?fiche=${id}`;

interface Selection {
  title: string;
  ids: string[];
  reviews?: boolean;
}

/**
 * Statistiques visuelles (lot 8c, CDC v0.19 §7) : quatre onglets privés. Chaque chiffre clé et chaque barre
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
  const [selection, setSelection] = useState<Selection | null>(null);
  // Seule la dernière requête lancée peut mettre à jour la page : une réponse plus ancienne (autre vue,
  // rechargement au retour au premier plan) qui arrive après est ignorée.
  const sequence = useRef(0);

  const load = useCallback(() => {
    const mine = ++sequence.current;
    requestJson<Stats>('GET', `/gestion/api/statistiques${couple ? '?vue=couple' : ''}`)
      .then((s) => {
        if (mine !== sequence.current) return;
        setStats(s);
        setError(null);
      })
      .catch(() => mine === sequence.current && setError('Statistiques indisponibles.'));
  }, [couple]);

  const chooseScope = (next: boolean) => {
    if (next === couple) return;
    setSelection(null);
    setCouple(next);
  };

  useEffect(() => {
    load();
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [load]);

  const choose = (t: Tab) => {
    setTab(t);
    setSelection(null);
    window.history.replaceState(window.history.state, '', t === 'collection' ? window.location.pathname : `?onglet=${t}`);
  };

  if (!stats) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const open = (title: string, ids: string[] | undefined, reviews = false) => ids && ids.length > 0 && setSelection({ title, ids, reviews });

  return (
    <section className="plus stats" aria-labelledby="stats-titre">
      <h1 id="stats-titre">Statistiques</h1>
      <p className="muted">Privé : rien de cette page n’apparaît sur la carte des invités. Touchez un chiffre ou une barre pour voir les références.</p>

      <div className="stats-tabs" role="tablist" aria-label="Rubriques des statistiques">
        {TABS.map(([key, label]) => (
          <button key={key} type="button" role="tab" id={`tab-${key}`} aria-selected={tab === key} aria-controls={`panel-${key}`} onClick={() => choose(key)}>
            {label}
          </button>
        ))}
      </div>

      <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`} className="stats-panel">
        {tab === 'collection' && <CollectionTab s={stats} open={open} />}
        {tab === 'gouts' && <TastesTab s={stats} open={open} couple={couple} setCouple={chooseScope} />}
        {tab === 'achats' && <PurchasesTab s={stats} open={open} />}
        {tab === 'invites' && <GuestsTab s={stats} open={open} />}
      </div>

      {selection && <SelectionList s={stats} selection={selection} onClose={() => setSelection(null)} />}
    </section>
  );
}

type Open = (title: string, ids: string[] | undefined, reviews?: boolean) => void;

function Tile({ label, kpi, open, hint }: { label: string; kpi: Kpi; open: Open; hint?: string }) {
  const clickable = (kpi.ids?.length ?? 0) > 0;
  const body = (
    <>
      <strong>{kpi.count}</strong>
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

/** Barres horizontales (une seule série) : libellé, barre proportionnelle, valeur ; « Non renseigné » à part. */
function Bars({ title, rows, open, empty, format }: { title: string; rows: Bar[]; open: Open; empty: string; format?: (r: Bar) => string }) {
  // Une ligne « Non renseigné » reste visible (avec ses références) même si rien d'autre n'est connu ;
  // une mesure égale à 0 est une valeur, distincte d'une absence de mesure (ligne absente).
  const visible = rows.filter((r) => (r.unknown ? r.count > 0 || r.ids.length > 0 : r.measured || r.count > 0));
  const known = visible.filter((r) => !r.unknown);
  const max = Math.max(1, ...visible.map((r) => r.count));
  return (
    <figure className="stats-chart" aria-label={title}>
      <figcaption>{title}</figcaption>
      {known.length === 0 && <p className="muted small">{empty}</p>}
      {visible.length > 0 && (
        <ul className="stats-bars">
          {visible.map((r) => (
              <li key={r.label} className={r.unknown ? 'unknown' : undefined}>
                <button type="button" onClick={() => open(`${title} · ${r.label}`, r.ids)} title={`${r.label} : ${format ? format(r) : r.count}`}>
                  <span className="stats-bar-label">{r.label}</span>
                  <span className="stats-bar-track" aria-hidden="true">
                    <span className="stats-bar-fill" style={{ width: `${(r.count / max) * 100}%` }} />
                  </span>
                  <span className="stats-bar-value">{format ? format(r) : r.count}</span>
                </button>
              </li>
          ))}
        </ul>
      )}
    </figure>
  );
}

function RankedList({ title, rows, unit, empty }: { title: string; rows: Ranked[]; unit: string; empty: string }) {
  return (
    <div className="stats-chart">
      <h3>{title}</h3>
      {rows.length === 0 ? (
        <p className="muted small">{empty}</p>
      ) : (
        <ol className="stats-ranked">
          {rows.map((r, i) => (
            <li key={`${r.id}-${r.host ?? ''}-${i}`}>
              <a href={fiche(r.id)}>{r.name}</a>
              <span>
                {String(r.value).replace('.', ',')}
                {unit}
                {r.host && <span className="muted small"> · {r.host}</span>}
                {r.count !== undefined && <span className="muted small"> · {r.count} avis</span>}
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
  return (
    <>
      <div className="stats-tiles">
        <Tile label="Disponibles" kpi={c.kpis.active} open={open} />
        <Tile label="Sur la carte" kpi={c.kpis.onCard} open={open} />
        <Tile label="Non publiées" kpi={c.kpis.unpublished} open={open} />
        <Tile label="Terminées" kpi={c.kpis.finished} open={open} />
      </div>
      <div className="stats-grid">
        <Bars title="Par catégorie (disponibles)" rows={c.byCategory} open={open} empty="Aucune référence disponible." />
        <Bars title="Par origine (disponibles)" rows={c.byCountry} open={open} empty="Aucune origine renseignée." />
        <Bars title="Par âge (disponibles)" rows={c.byAge} open={open} empty="Aucun âge renseigné." />
        <Bars title="Par famille aromatique (disponibles)" rows={c.byFamily} open={open} empty="Aucune famille renseignée." />
        <Bars title="Entrées par année (premier achat daté)" rows={c.byYear} open={open} empty="Aucun achat daté : l’évolution n’est pas encore calculable." />
      </div>
    </>
  );
}

function TastesTab({ s, open, couple, setCouple }: { s: Stats; open: Open; couple: boolean; setCouple: (v: boolean) => void }) {
  const t = s.tastes;
  // Tant que la vue demandée n'est pas celle des chiffres reçus, rien de l'ancien périmètre n'est affiché.
  const pending = t.scope !== (couple && t.coupleAvailable ? 'couple' : 'moi');
  return (
    <>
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
      {pending && <p aria-live="polite">Chargement…</p>}
      {!pending && t.scope === 'couple' && <p className="muted small">Vue couple : dernières évaluations de {t.hosts.join(' et ')}, réunies ; chaque note reste celle de son auteur.</p>}
      {!pending && <TastesFigures t={t} open={open} />}
    </>
  );
}

function TastesFigures({ t, open }: { t: Stats['tastes']; open: Open }) {
  return (
    <>
      <div className="stats-tiles">
        <Tile label="Références évaluées" kpi={t.kpis.rated} open={open} />
        <div className="stats-tile">
          <strong>{t.mean === null ? '—' : String(t.mean).replace('.', ',')}</strong>
          <span>Moyenne /100</span>
          <span className="muted small">{t.mean === null ? 'Aucune note pour l’instant' : `Dernière note de ${t.scored} évaluation(s)`}</span>
        </div>
        <Tile label="Favoris" kpi={t.kpis.favorites} open={open} />
        <Tile label="À racheter" kpi={t.kpis.repurchaseYes} open={open} hint={`peut-être : ${t.kpis.repurchaseMaybe.count} · non : ${t.kpis.repurchaseNo.count}`} />
      </div>
      <div className="stats-grid">
        <Bars title="Répartition de la dernière note" rows={t.buckets} open={open} empty="Aucune note pour l’instant." />
        <Bars
          title="Catégories préférées (note moyenne)"
          rows={t.byCategory.map((c) => ({ label: c.label, count: c.mean, ids: c.ids, measured: true }))}
          open={open}
          empty="Aucune note pour l’instant."
          format={(r) => `${String(r.count).replace('.', ',')}/100 · ${t.byCategory.find((c) => c.label === r.label)?.rated ?? 0} réf.`}
        />
        <Bars title="Ce que j’apprécie (signaux)" rows={t.liked} open={open} empty="Aucun signal positif enregistré." />
        <Bars title="Ce qui me gêne (signaux)" rows={t.disliked} open={open} empty="Aucun signal négatif enregistré." />
        <RankedList title="Les mieux notées" rows={t.topRated} unit="/100" empty="Aucune note pour l’instant." />
        <RankedList title="Meilleur rapport qualité-prix" rows={t.bestValue} unit="/10" empty="Aucun rapport qualité-prix renseigné." />
      </div>
    </>
  );
}

function PurchasesTab({ s, open }: { s: Stats; open: Open }) {
  const p = s.purchases;
  const total = (x: Period) => (x.totalChf === null ? 'prix inconnu' : chf(x.totalChf) + (x.unpriced > 0 ? ` (partiel : ${x.unpriced} sans prix)` : ''));
  const months = [...p.byMonth].reverse().map((m) => ({ label: month(m.month), count: m.count, ids: m.ids, period: m }));
  return (
    <>
      <div className="stats-tiles">
        <div className="stats-tile">
          <strong>{p.activeTotalChf === null ? '—' : chf(p.activeTotalChf)}</strong>
          <span>Coût d’achat saisi (disponibles)</span>
          <span className="muted small" data-testid="stats-active-total-hint">
            {p.activeTotalChf === null
              ? 'Aucun prix saisi'
              : `${p.activePricedBottles} référence(s) avec prix` +
                (p.activeUnpricedPurchases > 0 ? ` · somme partielle : ${p.activeUnpricedPurchases} achat(s) sans prix non compté(s)` : '') +
                (p.activeUnpricedBottles > 0 ? ` · ${p.activeUnpricedBottles} référence(s) sans aucun prix` : '')}
          </span>
        </div>
        <div className="stats-tile">
          <strong>{p.count}</strong>
          <span>Achats enregistrés</span>
          <span className="muted small">{p.undated > 0 ? `dont ${p.undated} sans date` : 'tous datés'}</span>
        </div>
        <div className="stats-tile">
          <strong>{p.meanPriceChf === null ? '—' : chf(p.meanPriceChf)}</strong>
          <span>Prix moyen</span>
          <span className="muted small">{p.meanPriceChf === null ? 'Aucun prix saisi' : `sur ${p.pricedCount} achat(s) avec prix`}</span>
        </div>
      </div>
      <p className="muted small">
        Somme des prix d’achat que vous avez saisis, et non une valeur de marché actuelle. Tous achats confondus, terminées comprises :{' '}
        {p.allTotalChf === null ? 'aucun prix saisi' : chf(p.allTotalChf) + (p.unpricedCount > 0 ? ` (partiel : ${p.unpricedCount} achat(s) sans prix)` : '')}.
      </p>
      <div className="stats-grid">
        <Bars
          title="Achats par mois"
          rows={months}
          open={open}
          empty="Aucun achat daté."
          format={(r) => `${r.count} · ${total(months.find((m) => m.label === r.label)!.period)}`}
        />
        <Bars
          title="Achats par année"
          rows={p.byYear.map((y) => ({ label: String(y.year), count: y.count, ids: y.ids }))}
          open={open}
          empty="Aucun achat daté."
          format={(r) => `${r.count} · ${total(p.byYear.find((y) => String(y.year) === r.label)!)}`}
        />
      </div>
      <h3>Historique des achats</h3>
      {p.history.length === 0 ? (
        <p className="muted">Aucun achat enregistré. Ajoutez-en depuis la fiche d’une référence.</p>
      ) : (
        <ul className="stats-history">
          {p.history.map((h, i) => (
            <li key={`${h.bottle.id}-${i}`}>
              <span>{h.acquiredOn ? day(h.acquiredOn) : 'Date inconnue'}</span> · <a href={fiche(h.bottle.id)}>{h.bottle.name}</a>
              {!h.bottle.active && ' (terminée)'}
              {h.priceChf !== null && ` · ${chf(h.priceChf)}`}
              {h.supplier && ` · ${h.supplier}`}
            </li>
          ))}
        </ul>
      )}
      {p.history.length >= p.historyLimit && <p className="muted">Les {p.historyLimit} achats les plus récents sont affichés.</p>}
    </>
  );
}

function GuestsTab({ s, open }: { s: Stats; open: Open }) {
  const g = s.guests;
  return (
    <>
      {!g.notebookEnabled && <p className="muted small">Mon carnet n’est pas encore activé : les chiffres ci-dessous ne comptent que ce qui a déjà été enregistré.</p>}
      <div className="stats-tiles">
        <Tile label="Dégustations d’invités" kpi={g.kpis.tastings} open={(t, ids) => open(t, ids, true)} />
        <Tile label="Invités" kpi={g.kpis.guests} open={open} />
        <Tile label="Favoris d’invités" kpi={g.kpis.favorites} open={open} />
        <Tile label="Soirées terminées" kpi={g.kpis.events} open={open} />
      </div>
      <div className="stats-grid">
        <Bars title="Appréciations des invités" rows={g.ratings} open={(t, ids) => open(t, ids, true)} empty="Aucune appréciation d’invité." />
        <RankedList title="Les plus dégustées" rows={g.mostTasted} unit=" fois" empty="Aucune dégustation d’invité." />
        <RankedList title="Les plus appréciées (moyenne sur 5, dès deux avis)" rows={g.mostLiked} unit="/5" empty="Pas encore deux avis sur une même référence." />
      </div>
      {g.unrated > 0 && <p className="muted small">{g.unrated} dégustation(s) sans appréciation, non comptée(s) dans les moyennes.</p>}
      <div className="stats-chart">
        <h3>Invités et hôtes</h3>
        {g.comparison.length === 0 ? (
          <p className="muted small">Comparaison disponible dès trois avis d’invités sur une référence que vous avez notée.</p>
        ) : (
          <table className="stats-table">
            <thead>
              <tr>
                <th scope="col">Référence</th>
                <th scope="col">Invités (sur 5)</th>
                <th scope="col">Ma note (sur 100)</th>
              </tr>
            </thead>
            <tbody>
              {g.comparison.map((c) => (
                <tr key={c.id}>
                  <th scope="row">
                    <a href={fiche(c.id)}>{c.name}</a>
                  </th>
                  <td>
                    {String(c.guestMean).replace('.', ',')} ({c.guestCount} avis)
                  </td>
                  <td>{c.hostScore}</td>
                </tr>
              ))}
            </tbody>
          </table>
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
