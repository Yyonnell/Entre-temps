import { useEffect, useId, useRef, useState, type FormEvent, type TouchEvent } from 'react';
import { AromaScales } from '../shared/AromaScales';
import { RATING_LABELS, todayInZurich, type TastingInput } from './notebook';
import type { PublicBottle, RefItem } from './types';
import { unfinished } from './unfinished';

const still = (e: TouchEvent) => e.stopPropagation();

/**
 * « Ma dégustation », sur une page par-dessus la fiche ou le carnet : date, appréciation (5 niveaux), arômes, intensités,
 * commentaire ; seule la date est obligatoire. Le retour garde la saisie en cours, « Annuler » l'oublie.
 */
export function TastingForm({
  bottle,
  name,
  back,
  draftKey,
  initial,
  families,
  axes,
  notice,
  submitLabel,
  busy,
  onSubmit,
  onCancel,
}: {
  /** Bouteille évaluée ; sans fiche à la carte, seul son nom est connu. */
  bottle: PublicBottle | undefined;
  name: string;
  /** Où mène le retour : « Fiche bouteille » ou « Mes dégustations ». */
  back: string;
  /** Repère de la saisie en cours : retrouvée si l'invité quitte puis revient ; oubliée par « Annuler » ou après l'enregistrement. */
  draftKey: string;
  initial?: Partial<TastingInput>;
  families: RefItem[];
  axes: RefItem[];
  /** Qui verra cette évaluation, dit avant de l'enregistrer. */
  notice: string;
  submitLabel: string;
  busy: boolean;
  onSubmit: (input: TastingInput) => void;
  onCancel: () => void;
}) {
  const id = useId();
  const [start] = useState<TastingInput>(() => ({
    tasted_on: initial?.tasted_on ?? todayInZurich(),
    rating: initial?.rating ?? null,
    comment: initial?.comment ?? '',
    flavors: initial?.flavors ?? [],
    perceptions: initial?.perceptions ?? {},
  }));
  const [input, setInput] = useState<TastingInput>(() => unfinished.get<TastingInput>(draftKey) ?? start);
  const { tasted_on: date, rating, comment, flavors, perceptions } = input;
  const patch = (p: Partial<TastingInput>) => setInput((i) => ({ ...i, ...p }));
  useEffect(() => unfinished.track(draftKey, input, start), [draftKey, input, start]);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    onSubmit(input);
  };

  const panel = useRef<HTMLDivElement>(null);
  const leave = useRef(onCancel);
  useEffect(() => {
    leave.current = onCancel;
  }, [onCancel]);
  useEffect(() => {
    panel.current?.focus({ preventScroll: true });
    // Échap ne ferme que cette page ; les flèches n'y changent pas la fiche qui est derrière.
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') leave.current();
      if (e.key === 'Escape' || e.key.startsWith('Arrow')) e.stopImmediatePropagation();
    };
    window.addEventListener('keydown', onKey, true);
    return () => window.removeEventListener('keydown', onKey, true);
  }, []);
  const about = bottle ? [bottle.category, bottle.country].filter(Boolean).join(' · ') : '';

  return (
    <div className="tasting-page" role="dialog" aria-modal="true" aria-labelledby={`${id}-titre`} tabIndex={-1} ref={panel} onTouchStart={still} onTouchEnd={still}>
      <form className="tasting-form" onSubmit={submit}>
        <button type="button" className="link back-link" onClick={onCancel}>
          ‹ {back}
        </button>
        <h2 id={`${id}-titre`} className="card-title">
          Ma <span>dégustation</span>
        </h2>
        <div className="tasting-bottle">
          {bottle?.photo.thumb ? <img src={bottle.photo.thumb} alt="" /> : <span aria-hidden="true">◈</span>}
          <div>
            <strong>{name}</strong>
            {about && <span className="muted small">{about}</span>}
          </div>
        </div>
        <div className="field">
          <label htmlFor={`${id}-date`}>Date de la dégustation</label>
          <input id={`${id}-date`} type="date" required max={todayInZurich()} min="2000-01-01" value={date} onChange={(e) => patch({ tasted_on: e.target.value })} />
        </div>
        <fieldset className="tasting-rating">
          <legend>
            Ton appréciation <span className="muted">Facultatif</span>
          </legend>
          {Object.entries(RATING_LABELS).map(([value, label]) => (
            <label key={value} className={rating === Number(value) ? 'on' : undefined}>
              <input type="radio" name={`${id}-rating`} value={value} checked={rating === Number(value)} onChange={() => patch({ rating: Number(value) })} />
              {label}
              <span className="dots" aria-hidden="true">
                {'●'.repeat(Number(value)) + '○'.repeat(5 - Number(value))}
              </span>
            </label>
          ))}
          <button type="button" className="link" disabled={rating === null} onClick={() => patch({ rating: null })}>
            Sans appréciation
          </button>
        </fieldset>
        {families.length > 0 && (
          <fieldset className="tasting-flavors">
            <legend>
              Arômes ressentis <span className="muted">Facultatif</span>
            </legend>
            {families.map((f) => (
              <label key={f.key} className={flavors.includes(f.key) ? 'on' : undefined}>
                <input
                  type="checkbox"
                  checked={flavors.includes(f.key)}
                  onChange={(e) => patch({ flavors: e.target.checked ? [...flavors, f.key] : flavors.filter((k) => k !== f.key) })}
                />
                {f.label}
              </label>
            ))}
          </fieldset>
        )}
        <AromaScales axes={axes} value={perceptions} onChange={(p) => patch({ perceptions: p })} />
        <div className="field">
          <label htmlFor={`${id}-comment`}>
            Commentaire <span className="muted">(facultatif)</span>
          </label>
          <textarea id={`${id}-comment`} rows={3} maxLength={2000} value={comment} onChange={(e) => patch({ comment: e.target.value })} />
        </div>
        <p className="muted small" data-testid="visibilite-avis">
          {notice}
        </p>
        <div className="tasting-buttons">
          <button className="btn btn-primary" type="submit" disabled={busy}>
            {submitLabel}
          </button>
          <button className="btn" type="button" onClick={() => (unfinished.forget(draftKey), onCancel())} disabled={busy}>
            Annuler
          </button>
        </div>
      </form>
    </div>
  );
}
