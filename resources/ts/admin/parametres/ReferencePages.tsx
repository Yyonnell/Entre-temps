import { useCallback, useEffect, useState } from 'react';
import { api, explain, type Meta, type SynonymKind } from '../collection/api';

type Run = (fn: () => Promise<Meta>, done?: () => void) => Promise<void>;
type Category = Meta['categories'][number];
type Tag = Meta['tags'][number];

const plain = (s: string) =>
  s
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();

function useReference() {
  const [meta, setMeta] = useState<Meta | null>(null);
  const [error, setError] = useState<string | null>(null);
  useEffect(() => {
    let alive = true;
    api
      .meta()
      .then((m) => alive && setMeta(m))
      .catch(() => alive && setError('Impossible de charger les réglages.'));
    return () => {
      alive = false;
    };
  }, []);
  const run: Run = useCallback(async (fn, done) => {
    setError(null);
    try {
      setMeta(await fn());
      done?.();
    } catch (e) {
      setError(explain(e));
    }
  }, []);
  return { meta, error, run };
}

/** « Types d’alcool » : catégories et sous-catégories, chacune avec son nombre de références. */
export function CategoriesPage() {
  const { meta, error, run } = useReference();
  const [filter, setFilter] = useState('');
  const [label, setLabel] = useState('');
  const [parent, setParent] = useState('');
  const roots = (meta?.categories ?? []).filter((c) => !c.parent);
  const has = (c: Category) => plain(c.label).includes(plain(filter.trim()));
  const shown = roots
    .map((c) => {
      const subs = (meta?.categories ?? []).filter((s) => s.parent === c.key);
      return { root: c, subs: has(c) ? subs : subs.filter(has) };
    })
    .filter(({ root, subs }) => has(root) || subs.length > 0);

  return (
    <section aria-labelledby="types-titre" className="settings">
      <h1 id="types-titre" className="card-title">
        Types <span>d’alcool</span>
      </h1>
      <h2>Catégories et sous-catégories</h2>
      <input type="search" aria-label="Rechercher une catégorie" placeholder="Rechercher une catégorie…" value={filter} onChange={(e) => setFilter(e.target.value)} />
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {meta && shown.length === 0 && <p className="muted">Aucune catégorie ne correspond.</p>}
      <ul className="card-list">
        {shown.map(({ root, subs }) => (
          <li key={root.key} className="offer-card reference-card" data-testid="categorie">
            <CategoryItem category={root} main run={run} />
            {subs.length > 0 && (
              <ul className="reference-subs">
                {subs.map((s) => (
                  <li key={s.key}>
                    <CategoryItem category={s} run={run} />
                  </li>
                ))}
              </ul>
            )}
          </li>
        ))}
      </ul>
      <form
        className="offer-card reference-add"
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => api.addCategory(label, parent || null),
            () => setLabel(''),
          );
        }}
      >
        <h2>Ajouter une catégorie</h2>
        <div className="field">
          <label htmlFor="cat-new">Nom</label>
          <input id="cat-new" required maxLength={80} placeholder="Nom de la catégorie" value={label} onChange={(e) => setLabel(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="cat-parent">Dans</label>
          <select id="cat-parent" value={parent} onChange={(e) => setParent(e.target.value)}>
            <option value="">Catégorie principale</option>
            {roots.map((c) => (
              <option key={c.key} value={c.key}>
                {c.label}
              </option>
            ))}
          </select>
        </div>
        <button className="btn btn-primary" type="submit">
          Ajouter
        </button>
      </form>
    </section>
  );
}

function CategoryItem({ category: c, main = false, run }: { category: Category; main?: boolean; run: Run }) {
  const [label, setLabel] = useState<string | null>(null);
  const count = `${c.bottles} réf.`;
  if (label !== null) {
    return (
      <form
        className="reference-edit"
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => api.renameCategory(c.key, label),
            () => setLabel(null),
          );
        }}
      >
        <input autoFocus aria-label={`Nom de la catégorie ${c.label}`} value={label} maxLength={80} required onChange={(e) => setLabel(e.target.value)} />
        <div className="reference-actions">
          <button className="btn btn-primary" type="submit" disabled={!label.trim() || label === c.label}>
            Enregistrer
          </button>
          <button className="btn" type="button" onClick={() => setLabel(null)}>
            Annuler
          </button>
          {/* Le serveur refuse la suppression d'une catégorie utilisée ou qui a des sous-catégories. */}
          {c.bottles === 0 && (
            <button
              className="link-button danger-link"
              type="button"
              onClick={() => window.confirm(`Supprimer la catégorie « ${c.label} » ?`) && void run(() => api.deleteCategory(c.key))}
            >
              Supprimer
            </button>
          )}
        </div>
      </form>
    );
  }
  return main ? (
    <>
      <div className="reference-head">
        <h3>{c.label}</h3>
        <span className="reference-count">{count}</span>
      </div>
      <button className="link-button" type="button" aria-label={`Renommer ${c.label}`} onClick={() => setLabel(c.label)}>
        Renommer
      </button>
    </>
  ) : (
    <div className="reference-line">
      <span>
        {c.label} · {count}
      </span>
      <button className="link-button" type="button" aria-label={`Modifier ${c.label}`} onClick={() => setLabel(c.label)}>
        Modifier ›
      </button>
    </div>
  );
}

/** « Mots-clés et synonymes » : famille, synonymes (recherche) et associations (conseil) restent trois choses distinctes. */
export function TagsPage() {
  const { meta, error, run } = useReference();
  const [filter, setFilter] = useState('');
  const tags = (meta?.tags ?? []).filter((t) => plain(t.label).includes(plain(filter.trim())));
  return (
    <section aria-labelledby="mots-titre" className="settings">
      <h1 id="mots-titre" className="card-title">
        Mots-clés et <span>synonymes</span>
      </h1>
      <input type="search" aria-label="Filtrer les mots-clés" placeholder="Filtrer les mots-clés…" value={filter} onChange={(e) => setFilter(e.target.value)} />
      <details className="offer-card advice-more">
        <summary>Synonyme ou association ?</summary>
        <p className="muted">
          Un <strong>synonyme</strong> désigne la même chose et élargit la recherche des invités (« PX » trouve « Pedro Ximénez »). Une <strong>association</strong> désigne une
          notion voisine (« fumé » pour « tourbé ») : elle sert seulement à Me conseiller. La <strong>famille</strong> rattache le mot-clé à la signature aromatique.
        </p>
      </details>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {meta && tags.length === 0 && <p className="muted">Aucun mot-clé.</p>}
      <ul className="card-list">
        {meta && tags.map((t) => <TagCard key={t.id} tag={t} families={meta.families} run={run} />)}
      </ul>
      <p className="muted">Un synonyme élargit la recherche des invités ; une association sert uniquement à Me conseiller.</p>
    </section>
  );
}

const KINDS: [SynonymKind, string][] = [
  ['synonym', 'Synonymes'],
  ['association', 'Associations'],
];

function TagCard({ tag: t, families, run }: { tag: Tag; families: Meta['families']; run: Run }) {
  const [term, setTerm] = useState('');
  const [kind, setKind] = useState<SynonymKind>('synonym');
  const [editing, setEditing] = useState<number | null>(null);
  return (
    <li className="offer-card reference-card" data-testid="tag-item">
      <div className="reference-head">
        <h3>{t.label}</h3>
        <span className="muted small">{t.bottles} réf.</span>
      </div>
      <label className="field">
        <span>Famille aromatique</span>
        <select aria-label={`Famille de ${t.label}`} value={t.family ?? ''} onChange={(e) => void run(() => api.updateTag(t.id, { family: e.target.value || null }))}>
          <option value="">Sans famille</option>
          {families.map((f) => (
            <option key={f.key} value={f.key}>
              {f.label}
            </option>
          ))}
        </select>
      </label>
      {KINDS.map(([k, title]) => {
        const list = t.synonyms.filter((s) => s.kind === k);
        return (
          <div key={k} className="reference-terms">
            <h4>{title}</h4>
            {list.length === 0 && <p className="muted">Aucun</p>}
            {list.map((s) => (
              <div key={s.id} className="reference-term" data-kind={s.kind}>
                <div className="reference-line">
                  <span>{s.term}</span>
                  <button className="link-button" type="button" aria-expanded={editing === s.id} aria-label={`Modifier ou retirer ${s.term}`} onClick={() => setEditing(editing === s.id ? null : s.id)}>
                    Modifier / retirer
                  </button>
                </div>
                {editing === s.id && (
                  <div className="reference-actions">
                    <button className="btn" type="button" onClick={() => void run(() => api.updateSynonym(s.id, k === 'association' ? 'synonym' : 'association'), () => setEditing(null))}>
                      {k === 'association' ? `Faire de ${s.term} un synonyme` : `Faire de ${s.term} une association`}
                    </button>
                    <button className="link-button danger-link" type="button" onClick={() => void run(() => api.deleteSynonym(s.id), () => setEditing(null))}>
                      Retirer {s.term}
                    </button>
                  </div>
                )}
              </div>
            ))}
          </div>
        );
      })}
      <form
        className="reference-new"
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => api.addSynonym(t.id, term, kind),
            () => setTerm(''),
          );
        }}
      >
        <input aria-label={`Nouvel équivalent pour ${t.label}`} placeholder="Ajouter un terme" minLength={2} maxLength={60} required value={term} onChange={(e) => setTerm(e.target.value)} />
        <select aria-label={`Nature de l’équivalent pour ${t.label}`} value={kind} onChange={(e) => setKind(e.target.value as SynonymKind)}>
          <option value="synonym">Synonyme</option>
          <option value="association">Association</option>
        </select>
        <button className="btn btn-primary" type="submit">
          Ajouter
        </button>
      </form>
      {t.bottles === 0 && (
        <button className="link-button danger-link" type="button" aria-label={`Supprimer le mot-clé ${t.label}`} onClick={() => void run(() => api.deleteTag(t.id))}>
          Supprimer ce mot-clé
        </button>
      )}
    </li>
  );
}
