import { useState } from 'react';
import { FicheQuality } from '../qualite/FicheQuality';
import { api, explain, uploadCutout, uploadPhoto, type AdminBottle, type Framing, type Rating } from './api';
import { ClassificationPanel } from './ClassificationPanel';
import { FramingEditor } from './FramingEditor';

const DETAIL: [string, string][] = [
  ['nose', 'Nez'],
  ['palate', 'Bouche'],
  ['finish', 'Finale'],
  ['balance', 'Équilibre'],
  ['pleasure', 'Plaisir'],
];
const INTENT: Record<string, string> = { yes: 'Oui', maybe: 'Peut-être', no: 'Non' };
const today = () => new Date().toISOString().slice(0, 10);
const chf = new Intl.NumberFormat('fr-CH', { style: 'currency', currency: 'CHF' });
const date = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('fr-CH') : '—');

interface Props {
  bottle: AdminBottle;
  /** Ouvre l'évaluation rapide (lot 7b) : nouvelle, ou modification d'une évaluation existante. */
  onRate: (rating?: Rating) => void;
  /** Ouvre la saisie de la fiche (correction d'un point du contrôle qualité). */
  onEdit?: () => void;
  /** Libellés des signaux de l'évaluation rapide (référentiel du serveur). */
  signalLabels: Record<string, string>;
  onUpdate: (b: AdminBottle) => void;
  onDeleted: () => void;
}

/** Données privées de Lionel, sous la fiche invité. Jamais visibles des invités. */
export function PrivatePanel({ bottle: b, onRate, onEdit, signalLabels, onUpdate, onDeleted }: Props) {
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const signalLabel = (k: string) => signalLabels[k] ?? k;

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

  return (
    <div className="private" data-testid="private-panel">
      <p className="private-note">Partie privée : visible seulement dans la gestion.</p>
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
        <p data-testid="fiche-synthese">
          {[
            b.status === 'available' ? 'Disponible' : 'Terminée',
            b.onCard ? 'visible sur la carte' : 'absente de la carte',
            b.private.favorite ? 'favori' : null,
            b.private.repurchaseIntent ? `racheter : ${INTENT[b.private.repurchaseIntent]?.toLowerCase() ?? b.private.repurchaseIntent}` : null,
            b.form.story_text && !b.storyValidated ? 'histoire à valider' : null,
          ]
            .filter(Boolean)
            .join(' · ')}
        </p>
      </section>

      <PhotoSection bottle={b} busy={busy} run={run} />
      <ClassificationPanel bottleId={b.id} onApplied={() => void run(() => api.get(b.id))} />

      <section className="fiche-section" aria-labelledby="p-eval">
        <h3 id="p-eval">Mes évaluations</h3>
        {b.private.ratings.length === 0 && <p className="muted">Aucune évaluation.</p>}
        <ul className="plain-list">
          {b.private.ratings.map((r) => (
            <li key={r.id}>
              <strong>{r.score100 ?? '—'}/100</strong> · {date(r.ratedOn)}
              {r.valueForMoney10 !== null && ` · qualité-prix ${r.valueForMoney10}/10`}
              {r.detail20 && (
                <span className="muted small">
                  {' '}
                  ({DETAIL.map(([k, l]) => `${l} ${r.detail20?.[k] ?? '—'}`).join(', ')})
                </span>
              )}
              {(r.likedSignals.length > 0 || r.dislikedSignals.length > 0) && (
                <p className="small" data-testid="rating-signals">
                  {r.likedSignals.length > 0 && <span>+ {r.likedSignals.map(signalLabel).join(', ')}</span>}
                  {r.likedSignals.length > 0 && r.dislikedSignals.length > 0 && ' · '}
                  {r.dislikedSignals.length > 0 && <span>− {r.dislikedSignals.map(signalLabel).join(', ')}</span>}
                </p>
              )}
              {r.comment && <p>{r.comment}</p>}
              <label className="check small">
                <input type="checkbox" checked={r.hiddenFromCard ?? false} onChange={(e) => void run(() => api.ratingCard(b.id, r.id, e.target.checked))} />
                <span>Exclure de la carte</span>
              </label>
              <button className="link-button" type="button" onClick={() => onRate(r)}>
                Modifier
              </button>{' '}
              <button className="link-button" type="button" onClick={() => void run(() => api.deleteRating(b.id, r.id))}>
                Supprimer
              </button>
            </li>
          ))}
        </ul>
      </section>

      {/* Lot 8b : l'avis de l'autre hôte, consultable mais jamais modifiable d'ici. */}
      {(b.private.otherHosts ?? []).map((h) => (
        <section className="fiche-section other-host" aria-label={`Avis de ${h.name}`} data-testid="avis-autre-hote" key={h.name}>
          <h3>Avis de {h.name}</h3>
          <p className="muted small">
            {[h.favorite ? 'Favori' : null, h.repurchaseIntent ? `Racheter : ${INTENT[h.repurchaseIntent]}` : null].filter(Boolean).join(' · ') ||
              'Lecture seule.'}
          </p>
          <ul className="plain-list">
            {h.ratings.map((r) => (
              <li key={r.id}>
                <strong>{r.score100 ?? '—'}/100</strong> · {date(r.ratedOn)}
                {r.valueForMoney10 !== null && ` · qualité-prix ${r.valueForMoney10}/10`}
                {(r.likedSignals.length > 0 || r.dislikedSignals.length > 0) && (
                  <span className="small">
                    {' · '}
                    {r.likedSignals.length > 0 && <span>+ {r.likedSignals.map(signalLabel).join(', ')}</span>}
                    {r.likedSignals.length > 0 && r.dislikedSignals.length > 0 && ' · '}
                    {r.dislikedSignals.length > 0 && <span>− {r.dislikedSignals.map(signalLabel).join(', ')}</span>}
                  </span>
                )}
                {r.comment && <p>{r.comment}</p>}
              </li>
            ))}
          </ul>
        </section>
      ))}

      <details className="fiche-section fiche-more" data-testid="notes-generales">
        <summary>
          <h3>Notes générales (facultatives)</h3>
        </summary>
        <p className="muted small">Distinctes des impressions datées de chaque évaluation.</p>
        <NotesField key={b.id} value={b.private.notes ?? ''} onSave={(notes) => void run(() => api.ownerNote(b.id, { notes: notes || null }))} />
        <MarketPriceField
          key={`m-${b.id}`}
          value={b.private.marketPriceChf}
          onSave={(v) => void run(() => api.ownerNote(b.id, { market_price_chf: v }))}
        />
      </details>

      <section className="fiche-section" aria-labelledby="p-achats">
        <h3 id="p-achats">Achats</h3>
        {b.private.acquisitions.length === 0 && <p className="muted">Aucun achat enregistré.</p>}
        <ul className="plain-list">
          {b.private.acquisitions.map((a) => (
            <li key={a.id}>
              {date(a.acquiredOn)} · {a.priceChf !== null ? chf.format(a.priceChf) : 'prix inconnu'}
              {a.supplier && ` · ${a.supplier}`}
              {a.comment && <p className="muted">{a.comment}</p>}
              <button className="link-button" type="button" onClick={() => void run(() => api.deleteAcquisition(b.id, a.id))}>
                Supprimer
              </button>
            </li>
          ))}
        </ul>
        <AcquisitionForm busy={busy} onSubmit={(body) => run(() => api.acquisition(b.id, body))} />
      </section>

      {/* Contrôle qualité tout en bas (mandat du 27.12). */}
      <FicheQuality id={b.id} version={b} onEdit={onEdit} />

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

function MarketPriceField({ value, onSave }: { value: number | null; onSave: (v: number | null) => void }) {
  const initial = value === null ? '' : String(value);
  const [text, setText] = useState(initial);
  return (
    <div className="field">
      <label htmlFor="p-market">Prix du marché suisse estimé (CHF, facultatif)</label>
      <input
        id="p-market"
        type="number"
        inputMode="decimal"
        min={0}
        step={0.01}
        value={text}
        onChange={(e) => setText(e.target.value)}
        onBlur={() => text !== initial && onSave(text === '' ? null : Number(text))}
      />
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
      <button className="btn" type="button" onClick={() => setOpen(true)}>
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
          <input id="a-date" type="date" max={today()} value={on} onChange={(e) => setOn(e.target.value)} />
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

function PhotoSection({
  bottle: b,
  busy,
  run,
}: {
  bottle: AdminBottle;
  busy: boolean;
  run: (fn: () => Promise<{ bottle: AdminBottle } | AdminBottle>) => Promise<boolean>;
}) {
  const original = b.photos.find((p) => p.kind === 'original');
  const thumbs = b.photos.filter((p) => p.kind === 'harmonized' && p.variant === 'thumb' && !p.needsReview);
  const publishable = thumbs.find((p) => p.primary) ?? thumbs[0];
  const pending = b.photos.filter((p) => p.kind === 'harmonized' && p.variant === 'thumb' && p.needsReview && !p.cutout);
  const cutout = b.photos.find((p) => p.kind === 'harmonized' && p.variant === 'detail' && p.needsReview && p.cutout);
  const [cutting, setCutting] = useState<string | null>(null);
  const [framing, setFraming] = useState(false);
  // Seule la photo publiable issue de l'original se recadre ; un visuel détouré ou importé suit la bouteille.
  const reframable = original?.width && publishable?.processing === 'none';
  const detour = async () => {
    if (!original?.width || !original.height) return;
    setCutting('Détourage en cours sur cet appareil (la première fois, le modèle de 44 Mo est téléchargé)…');
    const ok = await run(async () => {
      const { computeMask, CUTOUT_MODEL } = await import('../detourage/cutout');
      const { mask, sha256 } = await computeMask(original.url, original.width ?? 0, original.height ?? 0);
      return uploadCutout(b.id, mask, original.id, sha256, CUTOUT_MODEL);
    });
    setCutting(ok ? null : 'Le détourage n’a pas abouti : essayez une photo sur un fond plus uni, ou depuis un ordinateur.');
  };
  return (
    <section className="fiche-section" aria-labelledby="p-photo">
      <h3 id="p-photo">Photo</h3>
      <p className="muted small">
        JPEG, PNG ou WebP. L’original reste privé (métadonnées et position GPS supprimées) ; la carte reçoit la bouteille entière, cadrée en 4:5 sans déformation ; le cadrage peut être corrigé sans toucher à l’original.
      </p>
      <div className="photo-pair">
        {publishable && (
          <figure>
            <img src={publishable.url} alt="Image publiable" />
            <figcaption>Publiable</figcaption>
          </figure>
        )}
        {original && (
          <figure>
            <a href={original.url} target="_blank" rel="noopener">
              Ouvrir l’original privé
            </a>
          </figure>
        )}
      </div>
      {pending.map((p) => (
        <div className="visual-review" key={p.id}>
          <figure>
            <img src={p.url} alt="Visuel retouché à valider" />
            <figcaption>Retouché, masqué aux invités</figcaption>
          </figure>
          <button className="btn" type="button" disabled={busy} onClick={() => void run(() => api.approveVisual(b.id, p.id))}>
            Valider ce visuel (conforme à la bouteille)
          </button>
        </div>
      ))}
      {cutout?.cutout && (
        <div className="visual-review">
          <figure>
            <img src={cutout.url} alt="Détourage automatique à valider" />
            <figcaption>Détouré sur cet appareil, masqué aux invités</figcaption>
          </figure>
          <button className="btn" type="button" disabled={busy} onClick={() => void run(() => api.approveCutout(b.id, cutout.cutout?.source ?? ''))}>
            Utiliser ce détourage
          </button>
          <button className="btn" type="button" disabled={busy} onClick={() => void run(() => api.refuseCutout(b.id, cutout.cutout?.source ?? ''))}>
            Refuser
          </button>
        </div>
      )}
      {cutting && (
        <p className="muted small" role="status">
          {cutting}
        </p>
      )}
      {framing && original && reframable && (
        <FramingEditor
          src={original.url}
          initial={b.photos.find((p) => p.kind === 'harmonized' && p.framing)?.framing ?? null}
          busy={busy}
          onCancel={() => setFraming(false)}
          onApply={async (f: Framing) => {
            if (await run(() => api.reframePhoto(b.id, f))) setFraming(false);
          }}
        />
      )}
      <div className="link-actions">
        <label className="btn">
          {original ? 'Remplacer la photo' : 'Ajouter une photo'}
          <input
            className="sr-only"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            disabled={busy}
            onChange={(e) => {
              const file = e.target.files?.[0];
              e.target.value = '';
              if (file) void run(() => uploadPhoto(b.id, file));
            }}
          />
        </label>
        {reframable && !framing && (
          <button className="btn" type="button" disabled={busy} onClick={() => setFraming(true)}>
            Corriger le cadrage
          </button>
        )}
        {original?.width && (
          <button className="btn" type="button" disabled={busy || cutting !== null && cutting.startsWith('Détourage en cours')} onClick={() => void detour()}>
            Détourer automatiquement
          </button>
        )}
        {original && (
          <button
            className="btn"
            type="button"
            disabled={busy}
            onClick={() => window.confirm('Retirer la photo de cette référence ?') && void run(() => api.removePhoto(b.id))}
          >
            Retirer la photo
          </button>
        )}
      </div>
    </section>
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
