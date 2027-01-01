import type { ReactNode } from 'react';
import { perceptionText } from '../shared/AromaScales';
import { isPending, opinionLabel, type Tasting } from './notebook';
import { formatDate, STATE_LABEL, type NotebookOps } from './notebookOps';
import { visibility } from './reviews';
import { TastingForm } from './TastingForm';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

export const draftKey = (id: string) => `carnet:${id}`;

export function Thumb({ bottle }: { bottle: PublicBottle | undefined }) {
  return bottle?.photo.thumb ? <img src={bottle.photo.thumb} alt="" loading="lazy" className="carnet-thumb" /> : <span className="carnet-thumb empty" aria-hidden="true" />;
}

/** Une dégustation du carnet : état réel, avis, puis évaluer, modifier ou supprimer. */
export function TastingCard({
  tasting: t,
  live,
  within = null,
  families,
  axes,
  ops,
  run,
  busy,
  editing,
  onEdit,
  onOpen,
  onHistory,
  historyCount = 0,
  back,
  older,
  footer,
}: {
  tasting: Tasting;
  /** Fiche à la carte ; sans elle, seul le nom gardé est montré. */
  live: PublicBottle | undefined;
  /** Déjà placée sous sa soirée, ou sous sa bouteille : ce repère n'est pas répété. */
  within?: 'event' | 'bottle' | null;
  families: Map<string, string>;
  axes: RefItem[];
  ops: NotebookOps;
  run: (action: () => Promise<string>) => Promise<void>;
  busy: boolean;
  editing: boolean;
  onEdit: (id: string | null) => void;
  onOpen?: (id: string) => void;
  onHistory?: () => void;
  historyCount?: number;
  /** Où mène le retour du formulaire. */
  back: string;
  /** Bouteille retirée de la carte : sa synthèse, sans fiche à ouvrir. */
  older?: ReactNode;
  footer?: ReactNode;
}) {
  const about = live ? [live.category, live.country].filter(Boolean).join(' · ') : '';
  return (
    <li className="carnet-item" data-testid="carnet-tasting">
      <div className="carnet-item-head">
        {within !== 'bottle' && <Thumb bottle={live} />}
        <div>
          {within === 'bottle' ? (
            <strong className="carnet-when">{formatDate(t.tastedOn)}</strong>
          ) : live && onOpen ? (
            <button type="button" className="link carnet-name" onClick={() => onOpen(live.id)}>
              {t.bottle.name}
            </button>
          ) : (
            <span className="carnet-name">{t.bottle.name}</span>
          )}
          {within !== 'bottle' && t.bottle.state !== 'available' && <span className="badge">{STATE_LABEL[t.bottle.state]}</span>}
          {within !== 'bottle' && about && <p className="muted small">{about}</p>}
          <p className={isPending(t) ? 'carnet-rating carnet-waiting' : 'carnet-rating'}>{opinionLabel(t)}</p>
          {t.rating !== null && within === 'bottle' && <span className="carnet-score">{t.rating} / 5</span>}
          {within !== 'event' && <p className="muted small">{t.event ? `Organisée · ${t.event}` : 'Individuelle'}</p>}
        </div>
      </div>
      {t.flavors.length > 0 && <p className="muted">{t.flavors.map((k) => families.get(k) ?? k).join(' · ')}</p>}
      {perceptionText(t.perceptions, axes) && <p className="muted">Perçu : {perceptionText(t.perceptions, axes)}</p>}
      {t.comment && <p className="carnet-comment">{t.comment}</p>}
      {t.reviewedOn && t.reviewedOn > t.tastedOn && <p className="muted small">Avis donné le {formatDate(t.reviewedOn)}</p>}
      {t.sharedAnonymously && <p className="muted">Avis envoyé anonymement : tes hôtes ne savent pas qu’il vient de toi.</p>}
      {t.isPrivate && !t.sharedAnonymously && !isPending(t) && <p className="muted">Privé : tes hôtes ne le voient pas.</p>}
      {footer}
      {older}
      {editing && (
        <TastingForm
          bottle={live}
          name={t.bottle.name}
          back={back}
          draftKey={draftKey(t.id)}
          initial={{ tasted_on: t.tastedOn, rating: t.rating, comment: t.comment ?? '', flavors: t.flavors, perceptions: t.perceptions }}
          families={[...families].map(([key, label]) => ({ key, label }))}
          axes={axes}
          notice={visibility(t, t.device !== undefined)}
          submitLabel="Enregistrer"
          busy={busy}
          onCancel={() => onEdit(null)}
          onSubmit={(input) =>
            void run(async () => {
              await ops.update(t.id, input);
              unfinished.forget(draftKey(t.id));
              onEdit(null);
              return 'Dégustation mise à jour.';
            })
          }
        />
      )}
        <div className="carnet-item-actions">
          <button className="btn" type="button" disabled={busy} onClick={() => onEdit(t.id)}>
            {t.rating ? 'Modifier' : t.planned ? 'Je l’ai goûté' : isPending(t) ? 'Évaluer' : 'Compléter mon avis'}
          </button>
          {onHistory && historyCount > 0 && (
            <button className="btn" type="button" onClick={onHistory}>
              Mes évaluations ({historyCount})
            </button>
          )}
          <button
            className="link danger-link"
            type="button"
            disabled={busy}
            onClick={() => {
              if (!window.confirm(`Supprimer cette dégustation de ${t.bottle.name} ?`)) return;
              void run(async () => {
                await ops.remove(t.id);
                unfinished.forget(draftKey(t.id));
                return 'Dégustation supprimée.';
              });
            }}
          >
            Supprimer
          </button>
        </div>
    </li>
  );
}
