import { EventsPanel } from './degustations/EventsPanel';

/**
 * « Dégustations organisées » (libellé officiel depuis le 31.12, décision 0090) : les soirées avec des invités. Mes
 * dégustations et Avis des invités s'ouvrent depuis l'accueil de la gestion, sans raccourci en double ici.
 */
export function DegustationsPage() {
  return (
    <section aria-labelledby="degustations-titre" className="plus">
      <h1 id="degustations-titre" className="card-title">Dégustations <span>organisées</span></h1>
      <EventsPanel />
    </section>
  );
}
