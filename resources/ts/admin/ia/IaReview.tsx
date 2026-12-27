import { useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';
import { ClassificationPanel } from '../collection/ClassificationPanel';

interface Proposal {
  field: string;
  value: string | number;
  source_label: string;
  source_url: string | null;
  confidence: number;
  is_estimate: boolean;
  status: 'proposee' | 'acceptee' | 'refusee';
}

interface Detail {
  job: { id: string; status: string; provider: string; error: string | null };
  bottle: { id: string; name: string; category: string | null; draft: boolean; simulation: boolean; published: boolean };
  values: Record<string, string | number | null>;
  /** Lot 9F : valeurs existantes qu'une proposition remplacerait (jeton de la valeur vue, correction sourcée ou non). */
  replacing?: Record<string, { token: string; sourced: boolean }>;
  proposals: Proposal[];
  current: { url: string; transparent: boolean } | null;
  visual: { source: string; url: string; transparent: boolean; simulated: boolean } | null;
  duplicates: { same: { id: string; name: string }[]; similar: { id: string; name: string }[] };
}

export const FIELDS: Record<string, string> = {
  name: 'Nom',
  brand: 'Marque',
  expression: 'Expression',
  producer: 'Producteur',
  distillery: 'Distillerie',
  bottler: 'Embouteilleur',
  country: 'Pays',
  region: 'Région',
  age_statement: 'Mention d’âge',
  edition: 'Édition',
  batch: 'Lot',
  cask: 'Fût',
  character: 'Caractère',
  description: 'Description',
  nose: 'Nez',
  palate: 'Bouche',
  finish: 'Finale',
  abv: 'Degré (% vol.)',
  age_years: 'Âge (ans)',
  vintage: 'Millésime',
  bottled_year: 'Année d’embouteillage',
  volume_ml: 'Contenance (ml)',
};

/** Nature d'une proposition (9B) : lue sur l'étiquette, déduite, sourcée ou estimée ; jamais présentée comme vérifiée. */
export function natureOf(p: Pick<Proposal, 'source_label' | 'source_url' | 'is_estimate'>): string {
  if (/lue/i.test(p.source_label)) return 'Lu sur l’étiquette';
  if (/déduit/i.test(p.source_label)) return 'Déduit';
  if (p.source_url && !p.is_estimate) return 'Sourcé';
  return 'Estimé';
}

/** Champs d'identité dont l'absence est dite (« inconnu ») plutôt que comblée. */
const IDENTITY = ['name', 'brand', 'producer', 'country', 'abv', 'volume_ml'];

const DECISION: Record<Proposal['status'], string> = { proposee: 'En attente', acceptee: 'Acceptée', refusee: 'Refusée' };

/** Revue d'une demande (2b) : original et visuel côte à côte, propositions acceptées ou refusées champ par champ. */
export function IaReview({ id, onChanged, onNext }: { id: string; onChanged: () => void; onNext?: () => void }) {
  const [detail, setDetail] = useState<Detail | null>(null);
  const [chosen, setChosen] = useState<Record<string, boolean>>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [info, setInfo] = useState<string | null>(null);
  const [zoom, setZoom] = useState<string | null>(null);

  const load = async () => {
    const d = await requestJson<Detail>('GET', `/gestion/api/ia/demandes/${id}`);
    setDetail(d);
    // Par défaut, rien n'est coché : l'acceptation est toujours un geste explicite.
    setChosen({});
  };

  useEffect(() => {
    let cancelled = false;
    requestJson<Detail>('GET', `/gestion/api/ia/demandes/${id}`)
      .then((d) => !cancelled && setDetail(d))
      .catch((e: unknown) => !cancelled && setError(explain(e)));
    return () => {
      cancelled = true;
    };
  }, [id]);

  const run = async (action: () => Promise<string | void>) => {
    setBusy(true);
    setError(null);
    setInfo(null);
    try {
      const message = await action();
      if (message) setInfo(message);
      await load();
      onChanged();
    } catch (e) {
      setError(explain(e));
    } finally {
      setBusy(false);
    }
  };

  const unknown = detail
    ? IDENTITY.filter((f) => !detail.proposals.some((p) => p.field === f) && (detail.values[f] === null || detail.values[f] === undefined || detail.values[f] === ''))
    : [];
  if (!detail) return <div className="ia-review">{error ? <p className="error" role="alert">{error}</p> : <p>Chargement…</p>}</div>;

  const pending = detail.proposals.filter((p) => p.status === 'proposee');
  const accept = pending.filter((p) => chosen[p.field]).map((p) => p.field);
  const { visual, current } = detail;
  const done = detail.job.status === 'termine';

  return (
    <div className="ia-review" aria-label={`Revue : ${detail.bottle.name}`}>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {info && (
        <p className="success" role="status">
          {info}
        </p>
      )}
      {detail.job.error && <p className="ia-error">{detail.job.error}</p>}
      {detail.job.provider === 'simule' && (
        <p className="warnings">
          Moteur SIMULÉ : valeurs et visuel fictifs. Ils ne s’appliquent qu’à un brouillon créé par photo et non publié ; la fiche reste alors non publiable jusqu’à
          « Sortir de la simulation ».
        </p>
      )}
      {detail.job.provider === 'regles' && (
        <p className="warnings">Audit par règles : corrections mécaniques seulement (aucune donnée nouvelle). La provenance des champs corrigés est conservée.</p>
      )}
      {detail.bottle.simulation && (
        <p className="ia-actions">
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() => void run(async () => (await requestJson('POST', `/gestion/api/ia/brouillons/${detail.bottle.id}/sortie-simulation`), 'Fiche sortie de la simulation : elle peut être complétée puis publiée.'))}
          >
            Sortir de la simulation
          </button>
          <small>Remplacez d’abord, dans la collection, chaque valeur simulée acceptée.</small>
        </p>
      )}
      {(detail.duplicates.same.length > 0 || detail.duplicates.similar.length > 0) && (
        <p className="warnings" role="alert">
          Doublon possible : {[...detail.duplicates.same, ...detail.duplicates.similar].map((d) => d.name).join(', ')}. Vérifiez avant d’accepter le nom.
        </p>
      )}

      <div className="ia-visuals">
        <figure>
          {current ? (
            <button type="button" className="image-button" onClick={() => setZoom(current.url)}>
              <img src={current.url} alt="Photo actuelle" className={current.transparent ? 'cutout' : undefined} />
            </button>
          ) : (
            <div className="ia-empty">Aucune photo</div>
          )}
          <figcaption>Photo actuelle</figcaption>
        </figure>
        <figure>
          {visual ? (
            <button type="button" className="image-button" onClick={() => setZoom(visual.url)}>
              <img src={visual.url} alt="Visuel détouré proposé" className="cutout" />
            </button>
          ) : (
            <div className="ia-empty">Aucun visuel proposé</div>
          )}
          <figcaption>Visuel détouré proposé{visual?.transparent ? ' (fond transparent)' : ''}</figcaption>
        </figure>
      </div>
      {visual && (
        <p className="ia-actions">
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() =>
              void run(async () => (await requestJson('POST', `/gestion/api/ia/demandes/${id}/visuel/validation`, { source: visual.source }), 'Visuel validé : c’est désormais la photo principale de la fiche.'))
            }
          >
            Valider le visuel
          </button>
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() => void run(async () => (await requestJson('POST', `/gestion/api/ia/demandes/${id}/visuel/refus`, { source: visual.source }), 'Visuel refusé.'))}
          >
            Refuser le visuel
          </button>
        </p>
      )}
      {zoom && (
        <div className="ia-zoom" role="dialog" aria-label="Agrandissement" onClick={() => setZoom(null)}>
          <img src={zoom} alt="Agrandissement" />
          <button className="btn" type="button" onClick={() => setZoom(null)}>
            Fermer
          </button>
        </div>
      )}

      <div className="restore-table-wrap">
        <table className="ia-table">
          <thead>
            <tr>
              <th scope="col">Accepter</th>
              <th scope="col">Champ</th>
              <th scope="col">Actuel</th>
              <th scope="col">Proposé</th>
            </tr>
          </thead>
          <tbody>
            {detail.proposals.map((p) => (
              <tr key={p.field}>
                <td>
                  {p.status === 'proposee' && detail.replacing?.[p.field] && !detail.replacing[p.field].sourced ? (
                    <span className="muted small" data-testid="ia-non-remplace">
                      Correction non sourcée : la valeur actuelle est conservée
                    </span>
                  ) : p.status === 'proposee' ? (
                    <input
                      type="checkbox"
                      aria-label={detail.replacing?.[p.field] ? `Remplacer ${FIELDS[p.field] ?? p.field}` : `Accepter ${FIELDS[p.field] ?? p.field}`}
                      checked={Boolean(chosen[p.field])}
                      disabled={!done || busy}
                      onChange={(e) => setChosen({ ...chosen, [p.field]: e.target.checked })}
                    />
                  ) : (
                    DECISION[p.status]
                  )}
                </td>
                <th scope="row">{FIELDS[p.field] ?? p.field}</th>
                <td>
                  {detail.values[p.field] ?? '—'}
                  {detail.replacing?.[p.field] && <small data-testid="ia-remplacement"> (valeur existante : ne change que si vous cochez « Remplacer »)</small>}
                </td>
                <td>
                  {String(p.value)}
                  <small>
                    {' '}
                    — {p.source_url ? <a href={p.source_url} rel="noreferrer noopener" target="_blank">{p.source_label}</a> : p.source_label} · confiance{' '}
                    {Math.round(p.confidence * 100)} % · <span data-testid="ia-nature">{natureOf(p)}</span>
                  </small>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {detail.proposals.length > 0 && unknown.length > 0 && (
        <p className="muted small" data-testid="ia-inconnus">
          Inconnu (ni lu ni proposé, rien n’est inventé) : {unknown.map((f) => FIELDS[f] ?? f).join(', ')}.
        </p>
      )}
      {detail.bottle.draft && (
        <ClassificationPanel bottleId={detail.bottle.id} onApplied={() => void load()} title="Type, sous-catégorie et mots-clés proposés" />
      )}
      {pending.length > 0 && (
        <p className="ia-actions">
          <button className="btn" type="button" disabled={busy || !done} onClick={() => setChosen(Object.fromEntries(pending.filter((p) => detail.replacing?.[p.field]?.sourced !== false).map((p) => [p.field, true])))}>
            Tout cocher
          </button>
          <button
            className="btn btn-primary"
            type="button"
            disabled={busy || !done || accept.length === 0}
            onClick={() =>
              void run(async () => {
                const refuse = pending.filter((p) => !chosen[p.field]).map((p) => p.field);
                const replace = Object.fromEntries(accept.filter((f) => detail.replacing?.[f]).map((f) => [f, detail.replacing![f].token]));
                const r = await requestJson<{ applied: string[]; refused: string[] }>('POST', `/gestion/api/ia/demandes/${id}/decisions`, { accept, refuse, replace });
                return `${r.applied.length} champ(s) appliqué(s) à la fiche, ${r.refused.length} refusé(s). La fiche n’est pas publiée.`;
              })
            }
          >
            Appliquer la sélection ({accept.length}) et refuser le reste
          </button>
          <button
            className="btn"
            type="button"
            disabled={busy || !done}
            onClick={() =>
              void run(async () => {
                await requestJson('POST', `/gestion/api/ia/demandes/${id}/decisions`, { accept: [], refuse: pending.map((p) => p.field) });
                return 'Propositions refusées.';
              })
            }
          >
            Tout refuser
          </button>
        </p>
      )}
      {!done && <p className="muted">Les propositions pourront être appliquées une fois la demande terminée.</p>}
      <p className="ia-actions">
        <a href="/gestion/collection">Ouvrir la collection pour compléter ou publier la fiche</a>
        {onNext && (
          <button className="btn" type="button" onClick={onNext}>
            Bouteille suivante
          </button>
        )}
      </p>
    </div>
  );
}
