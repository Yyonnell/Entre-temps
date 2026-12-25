/** Clés d'accès de l'administration : conversions communes (shared/webauthn) et messages propres. */
export * from '../shared/webauthn';
import { webauthnSupported } from '../shared/webauthn';

export function passkeysSupported(): boolean {
  return webauthnSupported();
}

/** Message lisible pour une erreur du navigateur (annulation, délai, clé absente). */
export function browserErrorMessage(error: unknown): string {
  if (error instanceof DOMException) {
    if (error.name === 'NotAllowedError') return 'Opération annulée ou délai dépassé.';
    if (error.name === 'InvalidStateError') return 'Cette clé est déjà inscrite sur cet appareil.';
    if (error.name === 'SecurityError') return 'Les clés d’accès exigent une connexion sécurisée (HTTPS) sur le bon domaine.';
  }
  return 'La clé d’accès n’a pas pu être utilisée. Réessayez.';
}
