import { useEffect, useRef, useState } from 'react';
import type { Catalog } from '../../guest/types';
import { Icon } from '../../shared/Icon';
import { requestJson } from '../../shared/http';
import { api, explain } from '../collection/api';
import { CardPreview } from '../parametres/CardPreview';

interface HostRow {
  name: string;
  displayName: string | null;
  isOwner: boolean;
  me: boolean;
  linked: boolean;
}
interface CardVisibility {
  scores: boolean;
  comments: boolean;
  favorites: boolean;
}
interface Hosts {
  hosts: HostRow[];
  secondEnabled: boolean;
  myCard: CardVisibility;
}

const CARD_TOGGLES: [keyof CardVisibility, string, string, string][] = [
  ['scores', 'Mes notes', 'Dernière note non exclue', 'Ma dernière note sur 100 (hors évaluations exclues) apparaît dans « L’avis des hôtes ».'],
  ['comments', 'Mes commentaires', 'Commentaire de cette évaluation', 'Le commentaire de cette évaluation apparaît sous mon nom affiché.'],
  ['favorites', 'Mes favoris', 'Un cœur sur mes bouteilles favorites', 'Un cœur signale mes bouteilles favorites.'],
];

/** Statut lisible : « Actif » seulement quand l'activation est ouverte et le compte réellement relié. */
function status(h: HostRow, secondEnabled: boolean): string {
  const role = h.isOwner ? 'propriétaire historique' : 'second hôte';
  if (h.me) return `C’est vous · ${role}`;
  if (h.isOwner) return h.linked ? 'Propriétaire historique · Actif' : 'Propriétaire historique · Sans compte';
  return `Second hôte · ${h.linked && secondEnabled ? 'Actif' : 'Non activé'}`;
}

/**
 * « Mon profil d'hôte » (lot 8b, direction artistique du 01.01) : nom affiché, jamais d'adresse e-mail, et ce que
 * l'hôte connecté publie dans « L'avis des hôtes ». Tout est privé par défaut ; chacun ne règle que ses propres avis.
 * Aucun compte ne s'active ici.
 */
export function HostProfilePage({ visibility = false }: { visibility?: boolean }) {
  const [data, setData] = useState<Hosts | null>(null);
  const [name, setName] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [preview, setPreview] = useState<Catalog | null>(null);
  const section = useRef<HTMLHeadingElement>(null);
  const loaded = data !== null;

  useEffect(() => {
    let alive = true;
    requestJson<Hosts>('GET', '/gestion/api/hotes')
      .then((d) => {
        if (!alive) return;
        setData(d);
        setName(d.hosts.find((h) => h.me)?.displayName ?? '');
      })
      .catch((e: unknown) => alive && setError(explain(e)));
    return () => {
      alive = false;
    };
  }, []);

  // « Visibilité sur la carte » ouvre la même page, directement à ses réglages.
  useEffect(() => {
    if (!visibility || !loaded) return;
    section.current?.scrollIntoView({ block: 'start' });
    section.current?.focus({ preventScroll: true });
  }, [visibility, loaded]);

  const save = async (body: { display_name: string | null } | { card: Partial<CardVisibility> }, done: string | null) => {
    setError(null);
    setNotice(null);
    setSaving(true);
    try {
      setData(await requestJson<Hosts>('PUT', '/gestion/api/hotes/moi', body));
      setNotice(done);
    } catch (e) {
      setError(explain(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <section aria-labelledby="hote-titre" className="settings" data-testid="hotes">
      <h1 id="hote-titre" className="card-title">
        Mon profil <span>d’hôte</span>
      </h1>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {data && (
        <ul className="offer-card host-list">
          {data.hosts.map((h) => (
            <li key={`${h.isOwner}-${h.name}`}>
              <Icon name="user" className="settings-icon" />
              <span>
                <strong>{h.name}</strong>
                <span className="muted small">{status(h, data.secondEnabled)}</span>
              </span>
            </li>
          ))}
          {data.hosts.length < 2 && (
            <li>
              <Icon name="user" className="settings-icon" />
              <span>
                <strong>Second hôte</strong>
                <span className="muted small">Non activé</span>
              </span>
            </li>
          )}
        </ul>
      )}
      <form
        className="settings-form"
        onSubmit={(e) => {
          e.preventDefault();
          void save({ display_name: name.trim() || null }, 'Nom affiché enregistré.');
        }}
      >
        <label className="field">
          <span>Mon nom affiché</span>
          <input value={name} maxLength={60} onChange={(e) => setName(e.target.value)} placeholder="Ex. un prénom" />
        </label>
        <button className="btn btn-primary ia-wide" type="submit" disabled={saving || !data}>
          Enregistrer
        </button>
      </form>
      {notice && (
        <p className="notice" role="status">
          {notice}
        </p>
      )}

      <div data-testid="mon-avis-carte" className="settings-visibility">
        <h2 ref={section} tabIndex={-1}>
          Mon avis sur la carte invités
        </h2>
        {data && (
          <div className="offer-card">
            {CARD_TOGGLES.map(([key, label, hint]) => (
              <label key={key} className="switch-row">
                <span>
                  <strong>{label}</strong>
                  <span className="muted small" aria-hidden="true">
                    {hint}
                  </span>
                </span>
                <input
                  type="checkbox"
                  role="switch"
                  aria-label={label}
                  checked={data.myCard[key]}
                  disabled={saving}
                  onChange={(e) => void save({ card: { [key]: e.target.checked } }, null)}
                />
              </label>
            ))}
          </div>
        )}
        <p className="muted">Ces réglages concernent uniquement vos avis. L’autre hôte choisit les siens.</p>
        <details className="offer-card advice-more">
          <summary>Ce que cela montre</summary>
          <ul>
            {CARD_TOGGLES.map(([key, label, , help]) => (
              <li key={key}>
                <strong>{label}</strong> : {help}
              </li>
            ))}
          </ul>
          <p>Tout est masqué par défaut. Sur une carte déjà ouverte, le changement s’applique dès son retour au premier plan, et au plus tard en 10 minutes.</p>
        </details>
        <button
          className="btn ia-wide"
          type="button"
          onClick={() => {
            setError(null);
            api
              .preview()
              .then(setPreview)
              .catch((e: unknown) => setError(explain(e)));
          }}
        >
          Aperçu de la carte invité
        </button>
        <p className="muted small">Les évaluations exclues individuellement restent privées.</p>
      </div>
      {preview && <CardPreview catalog={preview} onClose={() => setPreview(null)} />}
    </section>
  );
}
