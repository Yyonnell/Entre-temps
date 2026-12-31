import type { ReactNode } from 'react';

/** Recherche sans accents ni casse, tous les mots exigés. */
export const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
export const matches = (text: string, query: string) => {
  const t = fold(text);
  return fold(query).split(/\s+/).every((w) => t.includes(w));
};

/** Choix unique en boutons, avec un compteur facultatif : filtres, onglets et présentations des listes de la gestion. */
export function Choices<K extends string>({ label, value, options, onChange }: { label: string; value: K; options: readonly { key: K; label: string; count?: number }[]; onChange: (key: K) => void }) {
  return (
    <div className="choices" role="group" aria-label={label}>
      {options.map((o) => (
        <button key={o.key} type="button" className="btn" aria-pressed={value === o.key} onClick={() => onChange(o.key)}>
          {o.label}
          {o.count !== undefined && <span className="choices-count"> {o.count}</span>}
        </button>
      ))}
    </div>
  );
}

/** Filtres repliés ; le nombre de filtres actifs reste visible. */
export function Filters({ active, onReset, children }: { active: number; onReset: () => void; children: ReactNode }) {
  return (
    <details className="list-filters">
      <summary>Filtres{active > 0 && ` (${active})`}</summary>
      <div className="list-filters-fields">{children}</div>
      {active > 0 && (
        <button type="button" className="link-button" onClick={onReset}>
          Effacer les filtres
        </button>
      )}
    </details>
  );
}

export function Pick({ label, value, all, options, onChange }: { label: string; value: string; all: string; options: readonly (readonly [string, string])[]; onChange: (v: string) => void }) {
  return (
    <label className="field">
      <span>{label}</span>
      <select value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">{all}</option>
        {options.map(([k, l]) => (
          <option key={k} value={k}>
            {l}
          </option>
        ))}
      </select>
    </label>
  );
}

export function CardThumb({ src }: { src: string | null | undefined }) {
  return src ? <img className="card-thumb" src={src} alt="" loading="lazy" /> : <span className="card-thumb" aria-hidden="true" />;
}

export const count = (n: number, one: string, many = `${one}s`) => `${n} ${n > 1 ? many : one}`;
