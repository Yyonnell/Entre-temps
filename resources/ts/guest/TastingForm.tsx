import { useId, useState, type FormEvent } from 'react';
import { RATING_LABELS, todayInZurich, type TastingInput } from './notebook';
import type { RefItem } from './types';

/** Saisie d'une dégustation : date, appréciation facultative (5 niveaux), saveurs ressenties, commentaire. */
export function TastingForm({
  initial,
  families,
  submitLabel,
  busy,
  onSubmit,
  onCancel,
}: {
  initial?: Partial<TastingInput>;
  families: RefItem[];
  submitLabel: string;
  busy: boolean;
  onSubmit: (input: TastingInput) => void;
  onCancel: () => void;
}) {
  const id = useId();
  const [date, setDate] = useState(initial?.tasted_on ?? todayInZurich());
  const [rating, setRating] = useState<number | null>(initial?.rating ?? null);
  const [flavors, setFlavors] = useState<string[]>(initial?.flavors ?? []);
  const [comment, setComment] = useState(initial?.comment ?? '');

  const submit = (e: FormEvent) => {
    e.preventDefault();
    onSubmit({ tasted_on: date, rating, comment, flavors });
  };

  return (
    <form className="tasting-form" onSubmit={submit}>
      <div className="field">
        <label htmlFor={`${id}-date`}>Date de la dégustation</label>
        <input id={`${id}-date`} type="date" required max={todayInZurich()} min="2000-01-01" value={date} onChange={(e) => setDate(e.target.value)} />
      </div>
      <fieldset className="tasting-rating">
        <legend>Votre appréciation (facultative)</legend>
        {Object.entries(RATING_LABELS).map(([value, label]) => (
          <label key={value} className={rating === Number(value) ? 'on' : undefined}>
            <input type="radio" name={`${id}-rating`} value={value} checked={rating === Number(value)} onChange={() => setRating(Number(value))} />
            <span aria-hidden="true">{'●'.repeat(Number(value))}</span> {label}
          </label>
        ))}
        {rating !== null && (
          <button type="button" className="link" onClick={() => setRating(null)}>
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
                onChange={(e) => setFlavors((list) => (e.target.checked ? [...list, f.key] : list.filter((k) => k !== f.key)))}
              />{' '}
              {f.label}
            </label>
          ))}
        </fieldset>
      )}
      <div className="field">
        <label htmlFor={`${id}-comment`}>Commentaire (facultatif)</label>
        <textarea id={`${id}-comment`} rows={3} maxLength={2000} value={comment} onChange={(e) => setComment(e.target.value)} />
      </div>
      <div className="tasting-buttons">
        <button className="btn btn-primary" type="submit" disabled={busy}>
          {submitLabel}
        </button>
        <button className="btn" type="button" onClick={onCancel} disabled={busy}>
          Annuler
        </button>
      </div>
    </form>
  );
}
