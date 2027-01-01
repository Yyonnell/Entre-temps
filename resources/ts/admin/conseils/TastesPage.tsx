import { useEffect, useState } from 'react';
import { AROMA_ICONS } from '../../guest/aromas';
import { httpMessage, requestJson } from '../../shared/http';
import { type CategoryProfile, type Profile, ProfileView, keyOf, titleOf } from './ProfileView';
import { type Insight, Signature, TasteFrames } from '../../shared/TasteAnalysis';
import { CharlesPanel } from './CharlesPanel';
import { TasteGauges } from '../../shared/TasteGauges';

interface Feedback {
  scope: string;
  conclusion: string;
  statement: string;
  verdict: 'right' | 'wrong';
  comment: string | null;
}
interface State {
  profile: Profile;
  by_category: CategoryProfile[];
  subcategory_min: number;
  thresholds: { liked_min: number; disliked_max: number };
  feedback: Feedback[];
  axes: { key: string; label: string }[];
}
interface Conclusion {
  key: string;
  side: 'liked' | 'disliked';
  statement: string;
  family?: string;
}

/**
 * Conclusions lisibles du profil : seules les tendances établies, jamais une bouteille isolée. La clé porte le sens
 * (apprécié / moins apprécié) : un retour ne s'applique qu'à la conclusion réellement jugée, pas à son inverse.
 */
export function conclusionsOf(p: Profile): Conclusion[] {
  const out: Conclusion[] = [];
  for (const a of p.axes) {
    // Un réglage de l'hôte remplace la conclusion tirée de ses avis (décision 0098).
    if (a.correction != null) {
      if (typeof a.correction === 'number' && a.correction >= 4) out.push({ key: `axe:${a.key}:liked`, side: 'liked', statement: `${a.label} présent` });
      if (typeof a.correction === 'number' && a.correction <= 2) out.push({ key: `axe:${a.key}:disliked`, side: 'disliked', statement: `${a.label} marqué` });
      continue;
    }
    if (a.trend === 'plutôt marqué') out.push({ key: `axe:${a.key}:liked`, side: 'liked', statement: `${a.label} présent` });
    if (a.trend === 'plutôt discret') out.push({ key: `axe:${a.key}:disliked`, side: 'disliked', statement: `${a.label} marqué` });
  }
  for (const f of p.families) {
    if (f.tendency === 'appréciée') out.push({ key: `famille:${f.key}:liked`, side: 'liked', statement: `Famille ${f.label.toLowerCase()}`, family: f.key });
    if (f.tendency === 'moins appréciée') out.push({ key: `famille:${f.key}:disliked`, side: 'disliked', statement: `Famille ${f.label.toLowerCase()}`, family: f.key });
  }
  for (const s of p.signals ?? []) if (s.trend) out.push({ key: `signal:${s.key}:${s.side}`, side: s.side, statement: s.label });
  return out;
}

/** Une phrase tirée des seules conclusions établies et non corrigées ; sans elles, aucune. */
export function synthesis(list: Conclusion[]): string | null {
  const and = (w: string[]) => (w.length < 2 ? w.join('') : `${w.slice(0, -1).join(', ')} et ${w.at(-1)}`);
  const names = (side: Conclusion['side']) => {
    const own = list.filter((c) => c.side === side);
    const lower = (c: Conclusion) => c.statement.replace(/^Famille /, '').toLowerCase();
    const families = own.filter((c) => c.family).slice(0, 3).map(lower);
    return [...(families.length > 0 ? [`les arômes ${and(families)}`] : []), ...own.filter((c) => !c.family).slice(0, 2).map((c) => `« ${lower(c)} »`)];
  };
  const [liked, disliked] = [names('liked'), names('disliked')];
  if (liked.length === 0) return disliked.length === 0 ? null : `Aucune préférence nette encore, mais une réserve pour ${disliked.join(' et ')}.`;
  return `Vos préférences vont vers ${liked.join(', ainsi que ')}.${disliked.length > 0 ? ` Avec une réserve pour ${disliked.join(' et ')}.` : ''}`;
}

const scopeOf = (p: Profile) => keyOf(p).replace(/\/$/, '');

/**
 * Mon sommelier › Mes goûts (mandat ergonomie du 27.12) : synthèse lisible (apprécié / moins apprécié) du profil
 * global ou d'une catégorie, jauges ajustables sur place, retour « juste » ou « à corriger » sur les familles et impressions, pour
 * l'hôte connecté seulement ; détail en second plan.
 * Les retours ne modifient aucune évaluation ; le futur moteur les lira avec prudence.
 */
export function TastesPage() {
  const [state, setState] = useState<State | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [feedback, setFeedback] = useState<Feedback[]>([]);
  const [editing, setEditing] = useState<{ scope: string; key: string; comment: string } | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    requestJson<State>('GET', '/gestion/api/conseils/profil')
      .then((s) => {
        setState(s);
        setFeedback(s.feedback ?? []);
      })
      .catch(() => setError('Profil indisponible.'));
  }, []);

  if (!state) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;

  const send = async (scope: string, c: Conclusion, verdict: Feedback['verdict'] | null, comment: string | null = null) => {
    setBusy(true);
    setError(null);
    try {
      const r = await requestJson<{ feedback: Feedback[] }>('PUT', '/gestion/api/conseils/retours', { scope, conclusion: c.key, statement: c.statement, verdict, comment });
      setFeedback(r.feedback);
      setEditing(null);
    } catch (e) {
      setError(httpMessage(e, 'Retour non enregistré. Réessayez.'));
    } finally {
      setBusy(false);
    }
  };

  const saveLevels = async (scope: string, levels: Record<string, number | 'ignore'>) => {
    setBusy(true);
    setError(null);
    try {
      setState(await requestJson<State>('PUT', '/gestion/api/conseils/niveaux', { scope, levels }));
      return true;
    } catch (e) {
      setError(httpMessage(e, 'Réglage non enregistré. Réessayez.'));
      return false;
    } finally {
      setBusy(false);
    }
  };

  const summary = (p: Profile) => {
    const scope = scopeOf(p);
    const list = conclusionsOf(p);
    const item = (c: Conclusion) => {
      const f = feedback.find((x) => x.scope === scope && x.conclusion === c.key);
      const open = editing?.scope === scope && editing.key === c.key;
      return (
        <li key={c.key} className="taste-item" data-testid="conclusion">
          <span className="taste-statement">
            {c.family && AROMA_ICONS[c.family] && <img src={AROMA_ICONS[c.family]} alt="" width={28} height={28} />}
            <span>{c.statement}</span>
          </span>
          {!c.key.startsWith('axe:') && <span className="taste-actions" role="group" aria-label={`Votre avis : ${c.statement}`}>
            <button className="btn btn-pill" type="button" aria-pressed={f?.verdict === 'right'} disabled={busy} onClick={() => void send(scope, c, f?.verdict === 'right' ? null : 'right')}>
              Juste
            </button>
            <button
              className="btn btn-pill"
              type="button"
              aria-pressed={f?.verdict === 'wrong'}
              disabled={busy}
              aria-expanded={open || undefined}
              onClick={() => (f?.verdict === 'wrong' ? void send(scope, c, null) : setEditing(open ? null : { scope, key: c.key, comment: '' }))}
            >
              À corriger
            </button>
          </span>}
          {f?.verdict === 'wrong' && f.comment && !open && (
            <span className="muted small taste-comment">Votre correction : {f.comment}{' '}
              <button type="button" className="btn-link" disabled={busy} onClick={() => setEditing({ scope, key: c.key, comment: f.comment ?? '' })}>
                Modifier
              </button>
            </span>
          )}
          {open && (
            <form
              className="taste-correct"
              onSubmit={(e) => {
                e.preventDefault();
                void send(scope, c, 'wrong', editing.comment.trim() || null);
              }}
            >
              <label className="field">
                <span>Ce qui serait plus juste (facultatif)</span>
                <input value={editing.comment} maxLength={500} onChange={(e) => setEditing({ ...editing, comment: e.target.value })} autoFocus />
              </label>
              <button className="btn btn-primary" type="submit" disabled={busy}>
                Enregistrer
              </button>
              <button className="btn" type="button" onClick={() => setEditing(null)}>
                Annuler
              </button>
            </form>
          )}
        </li>
      );
    };
    const liked = list.filter((c) => c.side === 'liked');
    const disliked = list.filter((c) => c.side === 'disliked');
    const known = new Map(p.axes.map((a) => [a.key, a]));
    const gauges = state.axes.map((x) => {
      const a = known.get(x.key);
      return { key: x.key, label: x.label, deduced: a?.refined ?? a?.liked_mean ?? null, refined: a?.refined != null, setting: a?.correction ?? null };
    });
    const where = p.scope.category ? `Valable pour ${titleOf(p)} seulement` : 'Valable pour tous les spiritueux, sauf réglage propre à un type';
    const kept = list.filter((c) => feedback.find((f) => f.scope === scope && f.conclusion === c.key)?.verdict !== 'wrong');
    const sentence = synthesis(kept);
    const keep = (insight: Insight | null) =>
      setState((now) => {
        if (!now) return now;
        const put = <T extends Profile>(x: T): T => (keyOf(x) === keyOf(p) ? { ...x, insight } : x);
        return { ...now, profile: put(now.profile), by_category: now.by_category.map((c) => ({ ...put(c), subcategories: c.subcategories.map(put) })) };
      });
    return (
      <div className="taste-summary" data-testid="gouts-synthese">
        <TasteGauges
          gauges={gauges}
          caption={`${p.owned.rated} ${p.owned.rated > 1 ? 'évaluées' : 'évaluée'} · ${p.basis} avis nets · fiabilité ${p.confidence}. Moyennes sur 5 de ce que vous appréciez.`}
          scope={`${where}, pour vous seul. Vos évaluations et vos moyennes ne changent pas.`}
          busy={busy}
          onSave={(levels) => saveLevels(scope, levels)}
        />
        <section className="taste-analysis" aria-labelledby="analyse-titre">
          <h3 id="analyse-titre" className="sr-only">
            Ce que disent vos avis
          </h3>
          <Signature families={kept.flatMap((c) => (c.side === 'liked' && c.family ? [{ key: c.family, label: c.statement.replace(/^Famille /, '').replace(/^./, (l) => l.toUpperCase()) }] : []))} />
          {list.length === 0 ? (
            <p className="muted">Pas encore de tendance nette : évaluez quelques bouteilles de plus pour que l’analyse apparaisse.</p>
          ) : (
            <>
              <TasteFrames seek={liked.map(item)} watch={disliked.map(item)} />
              {sentence && (
                <p className="taste-sentence" data-testid="gouts-phrase">
                  {sentence} <span className="muted small">Calculé à partir de vos évaluations, sans IA.</span>
                </p>
              )}
              <p className="muted small">« Juste » et « À corriger » guident les conseils, pour vous seul. Vos évaluations ne changent pas.</p>
            </>
          )}
          <CharlesPanel key={keyOf(p)} profile={p} tastes={state} onInsight={keep} />
        </section>
        {error && <p role="alert">{error}</p>}
      </div>
    );
  };

  return (
    <section className="plus advice" aria-labelledby="gouts-titre">
      <h1 id="gouts-titre" className="card-title">Mes <span>goûts</span></h1>
      <p className="muted">Les chiffres détaillés (notes, catégories, achats) sont dans Statistiques.</p>
      <ProfileView global={state.profile} byCategory={state.by_category} thresholds={state.thresholds} subcategoryMin={state.subcategory_min} summary={summary} />
    </section>
  );
}
