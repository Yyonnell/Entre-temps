import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { AromaScales, type Perceptions } from '../../shared/AromaScales';
import { api, explain, type AdminBottle, type Rating, type SignalCatalogue } from './api';
import { useRatingDraft } from './ratingDraft';
import { CardThumb } from '../ListTools';
import { todayInZurich } from '../../shared/today';

/**
 * Évaluation rapide (mandat du 27.12, lot 7b) : panneau dédié, adapté au smartphone, ouvert depuis
 * « Mes dégustations », la liste de la collection ou le bouton « Évaluer » de la fiche.
 * Plaisir global sur 100 ; appréciations positives et négatives facultatives ; qualité-prix sur 10
 * facultative ; intention de racheter ; impressions libres ; date ; huit intensités visibles d'emblée (décision 0099). Le détail sur 20 n'est plus demandé :
 * il reste disponible, replié, et une évaluation historique qui l'utilise est modifiée sans perte.
 */
const DETAIL: [string, string][] = [
  ['nose', 'Nez'],
  ['palate', 'Bouche'],
  ['finish', 'Finale'],
  ['balance', 'Équilibre'],
  ['pleasure', 'Plaisir'],
];
const INTENTS: [string, string][] = [
  ['yes', 'Oui'],
  ['maybe', 'Peut-être'],
  ['no', 'Non'],
];

interface Props {
  bottle: { id: string; name: string; repurchaseIntent?: string | null; thumb?: string | null; detail?: string };
  signals: SignalCatalogue;
  axes: { key: string; label: string }[];
  /** Évaluation existante à modifier ; sinon nouvelle évaluation. */
  rating?: Rating | null;
  onSaved: (b: AdminBottle) => void;
  onClose: () => void;
}

function Chips({ legend, options, value, onChange, tone }: { legend: string; options: { key: string; label: string }[]; value: string[]; onChange: (v: string[]) => void; tone: 'plus' | 'minus' }) {
  return (
    <fieldset className="chips-field">
      <legend>{legend}</legend>
      <div className={`chips chips-${tone}`}>
        {options.map((o) => {
          const on = value.includes(o.key);
          return (
            <button key={o.key} type="button" className="chip" aria-pressed={on} onClick={() => onChange(on ? value.filter((k) => k !== o.key) : [...value, o.key])}>
              {o.label}
            </button>
          );
        })}
      </div>
    </fieldset>
  );
}

export function RatingPanel({ bottle, signals, axes, rating, onSaved, onClose }: Props) {
  const [ratedOn, setRatedOn] = useState(rating?.ratedOn ?? todayInZurich());
  const [score, setScore] = useState(rating?.score100 != null && !rating.detail20 ? String(rating.score100) : '');
  const [liked, setLiked] = useState<string[]>(rating?.likedSignals ?? []);
  const [disliked, setDisliked] = useState<string[]>(rating?.dislikedSignals ?? []);
  const [perceptions, setPerceptions] = useState<Perceptions>(rating?.perceptions ?? {});
  const [vfm, setVfm] = useState(rating?.valueForMoney10 != null ? String(rating.valueForMoney10) : '');
  // Intention inconnue ici (ouverture depuis une liste) : envoyée seulement si Lionel la choisit.
  const [intent, setIntent] = useState<string | null>(bottle.repurchaseIntent ?? null);
  const [intentTouched, setIntentTouched] = useState(false);
  const [comment, setComment] = useState(rating?.comment ?? '');
  const [detailed, setDetailed] = useState(!!rating?.detail20);
  const [detail, setDetail] = useState<Record<string, string>>(() =>
    Object.fromEntries(Object.entries(rating?.detail20 ?? {}).map(([k, v]) => [k, String(v)])),
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const first = useRef<HTMLInputElement>(null);
  const sum = DETAIL.reduce((s, [k]) => s + (Number(detail[k]) || 0), 0);

  // Focus initial dans le panneau, y compris en modification détaillée (pas de note globale saisie à la main).
  useEffect(() => (first.current ?? panel.current?.querySelector<HTMLElement>('input, button'))?.focus(), []);

  const draft = useRatingDraft(
    bottle.id,
    rating?.id,
    { rated_on: ratedOn, score, value_for_money: vfm, liked, disliked, perceptions, intent, intent_touched: intentTouched, comment, detailed, detail },
    (v) => {
      setRatedOn(v.rated_on ?? '');
      setScore(v.score ?? '');
      setVfm(v.value_for_money ?? '');
      setLiked(v.liked);
      setDisliked(v.disliked);
      setPerceptions(v.perceptions);
      // Intention choisie dans la saisie reprise ; sinon celle de la fiche, peut-être changée depuis.
      if (v.intent_touched) setIntent(v.intent);
      setIntentTouched(v.intent_touched);
      setComment(v.comment ?? '');
      setDetailed(v.detailed);
      setDetail(v.detail);
    },
  );

  const submit = async () => {
    setBusy(true);
    setError(null);
    try {
      await draft.settle();
      const r = await api.rating(
        bottle.id,
        {
          rated_on: ratedOn,
          score_100: detailed || score === '' ? null : Number(score),
          detail_20: detailed ? Object.fromEntries(DETAIL.map(([k]) => [k, Number(detail[k] || 0)])) : null,
          value_for_money_10: vfm === '' ? null : Number(vfm),
          liked_signals: liked,
          disliked_signals: disliked,
          perceptions,
          ...(intentTouched ? { repurchase_intent: intent } : {}),
          comment: comment.trim() || null,
        },
        rating?.id,
      );
      onSaved(r.bottle);
    } catch (e) {
      setError(explain(e));
      draft.reopen();
    } finally {
      setBusy(false);
    }
  };

  // Fermer attend que la saisie soit gardée ; en cas d'échec le panneau reste, et un second geste ferme quand même.
  const [leaving, setLeaving] = useState<'wait' | 'failed' | null>(null);
  const [notDiscarded, setNotDiscarded] = useState(false);
  const close = async () => {
    if (leaving === 'wait' || (leaving === 'failed' && !draft.kept)) return onClose();
    setNotDiscarded(false);
    setLeaving('wait');
    if (await draft.leave()) onClose();
    else setLeaving('failed');
  };
  const cancel = async () => {
    setLeaving(null);
    setNotDiscarded(false);
    setBusy(true);
    if (await draft.discard()) return onClose();
    setBusy(false);
    setNotDiscarded(true);
  };

  // Le clavier reste dans le panneau (revue ChatGPT de la PR 62) : aucune touche n'atteint la fiche derrière
  // (flèches, Échap), Échap ferme seulement le panneau, et Tab circule entre ses éléments.
  const panel = useRef<HTMLFormElement>(null);
  const onKey = (e: KeyboardEvent) => {
    e.stopPropagation();
    if (e.key === 'Escape') {
      e.preventDefault();
      void close();
      return;
    }
    if (e.key !== 'Tab' || !panel.current) return;
    const items = Array.from(panel.current.querySelectorAll<HTMLElement>('button, input, textarea, select, summary, [tabindex]:not([tabindex="-1"])')).filter(
      (el) => !el.hasAttribute('disabled') && el.offsetParent !== null,
    );
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  };

  return (
    <div className="editor-backdrop rating-backdrop" role="dialog" aria-modal="true" aria-labelledby="evaluer-titre" onKeyDown={onKey} data-testid="evaluation-rapide">
      <form
        ref={panel}
        className="editor rating-panel"
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        <div className="editor-head">
          <h2 id="evaluer-titre" className="card-title">
            {rating ? 'Modifier mon' : 'Mon'} <span>évaluation</span>
          </h2>
          <button className="round" type="button" aria-label="Fermer" onClick={() => void close()}>
            ×
          </button>
        </div>
        <div className="rating-identity">
          <CardThumb src={bottle.thumb} />
          <p>
            <strong className="rating-bottle">{bottle.name}</strong>
            {bottle.detail && <span className="muted small">{bottle.detail}</span>}
          </p>
        </div>
        {draft.resumed && (
          <p className="notice rating-resumed" role="status">
            <span>Saisie du {new Date(draft.resumed).toLocaleDateString('fr-CH', { timeZone: 'Europe/Zurich' })} reprise, pas encore enregistrée.</span>
            <button className="btn-link" type="button" onClick={draft.restart}>
              Recommencer
            </button>
          </p>
        )}
        {error && (
          <p className="error" role="alert">
            {error}
          </p>
        )}
        <div className="rating-main">
          {!detailed && (
            <label className="field rating-score">
              <span>Plaisir global sur 100</span>
              <input ref={first} type="number" inputMode="numeric" min={0} max={100} required value={score} onChange={(e) => setScore(e.target.value)} />
            </label>
          )}
          <label className="field">
            <span>Date</span>
            <input type="date" required max={todayInZurich()} value={ratedOn} onChange={(e) => setRatedOn(e.target.value)} />
          </label>
        </div>
        <AromaScales axes={axes} value={perceptions} onChange={setPerceptions} always />
        <Chips legend="J’ai apprécié (facultatif)" options={signals.positive} value={liked} onChange={setLiked} tone="plus" />
        <Chips legend="J’ai moins aimé (facultatif)" options={signals.negative} value={disliked} onChange={setDisliked} tone="minus" />
        <div className="rating-stack">
          <label className="field">
            <span>Qualité-prix sur 10 (facultatif)</span>
            <input type="number" inputMode="numeric" min={0} max={10} value={vfm} onChange={(e) => setVfm(e.target.value)} />
          </label>
          <fieldset className="chips-field">
            <legend>Racheter ?</legend>
            <div className="chips">
              {INTENTS.map(([k, l]) => (
                <button key={k} type="button" className="chip" aria-pressed={intent === k} onClick={() => (setIntent(intent === k ? null : k), setIntentTouched(true))}>
                  {l}
                </button>
              ))}
            </div>
          </fieldset>
        </div>
        <label className="field">
          <span>Impressions (facultatif)</span>
          <textarea rows={3} maxLength={2000} value={comment} onChange={(e) => setComment(e.target.value)} />
        </label>
        <details className="rating-detail" open={detailed} onToggle={(e) => setDetailed((e.target as HTMLDetailsElement).open)}>
          <summary>
            <span>
              Notation détaillée sur 20
              <span className="muted small">Facultatif : nez, bouche, finale, équilibre, plaisir</span>
            </span>
          </summary>
          {detailed && (
            <div className="form-grid">
              {DETAIL.map(([k, l]) => (
                <label className="field rating-part" key={k}>
                  <span>{l} /20</span>
                  <input type="number" min={0} max={20} step={0.5} required value={detail[k] ?? ''} onChange={(e) => setDetail({ ...detail, [k]: e.target.value })} />
                  <span className="rating-bar" aria-hidden="true">
                    <span style={{ width: `${Math.min(100, Math.max(0, (Number(detail[k]) || 0) * 5))}%` }} />
                  </span>
                </label>
              ))}
              <p className="rating-total amber-card">
                <span>
                  Total calculé <span className="muted small">(remplace le plaisir global)</span>
                </span>
                <strong>{sum}/100</strong>
              </p>
            </div>
          )}
        </details>
        <div className="rating-actions">
          <button className="btn btn-primary" type="submit" disabled={busy}>
            Enregistrer
          </button>
          <button className="btn" type="button" disabled={busy} onClick={() => void cancel()}>
            Annuler
          </button>
        </div>
        {leaving === 'failed' && !draft.kept && (
          <p className="warning small" role="alert">
            Votre saisie n’a pas pu être gardée. Réessayez en modifiant un champ ou enregistrez ; fermer de nouveau quitte sans garantie de la retrouver.
          </p>
        )}
        {notDiscarded && (
          <p className="warning small" role="alert">
            L’abandon n’a pas pu être confirmé (connexion ?). Réessayez « Annuler », ou fermez : la saisie restera à reprendre.
          </p>
        )}
        <p className="muted small rating-kept">
          {leaving === 'wait' && 'Votre saisie est en cours d’enregistrement… '}
          {draft.kept && !draft.failed && 'Saisie gardée : vous pouvez fermer et la reprendre plus tard. Rien n’est publié avant « Enregistrer ».'}
          {draft.failed && 'Saisie non gardée pour l’instant (connexion ?) : elle reste à l’écran tant que ce panneau est ouvert.'}
        </p>
      </form>
    </div>
  );
}
