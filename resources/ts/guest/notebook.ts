import { HttpError, requestJson } from '../shared/http';
import { credentialToJSON, creationOptionsFromJSON, requestOptionsFromJSON, type CreationOptionsJSON, type RequestOptionsJSON } from '../shared/webauthn';

/** Identité invitée de Mon carnet (lot 3b). Aucune donnée n'est gardée sur l'appareil. */
export interface DeviceKey {
  id: string;
  name: string;
  createdAt: string | null;
  lastUsedAt: string | null;
}

export type Identity = { identified: false } | { identified: true; email: string; devices: DeviceKey[] };

const base = '/api/card/moi';

export const notebookApi = {
  me: () => requestJson<Identity>('GET', base),
  requestLink: (email: string) => requestJson<{ ok: true }>('POST', `${base}/lien`, { email }),
  consume: (token: string) => requestJson<Identity>('POST', `${base}/connexion`, { token }),
  leave: () => requestJson('DELETE', `${base}/session`),
  closeOthers: () => requestJson<{ closedSessions: number }>('POST', `${base}/sessions/fermeture`),
  erase: () => requestJson('DELETE', base),
  removeDevice: (id: string) => requestJson<{ closedSessions: number }>('DELETE', `${base}/cles/${id}`),

  async addDevice(name: string): Promise<DeviceKey> {
    const { options } = await requestJson<{ options: CreationOptionsJSON }>('POST', `${base}/cles/options`);
    const credential = (await navigator.credentials.create({ publicKey: creationOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('', 'NotAllowedError');
    const r = await requestJson<{ passkey: DeviceKey }>('POST', `${base}/cles`, { name, credential: credentialToJSON(credential) });
    return r.passkey;
  },

  async loginWithDevice(): Promise<Identity> {
    const { options } = await requestJson<{ options: RequestOptionsJSON }>('POST', `${base}/cles/connexion/options`);
    const credential = (await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('', 'NotAllowedError');
    return requestJson<Identity>('POST', `${base}/cles/connexion`, { credential: credentialToJSON(credential) });
  },
};

/** Message lisible pour l'invité ; jamais de détail technique. */
export function notebookError(e: unknown): string {
  if (e instanceof DOMException) {
    if (e.name === 'NotAllowedError') return 'Opération annulée ou délai dépassé.';
    if (e.name === 'InvalidStateError') return 'Cet appareil est déjà reconnu.';
    return 'La reconnaissance de cet appareil n’est pas possible ici.';
  }
  if (e instanceof HttpError) {
    if (e.status === 422) {
      const errors = e.body.errors as Record<string, string[]> | undefined;
      return errors ? (Object.values(errors)[0]?.[0] ?? 'Valeur invalide.') : 'Valeur invalide.';
    }
    if (e.status === 429) return 'Trop de demandes. Réessayez dans quelques minutes.';
    if (e.status === 503) return 'L’envoi d’e-mails est momentanément indisponible. Réessayez plus tard.';
    if (e.status === 401) return 'Votre identification a expiré. Demandez un nouveau lien.';
  }
  return 'L’action a échoué. Réessayez.';
}
