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
  similar: { id: string; name: string; category: string | null; similarity: number; active: boolean; score: number | null; thumb?: string | null }[];
  /** Vos goûts et cette bouteille sur les mêmes axes. */
  scales?: { key: string; label: string; host: number | null; bottle: number | null }[];
  /** Photo de votre propre fiche du même nom. */
  own_thumb?: string | null;
  missing: string[];
}

export const cap = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

/**
 * Détail d'une analyse : pour, contre, dimensions, proches, manques. `brief` : à côté d'un résultat qui montre déjà la
 * qualité et les prix trouvés, ces deux lignes ne parlent que de l'analyse locale et prêteraient à confusion.
 */
export function AnalysisDetails({ analysis, brief = false }: { analysis: Analysis; brief?: boolean }) {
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
        {!brief && <li>Qualité documentée : {analysis.dimensions.qualite}</li>}
        {!brief && <li>Prix : {analysis.dimensions.prix}</li>}
      </ul>
      {analysis.identity && !(brief && analysis.identity.status === 'non vérifiée') && <p className="muted">Identité : {analysis.identity.note}</p>}
      {analysis.similar?.length > 0 && (
        <p className="muted">Proches dans votre collection : {analysis.similar.map((s) => `${s.name}${s.active ? '' : ' (terminée)'}`).join(', ')}.</p>
      )}
      {analysis.missing.length > 0 && <p className="muted">Pour trancher, il manque : {analysis.missing.join(', ')}.</p>}
    </>
  );
}
