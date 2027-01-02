import { useState } from 'react';
import { api, uploadCutout, type AdminBottle, type Framing } from './api';
import { FramingEditor } from './FramingEditor';

/**
 * Photo déjà enregistrée, dans « Modifier » (mandat du 28.12, auparavant dans la fiche consultée) : validation
 * des visuels, détourage, cadrage, retrait. Ces gestes agissent tout de suite, sans attendre « Enregistrer » ;
 * l'original privé n'est jamais modifié. Le remplacement se choisit au-dessus et part avec l'enregistrement.
 */
export function PhotoTools({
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
  // Pendant un remplacement, deux photos de source coexistent : celle qui est affichée compte d'abord.
  const references = b.photos.filter((p) => p.kind === 'reference');
  const reference = references.find((p) => p.id === publishable?.from) ?? references.at(-1);
  const back = b.photos.find((p) => p.kind === 'back_label');
  const borrowed = reference !== undefined && publishable?.primary === true && publishable.from === reference.id;
  const [cutting, setCutting] = useState<string | null>(null);
  const [framing, setFraming] = useState(false);
  // Seule la photo publiable issue de l'original se recadre ; un visuel détouré ou importé suit la bouteille.
  const reframable = original?.width && publishable?.processing === 'none';
  const [doubt, setDoubt] = useState<string | null>(null);
  const detour = async () => {
    if (!original?.width || !original.height) return;
    setCutting('Détourage en cours sur cet appareil (la première fois, le modèle de 44 Mo est téléchargé)…');
    const ok = await run(async () => {
      const { computeMask, CUTOUT_MODEL } = await import('../detourage/cutout');
      const { mask, sha256, doubt } = await computeMask(original.url, original.width ?? 0, original.height ?? 0);
      setDoubt(doubt);
      return uploadCutout(b.id, mask, original.id, sha256, CUTOUT_MODEL);
    });
    setCutting(ok ? null : 'Le détourage n’a pas abouti : essayez une photo sur un fond plus uni, ou depuis un ordinateur.');
  };
  return (
    <div className="photo-tools" data-testid="photo-outils">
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
            {back && (
              <a href={back.url} target="_blank" rel="noopener">
                Ouvrir la contre-étiquette privée
              </a>
            )}
          </figure>
        )}
      </div>
      {borrowed && (
        <p className="small" data-testid="photo-empruntee">
          Photo publiée par{' '}
          {reference.source?.page ? (
            <a href={reference.source.page} target="_blank" rel="noreferrer noopener">
              {reference.source.site}
            </a>
          ) : (
            'une source citée'
          )}
          . La vôtre est gardée, en privé.{' '}
          <button className="btn-link" type="button" disabled={busy} onClick={() => void run(() => api.restoreOwnPhoto(b.id))}>
            Revenir à ma photo
          </button>
        </p>
      )}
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
          {doubt && (
            <p className="small" role="status">
              À comparer avec l’original : {doubt}.
            </p>
          )}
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
      <p className="muted small">Ces actions s’appliquent tout de suite, sans attendre « Enregistrer ».</p>
    </div>
  );
}
