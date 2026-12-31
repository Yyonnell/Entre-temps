import { HttpError, requestJson } from '../../shared/http';
import type { GroupResults, Sheet } from '../../shared/tasting';

export type Mode = 'classique' | 'aveugle' | 'progressive';
export type Status = 'brouillon' | 'en_cours' | 'terminee';

export interface EventSummary {
  id: string;
  title: string;
  held_on: string | null;
  theme: string | null;
  level: string | null;
  mode: Mode;
  status: Status;
  notes: string | null;
  /** Création de la fiche : départage la liste, jamais montrée comme date prévue. */
  created_at?: string | null;
  bottles?: number;
  /** Personnes venues, sans les invitations encore jamais ouvertes. */
  participants?: number;
}

export interface EventItem {
  item: number;
  position: number;
  name: string;
  bottle: string | null;
  category: string | null;
  thumb: string | null;
  finished: boolean | null;
  revealed: boolean;
  /** Appréciations des invités (lot 6e-2), sans nom ; distinctes des évaluations des hôtes. */
  results: GroupResults & { comments: string[] };
  /** Participants qui en ont fini avec ce verre : avis donné, ou verre non goûté. */
  answered: number;
}

export interface Person {
  id: number;
  name: string;
  account: boolean;
  guest: string | null;
  joined: boolean;
  open: boolean;
}

export interface GuestChoice {
  id: string;
  name: string;
  /** Profil gustatif actif et partagé avec les hôtes. */
  profile: boolean;
}

export type HostedEvent = EventSummary & { items: EventItem[]; participants: number; link_active: boolean; access_open: boolean; people: Person[]; /** Verre en cours. */ current: number | null; /** Sa fiche, dévoilé ou non. */ sheet: Sheet | null; /** Les invités voient les résultats du groupe. */ results_shown: boolean; axes: { key: string; label: string }[] };

export interface BottleChoice {
  id: string;
  name: string;
  category: string | null;
  thumb: string | null;
}

export interface EventsState {
  events: EventSummary[];
  available: BottleChoice[];
  /** Catégories ayant au moins une référence disponible. */
  categories: { key: string; label: string; count: number }[];
  levels: string[];
  max_bottles: number;
  guests: GuestChoice[];
}

/** Exécute une écriture, garde l'événement rendu, dit si elle a réussi. */
export type Run = (action: () => Promise<{ event?: HostedEvent }>) => Promise<boolean>;

export const base = '/gestion/api/degustations';
export const MODE_LABELS: Record<Mode, string> = { classique: 'Classique', aveugle: 'À l’aveugle', progressive: 'À l’aveugle, révélation dans l’ordre' };
export const STATUS_LABELS: Record<Status, string> = { brouillon: 'Brouillon', en_cours: 'En cours', terminee: 'Terminée' };
export const LEVEL_LABELS: Record<string, string> = { initiation: 'Initiation', amateur: 'Amateur', connaisseur: 'Connaisseur', expert: 'Expert' };

export const eventDate = (d: string | null) => (d ? new Date(`${d}T12:00:00`).toLocaleDateString('fr-CH') : 'sans date');

export const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

export const explain = (e: unknown) => {
  const errors = e instanceof HttpError ? (e.body.errors as Record<string, string[]> | undefined) : undefined;
  return Object.values(errors ?? {})[0]?.[0] ?? 'Action impossible. Réessayez.';
};

export type Infos = Pick<EventSummary, 'title' | 'held_on' | 'theme' | 'level' | 'mode' | 'notes'>;

/** Réglages d'une dégustation, seuls champs que sa mise à jour reçoit. */
export const infosOf = (e: EventSummary | null): Infos => ({
  title: e?.title ?? '',
  held_on: e?.held_on ?? null,
  theme: e?.theme ?? null,
  level: e?.level ?? null,
  mode: e?.mode ?? 'classique',
  notes: e?.notes ?? null,
});

export const updateEvent = (e: EventSummary, patch: Partial<Infos & { status: Status }>) =>
  requestJson<{ event: HostedEvent }>('PUT', `${base}/${e.id}`, { ...infosOf(e), status: e.status, ...patch });
