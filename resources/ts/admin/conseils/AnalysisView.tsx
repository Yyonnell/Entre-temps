export interface Analysis {
  name: string;
  verdict: string;
  goal: string | null;
  reasons: string[];
  counter: string[];
  identity: { status: string; note: string };
  dimensions: { affinite: { level: string; confidence: string; scope?: string; basis?: string }; complementarite: string; diversification?: string; qualite: string; prix: string };
  similar: { id: string; name: string; category: string | null; similarity: number; active: boolean; score: number | null }[];
  missing: string[];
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
