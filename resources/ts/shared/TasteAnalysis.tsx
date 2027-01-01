import type { ReactNode } from 'react';
import { AROMA_ICONS } from '../guest/aromas';
import { CHARLES } from './charles';
import { Icon } from './Icon';

/** Analyse gardée dans le profil (décision 0096), telle que le serveur la relit face aux avis d'aujourd'hui. */
export interface Insight {
  state: 'a_jour' | 'a_actualiser' | 'depassee';
  at: string;
  summary: string | null;
  tastes: { key: string; label: string; side: 'apprecie' | 'moins' | 'partage' | 'niveau'; level: number | null; nuance: string | null; confidence: string }[];
  contradictions: string[];
  leads: string[];
}

/** Familles appréciées, en pictogrammes. Sans famille établie, rien n'est dessiné. */
export function Signature({ families }: { families: { key: string; label: string }[] }) {
  if (families.length === 0) return null;
  return (
    <section className="taste-signature" data-testid="signature-aromatique" aria-label="Signature aromatique">
      <h4>Signature aromatique</h4>
      <ul>
        {families.map((f) => (
          <li key={f.key}>
            {AROMA_ICONS[f.key] && <img src={AROMA_ICONS[f.key]} alt="" width={52} height={52} draggable={false} />}
            <span>{f.label}</span>
          </li>
        ))}
      </ul>
    </section>
  );
}

/** « Ce que tu apprécies » et « Tu apprécies moins » : ce que les avis établissent, ou l'aveu qu'ils n'établissent rien. */
export function TasteFrames({ seek, watch, tu = false }: { seek: ReactNode[]; watch: ReactNode[]; tu?: boolean }) {
  const frame = (kind: 'seek' | 'watch', title: string, items: ReactNode[]) => (
    <section className={`taste-frame taste-frame-${kind}`} aria-label={title}>
      <h4>{title}</h4>
      {items.length > 0 ? <ul className="plain-list">{items}</ul> : <p className="muted small">Rien d’établi pour l’instant.</p>}
    </section>
  );
  return (
    <div className="taste-frames">
      {frame('seek', tu ? 'Ce que tu apprécies' : 'Ce que vous appréciez', seek)}
      {frame('watch', tu ? 'Tu apprécies moins' : 'Vous appréciez moins', watch)}
    </div>
  );
}

const SIDES = { apprecie: 'Apprécié', moins: 'Moins apprécié', partage: 'Avis partagé', niveau: 'Intensité' };

/** Ce que l'IA a ajouté, à la demande : dit comme tel, daté, et signalé dès que les avis ont changé. */
export function InsightView({ insight: i, tu = false }: { insight: Insight; tu?: boolean }) {
  const stale =
    i.state === 'a_actualiser'
      ? `${tu ? 'Tes' : 'Vos'} avis ont évolué depuis : cette analyse est à actualiser.`
      : i.state === 'depassee'
        ? `Des avis qui la fondaient ont changé : seul ce qu’ils confirment encore est gardé${i.tastes.length === 0 ? ', donc plus rien ici' : ''}.`
        : null;
  return (
    <section className="taste-insight amber-card" data-testid="analyse-ia" data-state={i.state} aria-label={`Analyse approfondie par ${CHARLES}`}>
      <p className="taste-insight-head">
        <Icon name="bow" className="charles-bow" />
        <span>
          <strong>Profil affiné avec {CHARLES}</strong>
          <span className="muted small">Sommelier virtuel (IA Gemini), le {new Date(i.at).toLocaleDateString('fr-CH')}. Une lecture, pas une vérité.</span>
        </span>
      </p>
      {stale && (
        <p className="notice small" data-testid="analyse-a-actualiser">
          {stale}
        </p>
      )}
      {i.summary && <p>{i.summary}</p>}
      {(i.tastes.some((t) => t.nuance) || i.contradictions.length > 0 || i.leads.length > 0) && (
      <details>
        <summary>Voir les précisions et pistes</summary>
      {i.tastes.some((t) => t.nuance) && (
        <ul className="plain-list">
          {i.tastes
            .filter((t) => t.nuance)
            .map((t) => (
              <li key={t.key}>
                <strong>{t.label}</strong> <span className="muted small">· {SIDES[t.side]}</span>
                <br />
                {t.nuance}
              </li>
            ))}
        </ul>
      )}
      {i.contradictions.length > 0 && <p>À nuancer : {i.contradictions.join(' ')}</p>}
      {i.leads.length > 0 && <p>Pistes à découvrir, à vérifier au verre : {i.leads.join(' ; ')}</p>}
      </details>
      )}
    </section>
  );
}
