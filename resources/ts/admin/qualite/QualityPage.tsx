import { useCallback, useEffect, useState } from 'react';
import { requestJson } from '../../shared/http';

type Severity = 'a_corriger' | 'a_verifier' | 'info';

interface Issue {
  code: string;
  severity: Severity;
  label: string;
  detail: string | null;
}

interface Item {
  id: string;
  name: string;
  category: string | null;
  published: boolean;
  status: string;
  state: { verified: number; uncertain: number; missing: number };
  issues: Issue[];
  worst: Severity;
}

interface Report {
  generated_at: string;
  bottles: number;
  with_issues: number;
  counts: Record<string, number>;
  labels: Record<string, string>;
  severity: Record<string, Severity>;
  items: Item[];
}

const SEVERITY: Record<Severity, string> = { a_corriger: 'À corriger', a_verifier: 'À vérifier', info: 'Confort' };
const fiche = (id: string) => `/gestion?fiche=${id}`;

/**
 * Plus › Contrôle qualité (lot 5b, décision 0032) : audit de toutes les fiches, déterministe et sans IA.
 * Il signale seulement ; chaque correction se fait dans la fiche, par Lionel. Relu au retour sur la page.
 */
export function QualityPage() {
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [check, setCheck] = useState('');

  const load = useCallback(() => {
    requestJson<Report>('GET', '/gestion/api/qualite')
      .then((r) => {
        setReport(r);
        setError(null);
      })
      .catch(() => setError('Contrôle qualité indisponible.'));
  }, []);

  useEffect(() => {
    load();
    const onVisible = () => document.visibilityState === 'visible' && load();
    document.addEventListener('visibilitychange', onVisible);
    return () => document.removeEventListener('visibilitychange', onVisible);
  }, [load]);

  if (!report) return <section className="plus">{error ? <p role="alert">{error}</p> : <p>Chargement…</p>}</section>;
  const items = check === '' ? report.items : report.items.filter((i) => i.issues.some((x) => x.code === check));

  return (
    <section className="plus quality" aria-labelledby="qualite-titre">
      <h1 id="qualite-titre">Contrôle qualité</h1>
      <p className="muted">
        Contrôle automatique par règles, sans IA ni service en ligne. Il ne modifie rien : chaque point se corrige dans la fiche. Une anecdote absente n’est pas un défaut.
      </p>

      <div className="plus-block">
        <h2>Bilan</h2>
        <p data-testid="quality-summary">
          {report.with_issues === 0
            ? `Les ${report.bottles} fiche(s) contrôlée(s) ne signalent aucun point.`
            : `${report.with_issues} fiche(s) sur ${report.bottles} avec au moins un point.`}
        </p>
        <label className="field">
          <span>Afficher</span>
          <select value={check} onChange={(e) => setCheck(e.target.value)}>
            <option value="">Tous les points</option>
            {Object.entries(report.labels)
              .filter(([k]) => report.counts[k] > 0)
              .map(([k, label]) => (
                <option key={k} value={k}>
                  {label} ({report.counts[k]}) — {SEVERITY[report.severity[k]].toLowerCase()}
                </option>
              ))}
          </select>
        </label>
      </div>

      {items.length > 0 && (
        <ul className="quality-list">
          {items.map((b) => (
            <li key={b.id} className={`quality-item quality-${b.worst}`} data-testid="quality-item">
              <p>
                <a href={fiche(b.id)}>{b.name}</a>
                <span className="muted">
                  {' '}
                  · {b.category ?? 'sans catégorie'} · {b.published ? 'sur la carte' : 'non publiée'}
                  {b.status === 'finished' ? ' · terminée' : ''}
                </span>
              </p>
              <p className="muted small">
                Identité : {b.state.verified} vérifié(s) ou sourcé(s), {b.state.uncertain} incertain(s), {b.state.missing} non renseigné(s).
              </p>
              <ul>
                {b.issues.map((i) => (
                  <li key={i.code}>
                    <span className={`quality-tag quality-${i.severity}`}>{SEVERITY[i.severity]}</span> {i.label}
                    {i.detail ? ` : ${i.detail}` : ''}
                  </li>
                ))}
              </ul>
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}
