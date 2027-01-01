import { useState } from 'react';
import { perceptionText } from '../../shared/AromaScales';
import { IaJobs } from '../ia/IaJobs';
import { FicheQuality } from '../qualite/FicheQuality';
import { api, explain, type AdminBottle, type Rating } from './api';
import { chf } from '../../shared/money';
import { todayInZurich } from '../../shared/today';

const DETAIL: [string, string][] = [
  ['nose', 'Nez'],
  ['palate', 'Bouche'],
  ['finish', 'Finale'],
  ['balance', 'Équilibre'],
  ['pleasure', 'Plaisir'],
];
const INTENT: Record<string, string> = { yes: 'Oui', maybe: 'Peut-être', no: 'Non' };
const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '—');

interface Props {
  bottle: AdminBottle;
  /** Ouvre la saisie de la fiche (correction d'un point du contrôle qualité). */
  onEdit?: () => void;
  onUpdate: (b: AdminBottle) => void;
  onDeleted: () => void;
}

/** « Avis de Camille » si l'autre hôte a donné son prénom ; sinon un titre neutre, jamais une adresse. */
const titleOf = (h: { displayName?: string | null }) => {
  if (!h.displayName) return 'Avis de l’autre hôte';
  return /^[aeiouyhàâäéèêëîïôöùûü]/i.test(h.displayName) ? `Avis d’${h.displayName}` : `Avis de ${h.displayName}`;
};

function RatingHead({ r }: { r: Pick<Rating, 'score100' | 'ratedOn' | 'valueForMoney10'> }) {
  return (
    <div className="rating-card-head">
      <strong>{r.score100 ?? '—'}/100</strong>
      <span className="muted small">
        {date(r.ratedOn)}
        {r.valueForMoney10 !== null && <span>Qualité-prix : {r.valueForMoney10}/10</span>}
      </span>
    </div>
  );
}

/** Écriture depuis la fiche : l'erreur s'affiche dans le bloc concerné, la fiche reste ouverte. */
function useRun(onUpdate: (b: AdminBottle) => void) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const run = async (fn: () => Promise<{ bottle: AdminBottle } | AdminBottle>) => {
    setError(null);
    setBusy(true);
    try {
      const r = await fn();
      onUpdate('bottle' in r ? r.bottle : r);
      return true;
    } catch (e) {
      setError(explain(e));
      return false;
    } finally {
      setBusy(false);
    }
  };
  return { run, busy, error };
}

/** Évaluations datées de l'hôte connecté, puis l'avis du second hôte, toujours à part. */
export function HostRatings({ bottle: b, onNew, onRate, signalLabels, axes, onUpdate }: {
  bottle: AdminBottle;
  onNew: () => void;
  /** Ouvre l'évaluation rapide (lot 7b) sur une évaluation existante. */
  onRate: (rating: Rating) => void;
  /** Libellés des signaux de l'évaluation rapide (référentiel du serveur). */
  signalLabels: Record<string, string>;
  axes: { key: string; label: string }[];
  onUpdate: (b: AdminBottle) => void;
}) {
  const { run, error } = useRun(onUpdate);
  const signalLabel = (k: string) => signalLabels[k] ?? k;
  return (
    <section className="fiche-section" aria-labelledby="p-eval" data-testid="fiche-evaluations" data-part="evaluations">
      <h3 id="p-eval">Mes évaluations</h3>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {b.private.ratings.length === 0 && <p className="muted">Aucune évaluation.</p>}
      <ul className="plain-list rating-cards">
        {b.private.ratings.map((r) => (
          <li key={r.id}>
            <RatingHead r={r} />
            {r.detail20 && (
              <p className="muted small">{DETAIL.map(([k, l]) => `${l} ${r.detail20?.[k] ?? '—'}`).join(' · ')}</p>
            )}
            {(r.likedSignals.length > 0 || r.dislikedSignals.length > 0) && (
              <p className="small" data-testid="rating-signals">
                {r.likedSignals.length > 0 && <span>+ {r.likedSignals.map(signalLabel).join(', ')}</span>}
                {r.likedSignals.length > 0 && r.dislikedSignals.length > 0 && ' · '}
                {r.dislikedSignals.length > 0 && <span>− {r.dislikedSignals.map(signalLabel).join(', ')}</span>}
              </p>
            )}
            {perceptionText(r.perceptions, axes) && <p className="small">Perçu : {perceptionText(r.perceptions, axes)}</p>}
            {r.comment && <p>{r.comment}</p>}
            <label className="check small">
              <input type="checkbox" checked={r.hiddenFromCard ?? false} onChange={(e) => void run(() => api.ratingCard(b.id, r.id, e.target.checked))} />
              <span>Exclure de la carte</span>
            </label>
            <div className="rating-card-actions">
            <button className="link-button" type="button" onClick={() => onRate(r)}>
              Modifier
            </button>
            <button className="link-button danger-link" type="button" onClick={() => void run(() => api.deleteRating(b.id, r.id))}>
              Supprimer
            </button>
            </div>
          </li>
        ))}
      </ul>
      <button className="btn btn-primary fiche-wide" type="button" onClick={onNew}>
        Nouvelle évaluation
      </button>
      {/* Lot 8b : l'avis de l'autre hôte, consultable mais jamais modifiable d'ici. */}
      {(b.private.otherHosts ?? []).map((h) => (
        <div role="group" className="other-host" aria-label={titleOf(h)} data-testid="avis-autre-hote" key={h.name}>
          <h3>{titleOf(h)}</h3>
          <p className="muted small">
            {[h.favorite ? 'Favori' : null, h.repurchaseIntent ? `Racheter : ${INTENT[h.repurchaseIntent]}` : null].filter(Boolean).join(' · ') ||
              'Lecture seule'}
          </p>
          <ul className="plain-list rating-cards">
            {h.ratings.map((r) => (
              <li key={r.id}>
                <RatingHead r={r} />
                {(r.likedSignals.length > 0 || r.dislikedSignals.length > 0) && (
                  <span className="small">
                    {r.likedSignals.length > 0 && <span>+ {r.likedSignals.map(signalLabel).join(', ')}</span>}
                    {r.likedSignals.length > 0 && r.dislikedSignals.length > 0 && ' · '}
                    {r.dislikedSignals.length > 0 && <span>− {r.dislikedSignals.map(signalLabel).join(', ')}</span>}
                  </span>
                )}
                {r.comment && <p>{r.comment}</p>}
              </li>
            ))}
          </ul>
        </div>
      ))}
    </section>
  );
}

/** Données privées de Lionel, sous la fiche invité. Jamais visibles des invités. */
export function PrivatePanel({ bottle: b, onEdit, onUpdate, onDeleted }: Props) {
  const { run, busy, error } = useRun(onUpdate);
  return (
    <div className="private" data-testid="private-panel" data-part="gestion">
      <p className="private-note">Partie privée : visible seulement dans la gestion.</p>
      {b.fromRevertedImport && (
        <p className="muted" data-testid="reverted-import">
          Fiche conservée après l’annulation d’un import, car elle contient un historique (évaluation, achat ou modification). Elle n’est plus publiée.
        </p>
      )}
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}

      {/* Synthèse (mandat ergonomie du 27.12) : les actions sont sous l'identification ; le favori près du nom ;
          l'intention de rachat se saisit dans « Évaluer » (une seule valeur, celle de l'hôte). */}
      <section className="fiche-section" aria-labelledby="p-etat">
        <h3 id="p-etat">En bref</h3>
        <dl className="technical technical-rows boxed" data-testid="fiche-synthese">
          {(
            [
              ['État de la bouteille', b.status === 'available' ? 'Disponible' : 'Terminée'],
              ['Carte des invités', b.onCard ? 'Visible' : 'Absente'],
              ['Favori', b.private.favorite ? 'Oui' : 'Non'],
              ['Intention de rachat', b.private.repurchaseIntent ? (INTENT[b.private.repurchaseIntent] ?? b.private.repurchaseIntent) : 'Non renseignée'],
              ['Histoire', b.form.story_text && !b.storyValidated ? 'À valider' : null],
            ] as const
          ).map(
            ([label, value]) =>
              value && (
                <div key={label}>
                  <dt>{label}</dt>
                  <dd>{value}</dd>
                </div>
              ),
          )}
        </dl>
      </section>

      <section className="fiche-section" aria-labelledby="p-achats">
        <h3 id="p-achats">Achats</h3>
        {b.private.acquisitions.length === 0 && <p className="muted">Aucun achat enregistré.</p>}
        <ul className="plain-list rating-cards">
          {b.private.acquisitions.map((a) => (
            <li key={a.id}>
              <div className="rating-card-head">
                <strong>{a.priceChf !== null ? chf(a.priceChf) : 'Prix inconnu'}</strong>
                <span className="muted small">{a.acquiredOn ? date(a.acquiredOn) : 'Date non renseignée'}</span>
              </div>
              <p className="muted small">{a.supplier ?? 'Fournisseur non renseigné'}</p>
              {a.comment && <p>{a.comment}</p>}
              <button className="link-button danger-link" type="button" onClick={() => void run(() => api.deleteAcquisition(b.id, a.id))}>
                Supprimer
              </button>
            </li>
          ))}
        </ul>
        <AcquisitionForm busy={busy} onSubmit={(body) => run(() => api.acquisition(b.id, body))} />
      </section>

      <details className="fiche-section fiche-more" data-testid="notes-generales">
        <summary>
          <h3>Notes générales (facultatives)</h3>
        </summary>
        <p className="muted small">Distinctes des impressions datées de chaque évaluation.</p>
        <NotesField key={b.id} value={b.private.notes ?? ''} onSave={(notes) => void run(() => api.ownerNote(b.id, { notes: notes || null }))} />
      </details>

      {/* Ordre validé le 28.12 : évaluations, achats, notes générales, contrôle qualité, suppression. */}
      {b.importQuality && (
        <section className="fiche-section" aria-labelledby="p-import" data-testid="import-quality">
          <h3 id="p-import">À vérifier (préparation de la fiche)</h3>
          {b.importQuality.notes_for_lionel && <p>{b.importQuality.notes_for_lionel}</p>}
          {!!b.importQuality.warnings?.length && (
            <ul className="plain-list">
              {b.importQuality.warnings.map((w) => (
                <li key={w}>{w}</li>
              ))}
            </ul>
          )}
        </section>
      )}
      <FicheQuality id={b.id} version={b} onEdit={onEdit} />
      <IaJobs bottle={b.id} canRequest={b.photos.length > 0} onChanged={() => void run(() => api.get(b.id))} />

      <DeleteSection bottle={b} onDeleted={onDeleted} />
    </div>
  );
}

function NotesField({ value, onSave }: { value: string; onSave: (v: string) => void }) {
  const [text, setText] = useState(value);
  return (
    <div className="field">
      <label htmlFor="p-notes">Notes personnelles</label>
      <textarea id="p-notes" rows={3} maxLength={5000} value={text} onChange={(e) => setText(e.target.value)} onBlur={() => text !== value && onSave(text)} />
    </div>
  );
}

function AcquisitionForm({ busy, onSubmit }: { busy: boolean; onSubmit: (body: unknown) => Promise<boolean> }) {
  const [open, setOpen] = useState(false);
  const [price, setPrice] = useState('');
  const [on, setOn] = useState('');
  const [precision, setPrecision] = useState('day');
  const [supplier, setSupplier] = useState('');
  const [comment, setComment] = useState('');
  if (!open)
    return (
      <button className="btn fiche-wide" type="button" onClick={() => setOpen(true)}>
        Ajouter un achat
      </button>
    );
  return (
    <form
      className="sub-form"
      onSubmit={(e) => {
        e.preventDefault();
        void onSubmit({
          price_chf: price === '' ? null : Number(price),
          acquired_on: on || null,
          acquired_on_precision: on ? precision : null,
          supplier: supplier || null,
          comment: comment || null,
        }).then((ok) => ok && setOpen(false));
      }}
    >
      <div className="form-grid">
        <div className="field">
          <label htmlFor="a-price">Prix payé (CHF)</label>
          <input id="a-price" type="number" min={0} step={0.05} value={price} onChange={(e) => setPrice(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="a-date">Date d’achat</label>
          <input id="a-date" type="date" max={todayInZurich()} value={on} onChange={(e) => setOn(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="a-precision">Précision de la date</label>
          <select id="a-precision" value={precision} onChange={(e) => setPrecision(e.target.value)}>
            <option value="day">Jour exact</option>
            <option value="month">Mois</option>
            <option value="year">Année</option>
          </select>
        </div>
        <div className="field">
          <label htmlFor="a-supplier">Fournisseur</label>
          <input id="a-supplier" maxLength={160} value={supplier} onChange={(e) => setSupplier(e.target.value)} />
        </div>
      </div>
      <div className="field">
        <label htmlFor="a-comment">Commentaire</label>
        <textarea id="a-comment" rows={2} maxLength={2000} value={comment} onChange={(e) => setComment(e.target.value)} />
      </div>
      <div className="link-actions">
        <button className="btn btn-primary" type="submit" disabled={busy}>
          Enregistrer l’achat
        </button>
        <button className="btn" type="button" onClick={() => setOpen(false)}>
          Annuler
        </button>
      </div>
    </form>
  );
}

function DeleteSection({ bottle: b, onDeleted }: { bottle: AdminBottle; onDeleted: () => void }) {
  const [impact, setImpact] = useState<Awaited<ReturnType<typeof api.impact>>['impact'] | null>(null);
  const [name, setName] = useState('');
  const [error, setError] = useState<string | null>(null);

  return (
    <section className="fiche-section danger-zone" aria-labelledby="p-suppr">
      <h3 id="p-suppr">Suppression définitive</h3>
      <p className="muted small">Exceptionnelle : préférez « Marquer terminée », réversible. La suppression ne peut pas être annulée.</p>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {!impact ? (
        <button
          className="btn btn-danger"
          type="button"
          onClick={() => {
            setError(null);
            api
              .impact(b.id)
              .then((d) => setImpact(d.impact))
              .catch((e: unknown) => setError(explain(e)));
          }}
        >
          Supprimer définitivement…
        </button>
      ) : (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            setError(null);
            api
              .destroy(b.id, name)
              .then(onDeleted)
              .catch((err: unknown) => setError(explain(err)));
          }}
        >
          <p>Seront supprimés :</p>
          <ul>
            <li>la fiche{impact.onCard ? ', qui disparaîtra de la carte' : ''} ;</li>
            <li>{impact.ratings} évaluation(s), {impact.acquisitions} achat(s) ;</li>
            <li>{impact.photos} image(s) et {impact.sources} source(s).</li>
          </ul>
          <p className="muted small">L’historique (archivage, journal) conserve le nom et l’identifiant.</p>
          <div className="field">
            <label htmlFor="d-name">Pour confirmer, saisissez le nom exact : « {impact.name} »</label>
            <input id="d-name" value={name} onChange={(e) => setName(e.target.value)} autoComplete="off" />
          </div>
          <div className="link-actions">
            <button className="btn btn-danger" type="submit" disabled={name !== impact.name}>
              Supprimer définitivement
            </button>
            <button className="btn" type="button" onClick={() => setImpact(null)}>
              Annuler
            </button>
          </div>
        </form>
      )}
    </section>
  );
}
