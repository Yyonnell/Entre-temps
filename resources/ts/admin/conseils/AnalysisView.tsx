export interface Analysis {
  name: string;
  verdict: string;
  goal: string | null;
  reasons: string[];
  counter: string[];
  /** Profil de la bouteille repris d'une estimation, non vérifié. */
  estimated?: boolean;
  identity: { status: string; note: string };
  dimensions: { affinite: { level: string; confidence: string; scope?: string; basis?: string; category_note?: string | null; bottle_profile?: boolean }; complementarite: string; diversification?: string; qualite: string; prix: string };
  similar: { id: string; name: string; category: string | null; similarity: number; active: boolean; score: number | null }[];
  missing: string[];
}

const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

/**
 * Résultat synthétique (mandat du 28.12) : cinq points, sans rien inventer. Ce que l'analyse locale ne sait
 * pas (qualité documentée, prix suisses comparables) est dit « inconnu ».
 */
export function AnalysisSummary({ analysis: a }: { analysis: Analysis }) {
  const d = a.dimensions;
  const why = [...a.reasons.slice(0, 2), ...a.counter.slice(0, 2)];
  return (
    <dl className="advice-summary" data-testid="analyse-synthese">
      <div>
        <dt>Adéquation à vos goûts</dt>
        <dd>
          {d.affinite.level === 'inconnue' ? (
            <>
              <strong>{d.affinite.bottle_profile === false ? 'À préciser' : 'Inconnue'}</strong>{' '}
              <span className="muted small">
                {d.affinite.bottle_profile === false ? 'Le goût de cette bouteille n’est pas connu.' : 'Vos évaluations ne permettent pas encore de comparer.'}
              </span>
            </>
          ) : (
            <>
              <strong>{cap(d.affinite.level)}</strong>{' '}
              <span className="muted small">
                (fiabilité de vos goûts : {d.affinite.confidence}
                {a.estimated ? ' ; bouteille estimée' : ''})
              </span>
            </>
          )}
          {d.affinite.category_note && <span className="muted small"> Repère : {d.affinite.category_note}</span>}
        </dd>
      </div>
      <div>
        <dt>Intérêt de la bouteille</dt>
        <dd>{d.qualite}</dd>
      </div>
      <div>
        <dt>Complémentarité avec la collection</dt>
        <dd>
          {cap(d.complementarite)}
          {d.diversification && <span className="muted small"> · {d.diversification}</span>}
        </dd>
      </div>
      <div>
        <dt>Rapport qualité-prix</dt>
        <dd>
          <strong>Inconnu</strong> <span className="muted small">{d.prix}</span>
        </dd>
      </div>
      <div className="advice-reco">
        <dt>Recommandation</dt>
        <dd>
          <strong>{a.verdict}</strong>
          {why.length > 0 ? (
            <ul>
              {why.map((w) => (
                <li key={w}>{w}</li>
              ))}
            </ul>
          ) : (
            a.missing.length > 0 && <span className="muted small"> Pour trancher, il manque : {a.missing.join(', ')}.</span>
          )}
        </dd>
      </div>
    </dl>
  );
}

/** Détail d'une analyse (immédiate ou conservée dans la liste d'envies) : pour, contre, dimensions, proches, manques. */
export function AnalysisDetails({ analysis }: { analysis: Analysis }) {
  return (
    <>
      {analysis.goal && <p className="muted">Objectif : {analysis.goal}.</p>}
      {analysis.reasons.length > 0 && (
        <>
          <h4>Pour</h4>
          <ul>{analysis.reasons.map((r) => <li key={r}>{r}</li>)}</ul>
        </>
      )}
      {analysis.counter.length > 0 && (
        <>
          <h4>Contre</h4>
          <ul>{analysis.counter.map((r) => <li key={r}>{r}</li>)}</ul>
        </>
      )}
      <h4>Par dimension</h4>
      <ul>
        <li>
          Affinité gustative : {analysis.dimensions.affinite.level} (confiance du profil : {analysis.dimensions.affinite.confidence})
          {analysis.dimensions.affinite.basis && <span className="muted"> · {analysis.dimensions.affinite.basis}</span>}
        </li>
        <li>Complémentarité : {analysis.dimensions.complementarite}</li>
        {analysis.dimensions.diversification && <li>Diversification : {analysis.dimensions.diversification}</li>}
        <li>Qualité documentée : {analysis.dimensions.qualite}</li>
        <li>Prix : {analysis.dimensions.prix}</li>
      </ul>
      {analysis.identity && <p className="muted">Identité : {analysis.identity.note}</p>}
      {analysis.similar?.length > 0 && (
        <p className="muted">Proches dans votre collection : {analysis.similar.map((s) => `${s.name}${s.active ? '' : ' (terminée)'}`).join(', ')}.</p>
      )}
      {analysis.missing.length > 0 && <p className="muted">Pour trancher, il manque : {analysis.missing.join(', ')}.</p>}
    </>
  );
}
