import { useCallback, useEffect, useMemo, useState } from 'react';
import { explain } from '../collection/api';
import { chf } from '../../shared/money';
import {
  api,
  FIELD_LABELS,
  GROUP_LABELS,
  groupOf,
  STATUS_LABELS,
  type ApplyBody,
  type BatchDetail,
  type Decision,
  type Group,
  type Item,
  type ItemMedia,
  type Match,
  type RevertPlan,
} from './api';

/** Choix de revue d'un dossier, gardés le temps de la session (retour après confirmation). */
interface Review {
  selected: string[];
  approved: Record<string, string[]>;
  decisions: Record<string, Decision>;
  fields: Record<string, string[]>;
  stories: string[];
  external: string[];
  publish: boolean;
}

const emptyReview = (): Review => ({ selected: [], approved: {}, decisions: {}, fields: {}, stories: [], external: [], publish: true });
const storageKey = (id: string) => `gestion.import.${id}`;
const GROUPS: Group[] = ['check', 'ready', 'blocked', 'done'];
const toggle = (list: string[], v: string, on: boolean) => (on ? [...new Set([...list, v])] : list.filter((x) => x !== v));
const show = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));

export function ImportReview({ id, onBack }: { id: string; onBack: () => void }) {
  const [data, setData] = useState<BatchDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [current, setCurrent] = useState<string | null>(null);
  // Dossier jamais ouvert dans cette session : les fiches validables seront présélectionnées.
  const [fresh] = useState(() => sessionStorage.getItem(storageKey(id)) === null);
  const [review, setReview] = useState<Review>(() => {
    try {
      return { ...emptyReview(), ...(JSON.parse(sessionStorage.getItem(storageKey(id)) ?? 'null') as Review | null) };
    } catch {
      return emptyReview();
    }
  });
  const [recap, setRecap] = useState(false);
  const [result, setResult] = useState<{ applied: string[]; skipped: string[]; refused: Record<string, string> } | null>(null);
  const [revertPlan, setRevertPlan] = useState<RevertPlan | null>(null);
  const [busy, setBusy] = useState(false);

  const load = useCallback(
    (keep = true) =>
      api
        .get(id)
        .then((d) => {
          setData(d);
          setCurrent((c) => (keep && c && d.items.some((i) => i.recordId === c) ? c : (d.items[0]?.recordId ?? null)));
          // Première ouverture : les fiches validables sont présélectionnées (moins de clics).
          if (fresh && !keep) setReview((r) => ({ ...r, selected: d.items.filter((i) => groupOf(i) === 'ready').map((i) => i.recordId) }));
        })
        .catch((e: unknown) => setError(explain(e))),
    [id, fresh],
  );

  useEffect(() => {
    void load(false);
  }, [load]);

  useEffect(() => {
    sessionStorage.setItem(storageKey(id), JSON.stringify(review));
  }, [id, review]);

  const items = useMemo(() => data?.items ?? [], [data]);
  const ordered = useMemo(() => GROUPS.flatMap((g) => items.filter((i) => groupOf(i) === g)), [items]);
  const index = ordered.findIndex((i) => i.recordId === current);
  const item = index >= 0 ? ordered[index] : null;
  const go = useCallback(
    (delta: number) => {
      const next = ordered[index + delta];
      if (next) setCurrent(next.recordId);
    },
    [ordered, index],
  );

  // Navigation rapide au clavier (hors champs de saisie).
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.target as HTMLElement).closest('input, textarea, select') || recap || revertPlan) return;
      if (e.key === 'ArrowRight' || e.key === 'j') go(1);
      if (e.key === 'ArrowLeft' || e.key === 'k') go(-1);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [go, recap, revertPlan]);

  if (error && !data) {
    return (
      <p className="error" role="alert">
        {error}
      </p>
    );
  }
  if (!data) return <p className="muted">Chargement…</p>;

  const batch = data.batch;
  const applicable = (i: Item) => i.status === 'pending' && (i.decision !== null || review.decisions[i.recordId] !== undefined);
  const chosen = items.filter((i) => review.selected.includes(i.recordId) && applicable(i));
  const approvedCount = chosen.reduce((n, i) => n + (review.approved[i.recordId]?.length ?? 0), 0);
  const set = (patch: Partial<Review>) => setReview((r) => ({ ...r, ...patch }));

  // Fiche corrigée ou cible changée : les validations données sur l'ancienne version ne valent plus.
  const replaceItem = (next: Item) => {
    const rid = next.recordId;
    const drop = <T,>(o: Record<string, T>) => Object.fromEntries(Object.entries(o).filter(([k]) => k !== rid));
    setReview((r) => ({
      ...r,
      fields: drop(r.fields),
      decisions: drop(r.decisions),
      approved: drop(r.approved),
      stories: r.stories.filter((x) => x !== rid),
      external: r.external.filter((x) => x !== rid),
    }));
    setData((d) => (d ? { ...d, items: d.items.map((i) => (i.recordId === rid ? next : i)) } : d));
  };

  const reanalyse = async () => {
    setError(null);
    try {
      await api.refresh(id);
      await load();
    } catch (e) {
      setError(explain(e));
    }
  };

  const runApply = async () => {
    setBusy(true);
    setError(null);
    const records = chosen.map((i) => i.recordId);
    const only = <T,>(o: Record<string, T>) => Object.fromEntries(Object.entries(o).filter(([k]) => records.includes(k)));
    const body: ApplyBody = {
      records,
      tokens: Object.fromEntries(chosen.map((i) => [i.recordId, i.reviewToken])),
      decisions: only(review.decisions),
      approve_media: only(review.approved),
      accept_fields: only(review.fields),
      validate_story: review.stories.filter((r) => records.includes(r)),
      accept_external_ratings: review.external.filter((r) => records.includes(r)),
      publish: review.publish,
    };
    try {
      const out = await api.apply(id, body);
      setResult(out.result);
      setRecap(false);
      set({ selected: review.selected.filter((r) => !out.result.applied.includes(r) && !out.result.skipped.includes(r)) });
      await load();
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  const openRevert = async () => {
    setError(null);
    try {
      setRevertPlan((await api.revertPreview(id)).plan);
    } catch (e) {
      setError(explain(e));
    }
  };

  const runRevert = async () => {
    setBusy(true);
    try {
      await api.revert(id);
      setRevertPlan(null);
      sessionStorage.removeItem(storageKey(id));
      await load();
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  const abandon = async () => {
    if (!window.confirm('Abandonner ce dossier ? Les fichiers reçus seront supprimés ; la collection n’est pas touchée.')) return;
    try {
      await api.abandon(id);
      sessionStorage.removeItem(storageKey(id));
      onBack();
    } catch (e) {
      setError(explain(e));
    }
  };

  const wide = window.matchMedia('(min-width: 900px)').matches;
  const neverApplied = !items.some((i) => ['validated', 'reverted'].includes(i.status));

  return (
    <section className="import-review settings" aria-labelledby="import-title">
      <p className="back-link">
        <a
          href="/gestion/imports"
          onClick={(e) => {
            e.preventDefault();
            onBack();
          }}
        >
          ‹ Imports
        </a>
      </p>
      <header className="import-head">
        <h1 id="import-title" className="card-title">{batch.title}</h1>
        <p className="muted">
          {batch.kind === 'notes' ? 'Notes personnelles (rattachées à des bouteilles existantes)' : 'Catalogue'} · ETIF {batch.formatVersion} ·{' '}
          {items.length} fiche(s)
        </p>
      </header>

      {batch.report && batch.report.errors.length > 0 && (
        <div className="error" role="alert">
          <p>Dossier refusé :</p>
          <ul>
            {batch.report.errors.map((e) => (
              <li key={e}>{e}</li>
            ))}
          </ul>
        </div>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {result && <ResultBox result={result} onClose={() => setResult(null)} />}

      <div className="import-counts" role="group" aria-label="État des fiches">
        {GROUPS.map((g) => {
          const list = items.filter((i) => groupOf(i) === g);
          return (
            <button key={g} type="button" className={`group-${g}`} disabled={list.length === 0} onClick={() => setCurrent(list[0].recordId)}>
              <span>{GROUP_LABELS[g]}</span> <strong>{list.length}</strong>
            </button>
          );
        })}
      </div>

      <div className="import-layout">
        <details className="offer-card advice-more import-list" open={wide}>
          <summary>Fiches du dossier ({items.length})</summary>
        <nav aria-label="Fiches du dossier">
          {GROUPS.map((g) => {
            const list = items.filter((i) => groupOf(i) === g);
            if (!list.length) return null;
            return (
              <div key={g}>
                <h2 className={`group-${g}`}>
                  {GROUP_LABELS[g]} <span className="muted">({list.length})</span>
                </h2>
                <ul className="plain-list">
                  {list.map((i) => (
                    <li key={i.recordId} className={i.recordId === current ? 'current' : undefined}>
                      {applicable(i) && (
                        <input
                          type="checkbox"
                          aria-label={`Inclure ${title(i)}`}
                          checked={review.selected.includes(i.recordId)}
                          onChange={(e) => set({ selected: toggle(review.selected, i.recordId, e.target.checked) })}
                        />
                      )}
                      <button type="button" className="link-button" aria-current={i.recordId === current} onClick={() => setCurrent(i.recordId)}>
                        {title(i)}
                      </button>
                    </li>
                  ))}
                </ul>
              </div>
            );
          })}
        </nav>
        </details>

        {item && (
          <ItemPanel
            key={item.recordId}
            batchId={id}
            kind={batch.kind}
            item={item}
            categories={data.categories}
            review={review}
            set={set}
            position={`${index + 1} / ${ordered.length}`}
            onPrev={index > 0 ? () => go(-1) : null}
            onNext={index < ordered.length - 1 ? () => go(1) : null}
            onRevised={replaceItem}
            applicable={applicable(item)}
          />
        )}
      </div>

      <div className="import-bar" role="region" aria-label="Application">
        <span>
          {chosen.length} fiche(s) sélectionnée(s) · {approvedCount} visuel(s) validé(s)
        </span>
        <button className="btn btn-primary ia-wide" type="button" disabled={!chosen.length} onClick={() => setRecap(true)}>
          Vérifier et appliquer…
        </button>
        <details>
          <summary>Actions du dossier</summary>
        <div className="import-actions">
          {batch.revertible && (
            <button className="btn" type="button" onClick={() => void openRevert()}>
              Annuler cet import…
            </button>
          )}
          {items.some((i) => ['pending', 'blocked', 'draft'].includes(i.status)) && batch.status !== 'reverted' && (
            <button className="btn" type="button" onClick={() => void reanalyse()}>
              Réanalyser les fiches en attente
            </button>
          )}
          {neverApplied && (
            <button className="link-button" type="button" onClick={() => void abandon()}>
              Abandonner ce dossier
            </button>
          )}
        </div>
        </details>
      </div>

      {recap && (
        <Recap chosen={chosen} review={review} set={set} busy={busy} onCancel={() => setRecap(false)} onConfirm={() => void runApply()} />
      )}
      {revertPlan && <RevertBox plan={revertPlan} busy={busy} onCancel={() => setRevertPlan(null)} onConfirm={() => void runRevert()} />}
    </section>
  );
}

function title(i: Item): string {
  if (i.target?.expected_name) return `Notes · ${i.target.expected_name}`;
  return (i.identity?.name as string | undefined) ?? i.recordId;
}

interface PanelProps {
  batchId: string;
  kind: 'catalogue' | 'notes';
  item: Item;
  categories: { key: string; label: string }[];
  review: Review;
  set: (patch: Partial<Review>) => void;
  position: string;
  onPrev: (() => void) | null;
  onNext: (() => void) | null;
  onRevised: (item: Item) => void;
  applicable: boolean;
}

function ItemPanel({ batchId, kind, item, categories, review, set, position, onPrev, onNext, onRevised, applicable }: PanelProps) {
  const rid = item.recordId;
  const decision = review.decisions[rid] ?? item.decision;
  const matches = item.matches ? [...item.matches.certain, ...item.matches.probable, ...item.matches.similar] : [];
  const harmonized = item.media.filter((m) => m.kind === 'harmonized');
  const byId = Object.fromEntries(item.media.map((m) => [m.id, m]));
  const approved = review.approved[rid] ?? [];
  const done = ['validated', 'skipped', 'reverted'].includes(item.status);

  return (
    <article className="import-item" aria-labelledby="item-title">
      <header className="import-item-head">
        <div>
          <h2 id="item-title">{title(item)}</h2>
          <p className="muted">
            {STATUS_LABELS[item.status]}
            {item.preparationStatus === 'draft' && ' · brouillon de préparation'}
            {item.bottle && ` · ${kind === 'notes' ? 'bouteille visée' : 'bouteille liée'} : ${item.bottle.name}`}
          </p>
        </div>
        <div className="import-nav">
          <button className="round" type="button" aria-label="Fiche précédente" disabled={!onPrev} onClick={() => onPrev?.()}>
            ‹
          </button>
          <span>{position}</span>
          <button className="round" type="button" aria-label="Fiche suivante" disabled={!onNext} onClick={() => onNext?.()}>
            ›
          </button>
        </div>
      </header>

      <Messages item={item} />

      {harmonized.length > 0 && (
        <section className="offer-card" aria-labelledby="visuals">
          <h3 id="visuals">Visuels</h3>
          {harmonized.map((h) => {
            const original = h.derivedFrom ? byId[h.derivedFrom] : undefined;
            return (
              <div className="visual-pair" key={h.id}>
                <div className="visual-pair-images">
                  {original && <Zoomable media={original} label="Photo d’origine" />}
                  <Zoomable media={h} label={h.generative ? 'Visuel harmonisé (retouche générative)' : 'Visuel harmonisé'} />
                </div>
                {h.generative && !done && (
                  <label className="check">
                    <input
                      type="checkbox"
                      checked={approved.includes(h.id)}
                      onChange={(e) => set({ approved: { ...review.approved, [rid]: toggle(approved, h.id, e.target.checked) } })}
                    />
                    Visuel conforme à la bouteille (étiquette, forme, couleurs, petits caractères) : il pourra être montré aux invités
                  </label>
                )}
              </div>
            );
          })}
          {harmonized.some((h) => h.generative) && !done && (
            <p className="muted">Un visuel non validé est importé mais reste masqué aux invités.</p>
          )}
        </section>
      )}
      {kind === 'catalogue' && harmonized.length === 0 && <p className="muted">Pas de visuel harmonisé : la photo d’origine reste privée.</p>}

      {kind === 'catalogue' && matches.length > 0 && !done && (
        <TargetChoice batchId={batchId} item={item} matches={matches} decision={decision} onDecision={(d) => set({ decisions: { ...review.decisions, [rid]: d } })} onRevised={onRevised} />
      )}

      {decision === 'update' && item.diff && item.diff.length > 0 && !done && (
        <details className="offer-card advice-more" open>
          <summary>Modifications proposées ({item.diff.length})</summary>
          <p className="muted">Les champs vides sont complétés. Une valeur existante n’est remplacée que si vous cochez la ligne.</p>
          <table className="diff-table">
            <thead>
              <tr>
                <th scope="col">Champ</th>
                <th scope="col">Actuel</th>
                <th scope="col">Proposé</th>
                <th scope="col">Remplacer</th>
              </tr>
            </thead>
            <tbody>
              {item.diff.map((d) => {
                const list = review.fields[rid] ?? [];
                return (
                  <tr key={d.field}>
                    <th scope="row">{FIELD_LABELS[d.field] ?? d.field}</th>
                    <td>{show(d.current)}</td>
                    <td>{show(d.proposed)}</td>
                    <td>
                      {d.action === 'complete' ? (
                        <span className="muted">complété</span>
                      ) : (
                        <input
                          type="checkbox"
                          aria-label={`Remplacer ${FIELD_LABELS[d.field] ?? d.field}`}
                          checked={list.includes(d.field)}
                          onChange={(e) => set({ fields: { ...review.fields, [rid]: toggle(list, d.field, e.target.checked) } })}
                        />
                      )}
                      {d.action === 'locked' && <span className="muted"> vérifié par vous</span>}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </details>
      )}

      {kind === 'catalogue' && !done && <QuickEdit batchId={batchId} item={item} categories={categories} onRevised={onRevised} />}

      {kind === 'catalogue' && item.story?.text && (
        <section className="offer-card" aria-labelledby="story">
          <h3 id="story">{item.story.title ?? 'Histoire'}</h3>
          <p>{item.story.text}</p>
          {!done && (
            <label className="check">
              <input type="checkbox" checked={review.stories.includes(rid)} onChange={(e) => set({ stories: toggle(review.stories, rid, e.target.checked) })} />
              Histoire vérifiée : elle peut être montrée aux invités
            </label>
          )}
        </section>
      )}

      {kind === 'catalogue' && item.externalRatings > 0 && !done && (
        <label className="check">
          <input type="checkbox" checked={review.external.includes(rid)} onChange={(e) => set({ external: toggle(review.external, rid, e.target.checked) })} />
          Reprendre les {item.externalRatings} avis externe(s) (notes de guides ou de concours)
        </label>
      )}

      {kind === 'notes' && item.private && (
        <section className="offer-card" aria-labelledby="private">
          <h3 id="private">Notes personnelles à rattacher</h3>
          <ul className="plain-list">
            {item.private.marketPriceChf !== null && <li>Prix du marché suisse estimé : {chf(item.private.marketPriceChf)}</li>}
            {item.private.ratings > 0 && <li>{item.private.ratings} évaluation(s)</li>}
            {item.private.acquisitions > 0 && <li>{item.private.acquisitions} achat(s)</li>}
            {item.private.favorite && <li>Favori</li>}
            {item.private.notes && <li>Notes personnelles</li>}
          </ul>
          <p className="muted">Ajouts seulement : une valeur que vous avez déjà renseignée n’est jamais remplacée.</p>
        </section>
      )}

      {applicable && (
        <label className="check include">
          <input type="checkbox" checked={review.selected.includes(rid)} onChange={(e) => set({ selected: toggle(review.selected, rid, e.target.checked) })} />
          Inclure cette fiche dans la prochaine application
        </label>
      )}
    </article>
  );
}

const REASONS: Record<string, string> = {
  reimport: 'même fiche déjà importée',
  same_image: 'même image',
  same_identity: 'même identité',
  variant: 'variante proche',
};

/** Doublon : Lionel choisit explicitement la bouteille à compléter, ou crée, ou ignore. */
function TargetChoice({
  batchId,
  item,
  matches,
  decision,
  onDecision,
  onRevised,
}: {
  batchId: string;
  item: Item;
  matches: Match[];
  decision: Decision | null;
  onDecision: (d: Decision) => void;
  onRevised: (i: Item) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const current = decision === 'update' ? (item.chosenTarget ?? item.bottle?.id ?? null) : null;
  const pick = async (bottle: string | null) => {
    setBusy(true);
    setError(null);
    try {
      const { item: next } = await api.target(batchId, item.recordId, bottle);
      onRevised(next);
      if (bottle) onDecision('update');
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };
  return (
    <section className="offer-card" aria-labelledby="dups">
      <h3 id="dups">Bouteille déjà présente ?</h3>
      <div className="choice-row" role="radiogroup" aria-label="Décision">
        {matches.map((m) => (
          <label className="check" key={m.id}>
            <input type="radio" name={`decision-${item.recordId}`} disabled={busy} checked={current === m.id} onChange={() => void pick(m.id)} />
            <span>
              Compléter « {m.name} » <span className="muted">({REASONS[m.reason] ?? m.reason})</span>
            </span>
          </label>
        ))}
        <label className="check">
          <input
            type="radio"
            name={`decision-${item.recordId}`}
            disabled={busy}
            checked={decision === 'create'}
            onChange={() => {
              onDecision('create');
              if (item.chosenTarget) void pick(null).then(() => onDecision('create'));
            }}
          />
          Créer quand même une nouvelle fiche
        </label>
        <label className="check">
          <input type="radio" name={`decision-${item.recordId}`} disabled={busy} checked={decision === 'skip'} onChange={() => onDecision('skip')} />
          Ignorer cette fiche
        </label>
      </div>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
    </section>
  );
}

function Messages({ item }: { item: Item }) {
  const warnings = [...new Set([...(item.quality?.warnings ?? []), ...item.warnings])];
  return (
    <>
      {item.errors.length > 0 && (
        <div className="error" role="alert">
          <ul>
            {item.errors.map((e) => (
              <li key={e}>{e}</li>
            ))}
          </ul>
        </div>
      )}
      {item.quality?.notes_for_lionel && <p className="note-for-owner">{item.quality.notes_for_lionel}</p>}
      {warnings.length > 0 && (
        <ul className="warnings" aria-label="Points à vérifier">
          {warnings.map((w) => (
            <li key={w}>{w}</li>
          ))}
        </ul>
      )}
    </>
  );
}

function Zoomable({ media, label }: { media: ItemMedia; label: string }) {
  const [open, setOpen] = useState(false);
  const [zoom, setZoom] = useState(false);
  return (
    <figure className="zoomable">
      <button type="button" className="image-button" onClick={() => setOpen(true)} aria-label={`${label} : agrandir`}>
        <img src={media.url} alt={label} loading="lazy" />
      </button>
      <figcaption className="muted">{label}</figcaption>
      {open && (
        <div className="import-lightbox" role="dialog" aria-modal="true" aria-label={label} onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}>
          <div className={zoom ? 'import-lightbox-scroll zoomed' : 'import-lightbox-scroll'}>
            <img src={media.url} alt={label} onClick={() => setZoom((z) => !z)} />
          </div>
          <div className="import-lightbox-bar">
            <button className="btn" type="button" onClick={() => setZoom((z) => !z)}>
              {zoom ? 'Vue entière' : 'Agrandir (petits caractères)'}
            </button>
            <button className="btn" type="button" autoFocus onClick={() => setOpen(false)}>
              Fermer
            </button>
          </div>
        </div>
      )}
    </figure>
  );
}

const QUICK: { path: string; label: string; from: (i: Item) => unknown; type?: 'number' | 'area' }[] = [
  { path: 'identity.name', label: 'Nom', from: (i) => i.identity?.name },
  { path: 'identity.brand', label: 'Marque', from: (i) => i.identity?.brand },
  { path: 'identity.abv', label: 'Degré (% vol.)', from: (i) => i.identity?.abv, type: 'number' },
  { path: 'identity.volume_ml', label: 'Contenance (ml)', from: (i) => i.identity?.volume_ml, type: 'number' },
  { path: 'identity.region', label: 'Région', from: (i) => i.identity?.region },
  { path: 'identity.batch', label: 'Lot', from: (i) => i.identity?.batch },
  { path: 'tasting.description', label: 'Description', from: (i) => i.tasting?.description, type: 'area' },
];

/** Correction directe de l'essentiel : la fiche est recontrôlée par le serveur. */
function QuickEdit({ batchId, item, categories, onRevised }: { batchId: string; item: Item; categories: { key: string; label: string }[]; onRevised: (i: Item) => void }) {
  const initial = Object.fromEntries(QUICK.map((q) => [q.path, q.from(item) === undefined || q.from(item) === null ? '' : String(q.from(item))]));
  initial['identity.category'] = String(item.identity?.category ?? '');
  const [values, setValues] = useState<Record<string, string>>(initial);
  const [open, setOpen] = useState(item.status === 'draft' || item.status === 'blocked');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const changed = Object.keys(values).filter((k) => values[k] !== initial[k]);

  const save = async (extra: Record<string, string | number | null> = {}) => {
    setBusy(true);
    setError(null);
    const changes: Record<string, string | number | null> = { ...extra };
    for (const k of changed) {
      const q = QUICK.find((x) => x.path === k);
      changes[k] = values[k] === '' ? null : q?.type === 'number' ? Number(values[k].replace(',', '.')) : values[k];
    }
    try {
      onRevised((await api.revise(batchId, item.recordId, changes)).item);
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <details className="offer-card advice-more quick-edit" open={open} onToggle={(e) => setOpen((e.target as HTMLDetailsElement).open)}>
      <summary>Corriger la fiche</summary>
      <div className="form-grid">
        <div className="field">
          <label htmlFor="qe-category">Catégorie</label>
          <select id="qe-category" value={values['identity.category']} onChange={(e) => setValues({ ...values, 'identity.category': e.target.value })}>
            {categories.map((c) => (
              <option key={c.key} value={c.key}>
                {c.label}
              </option>
            ))}
          </select>
        </div>
        {QUICK.map((q) => (
          <div className={q.type === 'area' ? 'field wide' : 'field'} key={q.path}>
            <label htmlFor={`qe-${q.path}`}>{q.label}</label>
            {q.type === 'area' ? (
              <textarea id={`qe-${q.path}`} rows={3} value={values[q.path]} onChange={(e) => setValues({ ...values, [q.path]: e.target.value })} />
            ) : (
              <input
                id={`qe-${q.path}`}
                inputMode={q.type === 'number' ? 'decimal' : undefined}
                value={values[q.path]}
                onChange={(e) => setValues({ ...values, [q.path]: e.target.value })}
              />
            )}
          </div>
        ))}
      </div>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      <div className="choice-row">
        <button className="btn" type="button" disabled={busy || !changed.length} onClick={() => void save()}>
          Enregistrer la correction
        </button>
        {item.preparationStatus === 'draft' && (
          <button className="btn btn-primary" type="button" disabled={busy} onClick={() => void save({ preparation_status: 'ready' })}>
            {changed.length ? 'Enregistrer et marquer prête' : 'Marquer la fiche prête'}
          </button>
        )}
      </div>
      <p className="muted">La fiche est recontrôlée à chaque correction (format, doublons). Rien n’est encore écrit dans la collection.</p>
    </details>
  );
}

function Recap({
  chosen,
  review,
  set,
  busy,
  onCancel,
  onConfirm,
}: {
  chosen: Item[];
  review: Review;
  set: (p: Partial<Review>) => void;
  busy: boolean;
  onCancel: () => void;
  onConfirm: () => void;
}) {
  const decisionOf = (i: Item) => review.decisions[i.recordId] ?? i.decision;
  const count = (d: Decision) => chosen.filter((i) => decisionOf(i) === d).length;
  const generative = chosen.flatMap((i) => i.media.filter((m) => m.generative).map((m) => ({ i, m })));
  const approved = generative.filter(({ i, m }) => (review.approved[i.recordId] ?? []).includes(m.id)).length;
  const replaced = chosen.flatMap((i) => (review.fields[i.recordId] ?? []).map((f) => `${title(i)} : ${FIELD_LABELS[f] ?? f}`));
  const stories = review.stories.filter((r) => chosen.some((i) => i.recordId === r)).length;
  const external = review.external.filter((r) => chosen.some((i) => i.recordId === r)).length;
  const rows = (
    [
      ['Nouvelles bouteilles', count('create')],
      ['Bouteilles complétées', count('update')],
      ['Fiches de notes rattachées', count('attach')],
      ['Fiches ignorées', count('skip')],
      ['Visuels validés', approved],
      ['Visuels masqués aux invités', generative.length - approved],
      ['Histoires validées pour les invités', stories],
      ['Fiches avec avis externes repris', external],
    ] as [string, number][]
  ).filter(([, n]) => n > 0);
  return (
    <div className="modal-backdrop">
      <div className="modal recap settings" role="dialog" aria-modal="true" aria-labelledby="recap-title">
        <h2 id="recap-title" className="card-title">
          Avant <span>application</span>
        </h2>
        <div className="offer-card backup-main">
          <h3>{chosen.length > 1 ? `${chosen.length} fiches sélectionnées` : '1 fiche sélectionnée'}</h3>
          <dl className="recap-counts">
            {rows.map(([label, n]) => (
              <div key={label}>
                <dt>{label}</dt>
                <dd>{n}</dd>
              </div>
            ))}
          </dl>
          {replaced.length > 0 && (
            <>
              <h4>Valeurs remplacées</h4>
              <ul className="muted">
                {replaced.map((r) => (
                  <li key={r}>{r}</li>
                ))}
              </ul>
            </>
          )}
          <label className="check">
            <input type="checkbox" checked={review.publish} onChange={(e) => set({ publish: e.target.checked })} />
            Publier sur la carte les nouvelles bouteilles prévues pour l’être
          </label>
        </div>
        <div className="offer-card">
          <h3>Sauvegarde et retour arrière</h3>
          <p className="muted">Une sauvegarde de la base est faite avant l’écriture. L’import pourra être annulé pendant 90 jours.</p>
        </div>
        <button className="btn btn-primary ia-wide" type="button" disabled={busy} onClick={onConfirm}>
          {busy ? 'Application…' : `Appliquer ${chosen.length} ${chosen.length > 1 ? 'fiches' : 'fiche'}`}
        </button>
        <button className="btn ia-wide" type="button" onClick={onCancel}>
          Retour à la revue
        </button>
      </div>
    </div>
  );
}

function ResultBox({ result, onClose }: { result: { applied: string[]; skipped: string[]; refused: Record<string, string> }; onClose: () => void }) {
  const refused = Object.entries(result.refused);
  return (
    <div className="import-result" role="status">
      <p>
        {result.applied.length} fiche(s) appliquée(s), {result.skipped.length} ignorée(s), {refused.length} non appliquée(s).
      </p>
      {refused.length > 0 && (
        <ul>
          {refused.map(([rid, why]) => (
            <li key={rid}>
              {rid} : {why}
            </li>
          ))}
        </ul>
      )}
      <button className="link-button" type="button" onClick={onClose}>
        Fermer
      </button>
    </div>
  );
}

function RevertBox({ plan, busy, onCancel, onConfirm }: { plan: RevertPlan; busy: boolean; onCancel: () => void; onConfirm: () => void }) {
  const kept = Object.entries(plan.keep_bottles);
  return (
    <div className="modal-backdrop">
      <div className="modal" role="dialog" aria-modal="true" aria-labelledby="revert-title">
        <h2 id="revert-title">Annuler cet import ?</h2>
        <ul>
          {plan.remove_bottles.length > 0 && <li>Bouteilles retirées : {plan.remove_bottles.join(', ')}</li>}
          {kept.map(([name, why]) => (
            <li key={name}>
              Conservée (dépubliée) : {name}, {why}
            </li>
          ))}
          {plan.restore_fields.length > 0 && <li>{plan.restore_fields.length} valeur(s) remise(s) comme avant l’import</li>}
          {plan.keep_fields.length > 0 && <li>{plan.keep_fields.length} valeur(s) modifiée(s) depuis : gardée(s)</li>}
          {plan.remove_rows > 0 && <li>{plan.remove_rows} élément(s) importé(s) retiré(s) (sources, images, notes…)</li>}
          {plan.keep_rows.length > 0 && <li>{plan.keep_rows.length} élément(s) modifié(s) depuis : gardé(s)</li>}
        </ul>
        <p className="muted">Rien de ce que vous avez ajouté ou modifié après l’import n’est perdu. Une sauvegarde est faite avant.</p>
        <div className="choice-row">
          <button className="btn btn-danger" type="button" disabled={busy} onClick={onConfirm}>
            {busy ? 'Annulation…' : 'Annuler l’import'}
          </button>
          <button className="btn" type="button" onClick={onCancel}>
            Retour
          </button>
        </div>
      </div>
    </div>
  );
}
