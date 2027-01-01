import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { HttpError, requestJson } from '../../shared/http';
import { explain } from '../collection/api';
import { Icon } from '../../shared/Icon';
import { Choices } from '../ListTools';
import { RestorePanel } from './RestorePanel';

interface ExportFile {
  name: string;
  bytes: number;
  createdAt: string;
  sha256: string | null;
  complete: boolean;
}

const base = '/gestion/api/exports';

const size = (bytes: number) =>
  bytes >= 1048576 ? `${(bytes / 1048576).toLocaleString('fr-CH', { maximumFractionDigits: 1 })} Mo` : `${Math.max(1, Math.round(bytes / 1024))} Ko`;
const when = (iso: string) => new Date(iso).toLocaleString('fr-CH', { dateStyle: 'long', timeStyle: 'short' });

/** Plus › Sauvegarde : export complet chiffré, téléchargement, suppression ; restauration contrôlée depuis l'administration. */
export function SauvegardePage() {
  const [exports, setExports] = useState<ExportFile[] | null>(null);
  const [tab, setTab] = useState<'exporter' | 'restaurer'>(() => (new URLSearchParams(location.search).get('onglet') === 'restaurer' ? 'restaurer' : 'exporter'));
  const [min, setMin] = useState(12);
  const [password, setPassword] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [deleting, setDeleting] = useState<string | null>(null);
  /** Photos référencées mais absentes : l'export complet est refusé, un export marqué incomplet reste possible. */
  const [missing, setMissing] = useState<string[] | null>(null);
  const [allowIncomplete, setAllowIncomplete] = useState(false);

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
      const r = await requestJson<{ export: ExportFile; missing: string[] }>('POST', base, {
        password,
        password_confirmation: confirmation,
        allow_incomplete: allowIncomplete,
      });
      setPassword('');
      setConfirmation('');
      setMissing(null);
      setAllowIncomplete(false);
      setDone(
        r.export.complete
          ? `Export vérifié (${size(r.export.bytes)}). Téléchargez-le et gardez-en une copie hors de l’hébergement, avec le mot de passe noté à part.`
          : `Export INCOMPLET créé (${size(r.export.bytes)}) : ${r.missing.length} photo(s) manquent. Il est marqué comme tel et ne remplace pas une sauvegarde complète.`,
      );
      load();
    } catch (err) {
      if (err instanceof HttpError && Array.isArray(err.body.missing)) setMissing(err.body.missing as string[]);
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
    <section aria-labelledby="sauvegarde-titre" className="settings sauvegarde">
      <h1 id="sauvegarde-titre" className="card-title">Mes <span>sauvegardes</span></h1>
      <div className="reviews-tabs backup-tabs">
        <Choices
          label="Rubrique"
          value={tab}
          options={[
            { key: 'exporter', label: 'Exporter' },
            { key: 'restaurer', label: 'Restaurer' },
          ]}
          onChange={(t) => {
            setTab(t);
            history.replaceState(history.state, '', t === 'restaurer' ? '?onglet=restaurer' : location.pathname);
          }}
        />
      </div>
      {error && (
        <p className="error" role="alert">
          {error}
        </p>
      )}
      {tab === 'restaurer' ? (
        <RestorePanel exports={exports ?? []} onDone={load} />
      ) : (
        <>
          {done && (
            <p className="success" role="status">
              {done}
            </p>
          )}
          <section className="offer-card backup-main" aria-labelledby="export-titre">
            <div className="backup-head">
              <Icon name="backup" className="settings-icon" />
              <h2 id="export-titre">Exporter toute la collection</h2>
            </div>
            <p className="muted">Fiches, photos, évaluations, achats et historique des imports. Archive ZIP chiffrée AES-256.</p>
            <form onSubmit={(e) => void create(e)} className="export-form">
              <label className="field">
                <span>Mot de passe de l’export ({min} caractères au moins)</span>
                <input type="password" autoComplete="new-password" minLength={min} required value={password} onChange={(e) => setPassword(e.target.value)} />
              </label>
              <label className="field">
                <span>Confirmer le mot de passe</span>
                <input type="password" autoComplete="new-password" minLength={min} required value={confirmation} onChange={(e) => setConfirmation(e.target.value)} />
              </label>
              <p className="small backup-warning">Notez ce mot de passe à part : sans lui, l’export est illisible et personne ne peut le retrouver.</p>
              {missing && (
                <div className="export-missing" role="alert">
                  <p>
                    {missing.length} photo(s) référencée(s) par la collection sont absentes de l’hébergement : un export complet est impossible. Rétablissez-les
                    (ou retirez-les des fiches), ou créez un export marqué incomplet, qui ne pourra pas servir à restaurer.
                  </p>
                  <ul>
                    {missing.slice(0, 10).map((m) => (
                      <li key={m}>
                        <code>{m}</code>
                      </li>
                    ))}
                    {missing.length > 10 && <li>… et {missing.length - 10} autre(s)</li>}
                  </ul>
                  <label className="check">
                    <input type="checkbox" checked={allowIncomplete} onChange={(e) => setAllowIncomplete(e.target.checked)} />
                    Créer quand même un export marqué « incomplet »
                  </label>
                </div>
              )}
              <button className="btn btn-primary ia-wide" type="submit" disabled={busy}>
                {busy ? 'Export et vérification en cours…' : 'Créer l’export'}
              </button>
            </form>
            <details>
              <summary>Contenu de l’export</summary>
              <p className="muted">
                Fiches, photos et visuels, notes et évaluations personnelles, achats, sources, historique des imports, avec un tableur lisible et les
                empreintes de contrôle. Il ne contient ni votre mot de passe de connexion, ni vos clés d’accès, ni les liens des invités.
              </p>
            </details>
          </section>

          <section aria-labelledby="exports-titre">
            <h2 id="exports-titre">Exports sur l’hébergement</h2>
            {exports === null ? (
              <p className="muted">Chargement…</p>
            ) : exports.length === 0 ? (
              <p className="muted">Aucun export pour l’instant.</p>
            ) : (
              <ul className="card-list export-list">
                {exports.map((f) => (
                  <li key={f.name} className="offer-card">
                    <h3>{when(f.createdAt)}</h3>
                    <div className="reference-head">
                      <span className={f.complete ? 'guest-state ok' : 'guest-state'}>{f.complete ? 'Complet' : 'Incomplet, ne sert pas à restaurer'}</span>
                      <span className="muted small">{size(f.bytes)}</span>
                    </div>
                    {f.sha256 && (
                      <details>
                        <summary>Empreinte SHA-256</summary>
                        <code className="backup-hash">{f.sha256}</code>
                      </details>
                    )}
                    <div className="export-actions">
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
                        <button className="link-button danger-link" type="button" onClick={() => setDeleting(f.name)} aria-label={`Supprimer l’export du ${when(f.createdAt)}`}>
                          Supprimer
                        </button>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>
          <details className="offer-card advice-more">
            <summary>Comment ouvrir une sauvegarde ?</summary>
            <p>
              L’explorateur de Windows et l’utilitaire d’archive de macOS ne savent pas ouvrir un ZIP chiffré AES-256. Utilisez 7-Zip (Windows) ou Keka (Mac), puis
              saisissez le mot de passe de l’export.
            </p>
          </details>
        </>
      )}
    </section>
  );
}
