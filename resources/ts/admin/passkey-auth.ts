/**
 * Pages Blade de connexion et de confirmation : bouton « clé d'accès ».
 * Chargé uniquement sur ces pages de l'administration (jamais par la carte).
 */
import { requestJson, HttpError } from '../shared/http';
import { browserErrorMessage, credentialToJSON, passkeysSupported, requestOptionsFromJSON, type RequestOptionsJSON } from './webauthn';

async function run(button: HTMLButtonElement, output: HTMLElement | null): Promise<void> {
  const optionsUrl = button.dataset.options!;
  const verifyUrl = button.dataset.verify!;
  if (output) output.textContent = '';
  button.disabled = true;

  try {
    const { options } = await requestJson<{ options: RequestOptionsJSON }>('GET', optionsUrl);
    const credential = (await navigator.credentials.get({ publicKey: requestOptionsFromJSON(options) })) as PublicKeyCredential | null;
    if (!credential) throw new DOMException('Aucune clé', 'NotAllowedError');
    const { redirect } = await requestJson<{ redirect: string }>('POST', verifyUrl, { credential: credentialToJSON(credential) });
    window.location.assign(redirect);
  } catch (error) {
    if (output) {
      if (error instanceof HttpError && error.status === 429) output.textContent = 'Trop de tentatives. Patientez une minute.';
      else if (error instanceof HttpError) output.textContent = 'Clé d’accès non reconnue ou refusée.';
      else output.textContent = browserErrorMessage(error);
    }
    button.disabled = false;
  }
}

for (const button of document.querySelectorAll<HTMLButtonElement>('[data-passkey]')) {
  const block = button.closest<HTMLElement>('[data-passkey-block]');
  if (!passkeysSupported()) continue;
  block?.removeAttribute('hidden');
  const output = block?.querySelector<HTMLElement>('[data-passkey-error]') ?? null;
  button.addEventListener('click', () => void run(button, output));
}
