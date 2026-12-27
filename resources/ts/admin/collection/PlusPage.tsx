import { useCallback, useEffect, useState } from 'react';
import { CardView } from '../../guest/CardView';
import { Fiche } from '../../guest/Fiche';
import type { Catalog } from '../../guest/types';
import { navigate } from '../router';
import { api, explain, type Meta, type SynonymKind } from './api';

const SETTINGS: [string, string, string][] = [
  ['show_owner_scores', 'Afficher mes notes sur la carte', 'La dernière note sur 100 apparaît dans la fiche des invités.'],
  ['show_owner_comments', 'Afficher mes commentaires sur la carte', 'Le commentaire de la dernière évaluation apparaît dans la fiche.'],
];

/** Navigation progressive : une ligne par écran, le détail s’ouvre sur sa propre page. */
const LINKS: [string, string, string][] = [
  ['/gestion/acces', 'Accès et QR', 'Liens privés de la carte, QR à imprimer, révocation.'],
  ['/gestion/invites', 'Comptes invités', 'Mon carnet : adresses confirmées par lien e-mail, mot de passe choisi ou non, effacement à la demande.'],
  ['/gestion/securite', 'Sécurité', 'Clés d’accès (passkeys), codes de secours.'],
  ['/gestion/ia', 'IA et budget', 'Saisie assistée, moteur utilisé, plafonds de coût. Coupée par défaut.'],
];

/** Réglages techniques, repliés par défaut (mandat du 26.12). */
const ADVANCED: [string, string, string][] = [
  ['/gestion/sauvegarde', 'Sauvegarde et restauration', 'Copie chiffrée de toute la collection ; restauration qui la remplace entièrement, avec retour arrière.'],
  ['/gestion/imports', 'Imports (ETIF)', 'Ajouter des fiches préparées par ChatGPT : revue, visuels, application, annulation. Ne remplace rien.'],
];

function LinkList({ label, links }: { label: string; links: [string, string, string][] }) {
  return (
    <nav aria-label={label} className="plus-nav">
      <ul>
        {links.map(([href, title, help]) => (
          <li key={href}>
            <a href={href} onClick={(e) => (e.preventDefault(), navigate(href))}>
              <strong>{title}</strong>
              <span className="muted small">{help}</span>
              <span className="chevron" aria-hidden="true">
                ›
              </span>
            </a>
          </li>
        ))}
      </ul>
    </nav>
  );
}

/** « Paramètres » (ancien « Plus », lot 6b) : visibilité, aperçu invité, accès, sécurité, IA ; en « Avancé » : sauvegarde, imports, catégories, mots-clés. */
export function PlusPage({ logoutUrl, csrf }: { logoutUrl?: string; csrf?: string } = {}) {
  const [settings, setSettings] = useState<Record<string, boolean> | null>(null);
  const [meta, setMeta] = useState<Meta | null>(null);
  const [preview, setPreview] = useState<Catalog | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    Promise.all([api.settings(), api.meta()])
      .then(([s, m]) => {
        if (cancelled) return;
        setSettings(s.settings);
        setMeta(m);
      })
      .catch(() => !cancelled && setError('Impossible de charger les réglages.'));
    return () => {
      cancelled = true;
    };
  }, []);

  const run = useCallback(async <T,>(fn: () => Promise<T>, apply: (r: T) => void) => {
    setError(null);
    try {
      apply(await fn());
    } catch (e) {
      setError(explain(e));
    }
  }, []);

  return (
    <section aria-labelledby="plus-titre" className="plus">
      <h1 id="plus-titre">Paramètres</h1>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}

      <section className="plus-block" aria-labelledby="vis-titre">
        <h2 id="vis-titre">Ce que voient les invités</h2>
        <p className="muted">Masqués par défaut. Réglages indépendants : sur une carte déjà ouverte, le changement s’applique dès son retour au premier plan, et au plus tard en 10 minutes.</p>
        {settings &&
          SETTINGS.map(([key, label, help]) => (
            <label key={key} className="check">
              <input
                type="checkbox"
                checked={settings[key] ?? false}
                onChange={(e) => void run(() => api.saveSettings({ [key]: e.target.checked }), (r) => setSettings(r.settings))}
              />
              <span>
                {label}
                <span className="muted small"> — {help}</span>
              </span>
            </label>
          ))}
        <button className="btn" type="button" onClick={() => void run(() => api.preview(), setPreview)}>
          Voir la carte comme un invité
        </button>
      </section>

      <LinkList label="Autres réglages" links={LINKS} />

      <details className="plus-block plus-fold plus-advanced" data-testid="parametres-avances">
        <summary>
          <h2>Avancé</h2>
        </summary>
        <LinkList label="Réglages avancés" links={ADVANCED} />
      {meta && <CategoriesBlock meta={meta} onMeta={setMeta} run={run} />}
      {meta && <TagsBlock meta={meta} onMeta={setMeta} run={run} />}
      </details>

      {/* Lot 8a : sur smartphone, « Plus » de la barre fixe mène ici ; la déconnexion y est accessible. */}
      {logoutUrl && (
        <form className="plus-logout" method="POST" action={logoutUrl}>
          <input type="hidden" name="_token" value={csrf ?? ''} />
          <button className="btn" type="submit">
            Se déconnecter
          </button>
        </form>
      )}

      {preview && <Preview catalog={preview} onClose={() => setPreview(null)} />}
    </section>
  );
}

type Run = <T>(fn: () => Promise<T>, apply: (r: T) => void) => Promise<void>;

function CategoriesBlock({ meta, onMeta, run }: { meta: Meta; onMeta: (m: Meta) => void; run: Run }) {
  const [label, setLabel] = useState('');
  const [parent, setParent] = useState('');
  const roots = meta.categories.filter((c) => !c.parent);
  return (
    <details className="plus-block plus-fold">
      <summary>
        <h2 id="cat-titre">Catégories</h2>
      </summary>
      <ul className="plain-list">
        {roots.map((c) => (
          <li key={c.key}>
            <CategoryItem category={c} onMeta={onMeta} run={run} />
            <ul className="plain-list nested">
              {meta.categories
                .filter((s) => s.parent === c.key)
                .map((s) => (
                  <li key={s.key}>
                    <CategoryItem category={s} onMeta={onMeta} run={run} />
                  </li>
                ))}
            </ul>
          </li>
        ))}
      </ul>
      <form
        className="link-row"
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => api.addCategory(label, parent || null),
            (m) => {
              onMeta(m);
              setLabel('');
            },
          );
        }}
      >
        <div className="field">
          <label htmlFor="cat-new">Nouvelle catégorie ou sous-catégorie</label>
          <input id="cat-new" required maxLength={80} value={label} onChange={(e) => setLabel(e.target.value)} />
        </div>
        <div className="field">
          <label htmlFor="cat-parent">Dans</label>
          <select id="cat-parent" value={parent} onChange={(e) => setParent(e.target.value)}>
            <option value="">(catégorie principale)</option>
            {roots.map((c) => (
              <option key={c.key} value={c.key}>
                {c.label}
              </option>
            ))}
          </select>
        </div>
        <button className="btn" type="submit">
          Ajouter
        </button>
      </form>
    </details>
  );
}

function CategoryItem({ category: c, onMeta, run }: { category: Meta['categories'][number]; onMeta: (m: Meta) => void; run: Run }) {
  const [label, setLabel] = useState(c.label);
  return (
    <span className="inline-edit">
      <input aria-label={`Nom de la catégorie ${c.label}`} value={label} maxLength={80} onChange={(e) => setLabel(e.target.value)} />
      {label !== c.label && label.trim() && (
        <button className="btn" type="button" onClick={() => void run(() => api.renameCategory(c.key, label), onMeta)}>
          Renommer
        </button>
      )}
      <span className="muted small">{c.bottles} réf.</span>
      {c.bottles === 0 && (
        <button
          className="link-button"
          type="button"
          onClick={() => window.confirm(`Supprimer la catégorie « ${c.label} » ?`) && void run(() => api.deleteCategory(c.key), onMeta)}
        >
          Supprimer
        </button>
      )}
    </span>
  );
}

function TagsBlock({ meta, onMeta, run }: { meta: Meta; onMeta: (m: Meta) => void; run: Run }) {
  const [filter, setFilter] = useState('');
  const tags = meta.tags.filter((t) => t.label.toLowerCase().includes(filter.toLowerCase()));
  return (
    <details className="plus-block plus-fold">
      <summary>
        <h2 id="tag-titre">Mots-clés, synonymes et associations</h2>
      </summary>
      <p className="muted">
        Un <strong>synonyme</strong> désigne la même chose et élargit la recherche des invités (ex. « PX » trouve « Pedro Ximénez »). Une{' '}
        <strong>association</strong> désigne une notion voisine (ex. « fumé » pour « tourbé ») : elle sert seulement aux suggestions de Me conseiller,
        jamais à la recherche ni aux filtres. La famille rattache un descripteur à la signature aromatique.
      </p>
      <div className="field">
        <label htmlFor="tag-filter">Filtrer</label>
        <input id="tag-filter" value={filter} onChange={(e) => setFilter(e.target.value)} />
      </div>
      {tags.length === 0 && <p className="muted">Aucun mot-clé.</p>}
      <ul className="plain-list">
        {tags.map((t) => (
          <li key={t.id} className="tag-item" data-testid="tag-item">
            <strong>{t.label}</strong> <span className="muted small">({t.bottles} réf.)</span>
            <select
              aria-label={`Famille de ${t.label}`}
              value={t.family ?? ''}
              onChange={(e) => void run(() => api.updateTag(t.id, { family: e.target.value || null }), onMeta)}
            >
              <option value="">Sans famille</option>
              {meta.families.map((f) => (
                <option key={f.key} value={f.key}>
                  {f.label}
                </option>
              ))}
            </select>
            <span className="chips">
              {t.synonyms.map((s) => (
                <span key={s.id} className={`tag${s.kind === 'association' ? ' tag-association' : ''}`} data-kind={s.kind}>
                  {s.term}{' '}
                  <button
                    className="link-button small"
                    type="button"
                    aria-label={s.kind === 'association' ? `Faire de ${s.term} un synonyme` : `Faire de ${s.term} une association`}
                    title={s.kind === 'association' ? 'Association aromatique : cliquer pour en faire un synonyme' : 'Synonyme : cliquer pour en faire une association'}
                    onClick={() => void run(() => api.updateSynonym(s.id, s.kind === 'association' ? 'synonym' : 'association'), onMeta)}
                  >
                    {s.kind === 'association' ? 'assoc.' : 'syn.'}
                  </button>{' '}
                  <button className="link-button" type="button" aria-label={`Retirer ${s.term}`} onClick={() => void run(() => api.deleteSynonym(s.id), onMeta)}>
                    ×
                  </button>
                </span>
              ))}
            </span>
            <SynonymForm onAdd={(term, kind) => run(() => api.addSynonym(t.id, term, kind), onMeta)} label={t.label} />
            {t.bottles === 0 && (
              <button className="link-button" type="button" onClick={() => void run(() => api.deleteTag(t.id), onMeta)}>
                Supprimer
              </button>
            )}
          </li>
        ))}
      </ul>
    </details>
  );
}

function SynonymForm({ onAdd, label }: { onAdd: (term: string, kind: SynonymKind) => Promise<void>; label: string }) {
  const [term, setTerm] = useState('');
  const [kind, setKind] = useState<SynonymKind>('synonym');
  return (
    <form
      className="inline-edit"
      onSubmit={(e) => {
        e.preventDefault();
        void onAdd(term, kind).then(() => setTerm(''));
      }}
    >
      <input aria-label={`Nouvel équivalent pour ${label}`} placeholder="Terme" minLength={2} maxLength={60} required value={term} onChange={(e) => setTerm(e.target.value)} />
      <select aria-label={`Nature de l’équivalent pour ${label}`} value={kind} onChange={(e) => setKind(e.target.value as SynonymKind)}>
        <option value="synonym">Synonyme</option>
        <option value="association">Association</option>
      </select>
      <button className="btn" type="submit">
        Ajouter
      </button>
    </form>
  );
}

/** Aperçu : la réponse exacte de la carte (même liste blanche), affichée avec les composants de la carte. */
function Preview({ catalog, onClose }: { catalog: Catalog; onClose: () => void }) {
  const [open, setOpen] = useState<{ id: string; ids: string[] } | null>(null);
  const bottle = open ? catalog.bottles.find((b) => b.id === open.id) : undefined;
  return (
    <div className="preview" role="dialog" aria-modal="true" aria-label="Aperçu de la carte">
      <div className="preview-bar">
        <strong>Aperçu invité</strong>
        <button className="btn" type="button" onClick={onClose}>
          Fermer l’aperçu
        </button>
      </div>
      <div className="card-wrap">
        <CardView catalog={catalog} recentVersion={0} onOpen={(id, ids) => setOpen({ id, ids })} />
      </div>
      {bottle && open && (
        <Fiche
          bottle={bottle}
          ids={open.ids}
          axes={catalog.axes}
          families={catalog.families}
          onNavigate={(id) => setOpen({ ...open, id })}
          onClose={() => setOpen(null)}
        />
      )}
    </div>
  );
}
