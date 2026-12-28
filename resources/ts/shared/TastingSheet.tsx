import type { ReactNode } from 'react';
import type { Sheet } from './tasting';

/** Bouteille en cours, compacte : l'essentiel d'abord, le reste de la fiche sur place, sans quitter la dégustation. */
export function TastingSheet({ sheet: s, label, children }: { sheet: Sheet; label: string; children?: ReactNode }) {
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
  return (
    <div className="tasting-sheet" data-testid="bouteille-en-cours">
      <div className="tasting-sheet-top">
        {src && <img src={src} alt="" className={s.photo.transparent ? 'cutout' : undefined} />}
        <div>
          <p className="muted small">{label}</p>
          <h3>{s.name}</h3>
          <p className="small">{facts.join(' · ')}</p>
          {s.signature.length > 0 && (
            <ul className="tasting-signature" aria-label="Signature aromatique">
              {s.signature.map((f) => (
                <li key={f.family}>{f.label}</li>
              ))}
            </ul>
          )}
        </div>
      </div>
      {notes.length > 0 && (
        <dl className="tasting-notes">
          {notes.map(([k, v]) => (
            <div key={k}>
              <dt>{k}</dt>
              <dd>{v}</dd>
            </div>
          ))}
        </dl>
      )}
      {(more.length > 0 || s.description) && (
        <details>
          <summary>Fiche détaillée</summary>
          {s.description && <p>{s.description}</p>}
          <dl className="tasting-notes">
            {more.map(([k, v]) => (
              <div key={k}>
                <dt>{k}</dt>
                <dd>{v}</dd>
              </div>
            ))}
            {s.signature.some((f) => f.descriptors.length > 0) && (
              <div>
                <dt>Arômes</dt>
                <dd>{s.signature.flatMap((f) => f.descriptors).join(', ')}</dd>
              </div>
            )}
          </dl>
          {children}
        </details>
      )}
    </div>
  );
}
