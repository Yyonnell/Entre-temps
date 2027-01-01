import { useState, type ReactNode } from 'react';
import type { Insight } from '../../shared/TasteAnalysis';

export interface Evidence {
  id: string;
  name: string;
  category: string | null;
  score: number | null;
  rated_on: string | null;
  favorite: boolean;
  repurchase: string | null;
  archived: boolean;
}
interface AxisRow {
  key: string;
  label: string;
  liked_mean: number | null;
  disliked_mean: number | null;
  trend: string | null;
  /** Niveau précisé par l'analyse gardée (décision 0096). */
  refined?: number | null;
  /** Niveau fixé par l'hôte pour ce profil (décision 0098), ou « ignore ». */
  correction?: number | 'ignore' | null;
  /** Niveau que suivent les conseils, réglage compris. */
  target?: number | null;
  confidence: string;
  liked: { name: string; value: number }[];
  disliked: { name: string; value: number }[];
}
export interface Profile {
  scope: { category: string | null; category_name: string | null; subcategory: string | null; subcategory_name: string | null };
  owned: { available: number; finished: number; rated: number; liked: number; disliked: number; liked_available: number };
  basis: number;
  specific: { key: string; label: string; options: { value: string; label: string; liked: string[]; disliked: string[] }[] }[];
  evolution: { id: string; name: string; points: { rated_on: string | null; score: number }[]; delta: number }[];
  liked: Evidence[];
  disliked: Evidence[];
  axes: AxisRow[];
  families: { key: string; label: string; liked: string[]; disliked: string[]; tendency: string }[];
  /** Impressions de l'évaluation rapide (lot 7b), comptées par bouteille. */
  signals?: { key: string; label: string; side: 'liked' | 'disliked'; count: number; bottles: string[]; trend: boolean }[];
  /** Axes perçus plus ou moins fort que sur les fiches : une sensibilité, pas un goût. */
  perception: { key: string; label: string; side: 'up' | 'down' }[];
  categories: { category: string | null; liked: number; rated: number; mean_score: number | null }[];
  missing: { rated: number; active_unrated: number; liked_without_profile: number };
  confidence: string;
  /** Analyse approfondie gardée pour ce seul périmètre. */
  insight?: Insight | null;
}
export type CategoryProfile = Profile & { subcategories: Profile[] };

const date = (d: string | null) => (d ? new Date(d).toLocaleDateString('fr-CH') : 's. d.');
const who = (e: Evidence) =>
  `${e.name}${e.score !== null ? ` (${e.score}/100${e.rated_on ? `, ${date(e.rated_on)}` : ''})` : ''}${e.favorite ? ' ★' : ''}${e.archived ? ' · terminée' : ''}`;
export const keyOf = (p: Profile) => [p.scope.category ?? 'global', p.scope.subcategory ?? ''].join('/');
export const titleOf = (p: Profile) =>
  p.scope.category_name ? `${p.scope.category_name}${p.scope.subcategory_name ? ` › ${p.scope.subcategory_name}` : ''}` : 'Tous les spiritueux';

/**
 * Profils aromatiques de Mon sommelier (lot 6c, mandat du 26.12) : global, par catégorie, par sous-catégorie
 * lorsque les évaluations suffisent. Chaque profil sépare ce qui est possédé de ce qui est apprécié et dit sa fiabilité.
 */
export function ProfileView({
  global,
  byCategory,
  thresholds,
  subcategoryMin,
  summary,
}: {
  global: Profile;
  byCategory: CategoryProfile[];
  thresholds: { liked_min: number; disliked_max: number };
  subcategoryMin: number;
  /** Mes goûts (mandat du 27.12) : synthèse lisible en tête ; le détail passe alors en second plan, replié. */
  summary?: (p: Profile) => ReactNode;
}) {
  const all: Profile[] = [global, ...byCategory.flatMap((c) => [c, ...c.subcategories])];
  const [selected, setSelected] = useState(keyOf(global));
  const p = all.find((x) => keyOf(x) === selected) ?? global;
  const Detail = summary ? DetailFold : Plain;

  return (
    <div className="plus-block" data-testid="profil-aromatique">
      {!summary && <h2>Profils aromatiques</h2>}
      <label className="field">
        <span>Type de spiritueux</span>
        <select value={selected} onChange={(e) => setSelected(e.target.value)}>
          <option value={keyOf(global)}>Tous les spiritueux</option>
          {byCategory.map((c) => [
            <option key={keyOf(c)} value={keyOf(c)}>
              {c.scope.category_name} ({c.basis} avis)
            </option>,
            ...c.subcategories.map((s) => (
              <option key={keyOf(s)} value={keyOf(s)}>
                {`\u00a0\u00a0${titleOf(s)} (${s.basis} avis)`}
              </option>
            )),
          ])}
        </select>
      </label>
      <p className="profile-trust small">
        {titleOf(p)} · fiabilité : <strong>{p.confidence}</strong>, d’après {p.owned.rated} bouteille{p.owned.rated > 1 ? 's' : ''} évaluée{p.owned.rated > 1 ? 's' : ''}, dont {p.basis} avec un avis net.
        {p.scope.category && p.confidence === 'faible' && ' Peu d’avis pour ce type : les conseils s’aident du profil global, sans le montrer ici comme un goût propre à ce type.'}
      </p>
      <div key={keyOf(p)}>{summary?.(p)}</div>
      <Detail>
      <p className="muted" data-testid="possede-apprecie">
        Possédées : {p.owned.available} disponible(s), {p.owned.finished} terminée(s) · évaluées : {p.owned.rated} · appréciées : {p.owned.liked} (dont{' '}
        {p.owned.liked_available} disponible(s)) · moins appréciées : {p.owned.disliked}. Posséder une bouteille ne veut pas dire l’apprécier.
      </p>
      <p className="muted">
        Appréciées : note ≥ {thresholds.liked_min} ou favori. Moins appréciées : note ≤ {thresholds.disliked_max}. Une bouteille non évaluée ne compte pas comme
        un avis négatif. Une sous-catégorie a son propre profil à partir de {subcategoryMin} évaluations.
      </p>
      <h4>Appréciées</h4>
      {p.liked.length ? <ul>{p.liked.map((e) => <li key={e.id}>{who(e)}</li>)}</ul> : <p className="muted">Aucune pour l’instant.</p>}
      <h4>Moins appréciées</h4>
      {p.disliked.length ? <ul>{p.disliked.map((e) => <li key={e.id}>{who(e)}</li>)}</ul> : <p className="muted">Aucune.</p>}
      <h4>Tendances par axe</h4>
      {p.axes.length ? (
        <ul className="advice-axes">
          {p.axes.map((a) => (
            <li key={a.key}>
              <strong>{a.label}</strong> : {a.trend ?? 'pas de tendance nette'}
              {a.correction === 'ignore' ? ' · ignoré à votre demande' : a.correction != null && ` · réglé par vous : ${a.correction}/5`}
              {a.refined != null && ` · précisé par l’analyse : ${a.refined}/5`}
              {a.liked_mean !== null && ` · appréciées ${a.liked_mean}/5`}
              {a.disliked_mean !== null && ` · moins appréciées ${a.disliked_mean}/5`}
              <details>
                <summary>Justification</summary>
                <p className="muted">
                  {[...a.liked.map((x) => `${x.name} ${x.value}/5`), ...a.disliked.map((x) => `${x.name} ${x.value}/5 (moins appréciée)`)].join(' · ')}
                </p>
              </details>
            </li>
          ))}
        </ul>
      ) : (
        <p className="muted">Pas encore d’axe documenté.</p>
      )}
      {p.perception.length > 0 && (
        <p data-testid="sensibilite">
          Intensité perçue par rapport aux fiches : {p.perception.map((x) => `${x.label.toLowerCase()} ${x.side === 'up' ? 'plus fort' : 'moins fort'}`).join(', ')}.
        </p>
      )}
      {p.specific.length > 0 && (
        <>
          <h4>Propre à la catégorie</h4>
          <ul data-testid="dimensions-categorie">
            {p.specific.map((d) => (
              <li key={d.key}>
                <strong>{d.label}</strong> :{' '}
                {d.options
                  .map((o) => `${o.label}${o.liked.length ? ` (appréciée : ${o.liked.join(', ')})` : ''}${o.disliked.length ? ` (moins appréciée : ${o.disliked.join(', ')})` : ''}`)
                  .join(' · ')}
              </li>
            ))}
          </ul>
        </>
      )}
      {p.families.length > 0 && (
        <>
          <h4>Familles aromatiques</h4>
          <ul>
            {p.families.map((f) => (
              <li key={f.key}>
                {f.label} : {f.tendency} ({[...f.liked, ...f.disliked.map((n) => `${n} −`)].join(', ')})
              </li>
            ))}
          </ul>
        </>
      )}
      {!!p.signals?.length && (
        <div data-testid="profil-signaux">
          <h4>Mes impressions de dégustation</h4>
          <p className="muted small">
            Ce que vous avez noté apprécier ou regretter, distinct des intensités des fiches. Une tendance demande au moins deux bouteilles ; ne rien noter n’est pas un rejet.
          </p>
          {(['liked', 'disliked'] as const).map((side) => {
            const list = p.signals!.filter((x) => x.side === side);
            if (!list.length) return null;
            return (
              <p key={side}>
                <strong>{side === 'liked' ? 'Apprécié' : 'Moins apprécié'} :</strong>{' '}
                {list.map((x) => `${x.label} (${x.count}${x.trend ? '' : ', cas isolé'})`).join(', ')}
              </p>
            );
          })}
        </div>
      )}
      {p.evolution.length > 0 && (
        <>
          <h4>Évolution des appréciations</h4>
          <ul data-testid="evolution">
            {p.evolution.map((e) => (
              <li key={e.id}>
                {e.name} : {e.points.map((x) => `${x.score} (${date(x.rated_on)})`).join(' → ')}{' '}
                <span className="muted">{e.delta > 0 ? `+${e.delta}` : e.delta === 0 ? 'stable' : e.delta}</span>
              </li>
            ))}
          </ul>
        </>
      )}
      </Detail>
    </div>
  );
}

function Plain({ children }: { children: ReactNode }) {
  return <>{children}</>;
}

function DetailFold({ children }: { children: ReactNode }) {
  return (
    <details className="profile-details" data-testid="gouts-details">
      <summary>Détails et évolution</summary>
      {children}
    </details>
  );
}
