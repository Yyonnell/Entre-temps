import { EventsPanel } from './degustations/EventsPanel';

/**
 * « Dégustations invitées » (mandat du 28.12, auparavant « organisées ») : les soirées avec des invités. Mes
 * dégustations et Avis des invités s'ouvrent depuis l'accueil de la gestion, sans raccourci en double ici.
 */
export function DegustationsPage() {
  return (
    <section aria-labelledby="degustations-titre" className="plus">
      <h1 id="degustations-titre">Dégustations invitées</h1>
      <EventsPanel />
    </section>
  );
}
