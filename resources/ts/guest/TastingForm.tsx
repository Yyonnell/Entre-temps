import { useEffect, useId, useState, type FormEvent } from 'react';
import { AromaScales } from '../shared/AromaScales';
import { RATING_LABELS, todayInZurich, type TastingInput } from './notebook';
import type { RefItem } from './types';
import { unfinished } from './unfinished';

/** Saisie d'une dégustation : date, appréciation facultative (5 niveaux), saveurs ressenties, commentaire. */
export function TastingForm({
  draftKey,
  initial,
  families,
  axes,
  sharing = false,
  submitLabel,
  busy,
  onSubmit,
  onCancel,
}: {
  /** Repère de la saisie en cours : retrouvée si l'invité quitte puis revient ; oubliée par « Annuler » ou après l'enregistrement. */
  draftKey: string;
  initial?: Partial<TastingInput>;
  families: RefItem[];
  axes: RefItem[];
  /** Dégustation du carnet : l'invité peut la montrer ou non à ses hôtes. */
  sharing?: boolean;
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
    ...(sharing ? { private: initial?.private ?? false } : {}),
  }));
  const [input, setInput] = useState<TastingInput>(() => unfinished.get<TastingInput>(draftKey) ?? start);
  const { tasted_on: date, rating, comment, flavors, perceptions } = input;
  const patch = (p: Partial<TastingInput>) => setInput((i) => ({ ...i, ...p }));
  useEffect(() => unfinished.track(draftKey, input, start), [draftKey, input, start]);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    onSubmit(input);
  };

  return (
    <form className="tasting-form" onSubmit={submit}>
      <div className="field">
        <label htmlFor={`${id}-date`}>Date de la dégustation</label>
        <input id={`${id}-date`} type="date" required max={todayInZurich()} min="2000-01-01" value={date} onChange={(e) => patch({ tasted_on: e.target.value })} />
      </div>
      <fieldset className="tasting-rating">
        <legend>Ton appréciation (facultative)</legend>
        {Object.entries(RATING_LABELS).map(([value, label]) => (
          <label key={value} className={rating === Number(value) ? 'on' : undefined}>
            <input type="radio" name={`${id}-rating`} value={value} checked={rating === Number(value)} onChange={() => patch({ rating: Number(value) })} />
            <span aria-hidden="true">{'●'.repeat(Number(value))}</span> {label}
          </label>
        ))}
        {rating !== null && (
          <button type="button" className="link" onClick={() => patch({ rating: null })}>
            Sans appréciation
          </button>
        )}
      </fieldset>
      {families.length > 0 && (
        <fieldset className="tasting-flavors">
          <legend>Saveurs ressenties (facultatif)</legend>
          {families.map((f) => (
            <label key={f.key}>
              <input
                type="checkbox"
                checked={flavors.includes(f.key)}
                onChange={(e) => patch({ flavors: e.target.checked ? [...flavors, f.key] : flavors.filter((k) => k !== f.key) })}
              />{' '}
              {f.label}
            </label>
          ))}
        </fieldset>
      )}
      <AromaScales axes={axes} value={perceptions} onChange={(p) => patch({ perceptions: p })} />
      <div className="field">
        <label htmlFor={`${id}-comment`}>Commentaire (facultatif)</label>
        <textarea id={`${id}-comment`} rows={3} maxLength={2000} value={comment} onChange={(e) => patch({ comment: e.target.value })} />
      </div>
      {sharing && (
        <label className="tasting-share">
          <input type="checkbox" checked={!input.private} onChange={(e) => patch({ private: !e.target.checked })} />
          <span>Montrer à mes hôtes</span>
        </label>
      )}
      <div className="tasting-buttons">
        <button className="btn btn-primary" type="submit" disabled={busy}>
          {submitLabel}
        </button>
        <button className="btn" type="button" onClick={() => (unfinished.forget(draftKey), onCancel())} disabled={busy}>
          Annuler
        </button>
      </div>
    </form>
  );
}
