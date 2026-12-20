import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { requestJson } from '../../shared/http';
import { explain } from '../collection/api';

interface ExportFile {
  name: string;
  bytes: number;
  createdAt: string;
  sha256: string | null;
}

const base = '/gestion/api/exports';

const size = (bytes: number) =>
  bytes >= 1048576 ? `${(bytes / 1048576).toLocaleString('fr-CH', { maximumFractionDigits: 1 })} Mo` : `${Math.max(1, Math.round(bytes / 1024))} Ko`;
const when = (iso: string) => new Date(iso).toLocaleString('fr-CH', { dateStyle: 'long', timeStyle: 'short' });

/** Plus › Sauvegarde : export complet chiffré, téléchargement, suppression ; restauration documentée. */
export function SauvegardePage() {
  const [exports, setExports] = useState<ExportFile[] | null>(null);
  const [min, setMin] = useState(12);
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<string | null>(null);

  const [reloadKey, setReloadKey] = useState(0);
  const load = useCallback(() => setReloadKey((k) => k + 1), []);

  useEffect(() => {
    let cancelled = false;
    requestJson<{ exports: ExportFile[]; minPassword: number }>('GET', base)
      .then((data) => {
        if (cancelled) return;
        setExports(data.exports);
        setMin(data.minPassword);
      })
      .catch((e: unknown) => !cancelled && setError(explain(e)));
    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  const create = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setDone(null);
    if (password !== confirmation) {
      setError('Les deux mots de passe diffèrent.');
      return;
    }
    setBusy(true);
    try {
      const r = await requestJson<{ export: ExportFile; missing: string[] }>('POST', base, { password, password_confirmation: confirmation });
      setPassword('');
      setConfirmation('');
      setDone(
        `Export vérifié (${size(r.export.bytes)}). Téléchargez-le et gardez-en une copie hors de l’hébergement, avec le mot de passe noté à part.` +
          (r.missing.length ? ` ${r.missing.length} fichier(s) référencé(s) étaient absents du disque.` : ''),
      );
      load();
    } catch (err) {
      setError(explain(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (name: string) => {
    setError(null);
    try {
      await requestJson('DELETE', `${base}/${encodeURIComponent(name)}`);
      setDeleting(null);
      load();
    } catch (err) {
      setError(explain(err));
    }
  };

  return (
    <section aria-labelledby="sauvegarde-titre" className="plus sauvegarde">
      <h1 id="sauvegarde-titre">Sauvegarde</h1>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {done && (
        <p className="success" role="status">
          {done}
        </p>
      )}

      <section className="plus-block" aria-labelledby="export-titre">
        <h2 id="export-titre">Exporter toute la collection</h2>
        <p className="muted">
          Fiches, photos et visuels, notes et évaluations personnelles, achats, sources, historique des imports, avec un tableur lisible et les
          empreintes de contrôle. L’archive est chiffrée par le mot de passe choisi ici : sans lui, elle est illisible. Elle ne contient ni votre
          mot de passe de connexion, ni vos passkeys, ni les liens des invités.
        </p>
        <form onSubmit={(e) => void create(e)} className="export-form">
          <label className="field">
            <span>Mot de passe de l’export ({min} caractères au moins)</span>
            <input type="password" autoComplete="new-password" minLength={min} required value={password} onChange={(e) => setPassword(e.target.value)} />
          </label>
          <label className="field">
            <span>Confirmer le mot de passe</span>
            <input type="password" autoComplete="new-password" minLength={min} required value={confirmation} onChange={(e) => setConfirmation(e.target.value)} />
          </label>
          <button className="btn btn-primary" type="submit" disabled={busy}>
            {busy ? 'Export et vérification en cours…' : 'Créer l’export'}
          </button>
        </form>
      </section>

      <section className="plus-block" aria-labelledby="exports-titre">
        <h2 id="exports-titre">Exports sur l’hébergement</h2>
        {exports === null ? (
          <p className="muted">Chargement…</p>
        ) : exports.length === 0 ? (
          <p className="muted">Aucun export pour l’instant.</p>
        ) : (
          <ul className="plain-list export-list">
            {exports.map((f) => (
              <li key={f.name}>
                <span>
                  <strong>{when(f.createdAt)}</strong>
                  <span className="muted small">
                    {' '}
                    · {size(f.bytes)}
                    {f.sha256 && <> · SHA-256 <code title={f.sha256}>{f.sha256.slice(0, 12)}…</code></>}
                  </span>
                </span>
                <span className="export-actions">
                  <a className="btn" href={`${base}/${encodeURIComponent(f.name)}`}>
                    Télécharger
                  </a>
                  {deleting === f.name ? (
                    <>
                      <button className="btn btn-danger" type="button" onClick={() => void remove(f.name)}>
                        Confirmer la suppression
                      </button>
                      <button className="link-button" type="button" onClick={() => setDeleting(null)}>
                        Annuler
                      </button>
                    </>
                  ) : (
                    <button className="link-button" type="button" onClick={() => setDeleting(f.name)} aria-label={`Supprimer l’export du ${when(f.createdAt)}`}>
                      Supprimer
                    </button>
                  )}
                </span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="plus-block" aria-labelledby="restaurer-titre">
        <h2 id="restaurer-titre">Restaurer</h2>
        <p className="muted">
          La restauration se fait dans une installation neuve (TEST ou nouvel hébergement), jamais par-dessus une collection existante. Chaque
          table et chaque fichier sont contrôlés par leur empreinte avant et après. Commande : <code>php artisan app:restore-export</code>, puis
          recréer le compte, les passkeys et les liens des invités. Procédure détaillée dans la documentation de déploiement.
        </p>
      </section>
    </section>
  );
}
