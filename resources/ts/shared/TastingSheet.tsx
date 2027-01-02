import type { ReactNode } from 'react';
import { Signature } from './TasteAnalysis';
import type { Sheet } from './tasting';

/** Bouteille en cours, compacte : l'essentiel d'abord, le reste de la fiche sur place, sans quitter la dégustation. */
export function TastingSheet({ sheet: s, label, compact = false, children }: { sheet: Sheet; label?: string; /** Pilotage : la fiche se déplie sur place. */ compact?: boolean; /** À côté de la photo. */ children?: ReactNode }) {
  const facts = [s.subcategory ?? s.category, [s.region, s.country].filter(Boolean).join(', '), s.abv !== null && `${s.abv.toLocaleString('fr-CH')} % vol.`].filter(Boolean);
  const more = (
    [
      ['Producteur', s.producer],
      ['Distillerie', s.distillery],
      ['Embouteilleur', s.bottler],
      ['Âge', s.age],
      ['Millésime', s.vintage],
      ['Fût', s.cask],
      ['Édition', s.edition],
    ] as const
  ).filter(([, v]) => v);
  const notes = ([['Nez', s.nose], ['Bouche', s.palate], ['Finale', s.finish]] as const).filter(([, v]) => v);
  const src = s.photo.detail ?? s.photo.thumb;
  const list = (rows: readonly (readonly [string, ReactNode])[]) => (
    <dl className="tasting-notes">
      {rows.map(([k, v]) => (
        <div key={k}>
          <dt>{k}</dt>
          <dd>{v}</dd>
        </div>
      ))}
    </dl>
  );
  const families = <Signature families={s.signature.map((f) => ({ key: f.family, label: f.label }))} />;
  const tasting = notes.length > 0 ? list(notes) : null;
  const words = s.signature.flatMap((f) => f.descriptors);
  const hasMore = more.length > 0 || words.length > 0 || Boolean(s.description);
  const all = (
    <>
      {s.description && <p>{s.description}</p>}
      {list([...more, ...(words.length > 0 ? [['Arômes', words.join(', ')] as const] : [])])}
    </>
  );
  return (
    <div className="tasting-sheet" data-testid="bouteille-en-cours">
      <div className="tasting-sheet-top">
        {src && <img src={src} alt="" className={s.photo.transparent ? 'cutout' : undefined} />}
        <div>
          {label && <p className="tasting-sheet-label">{label}</p>}
          <h3>{s.name}</h3>
          <p className="small">{facts.join(' · ')}</p>
          {children}
        </div>
      </div>
      {compact ? (
        <>
          {notes.length > 0 && <p className="tasting-excerpt">{notes.slice(0, 2).map(([k, v]) => `${k} : ${v}`).join(' ')}</p>}
          <details>
            <summary>Fiche de dégustation</summary>
            {families}
            {tasting}
            {all}
          </details>
        </>
      ) : (
        <>
          {families}
          {tasting && (
            <section className="tasting-block">
              <h4>Nez, bouche et finale</h4>
              {tasting}
            </section>
          )}
          {hasMore && (
            <details className="tasting-block">
              <summary>Fiche détaillée</summary>
              {all}
            </details>
          )}
        </>
      )}
      {s.story && (
        <details className="tasting-block" data-testid="histoire-bouteille">
          <summary>L’histoire de cette bouteille</summary>
          {s.storyTitle && <h4>{s.storyTitle}</h4>}
          <p className="story">{s.story}</p>
        </details>
      )}
    </div>
  );
}
