import sommelier from '../../../config/sommelier.json';

/**
 * Nom d'affichage du sommelier (décision 0096), écrit une seule fois dans `config/sommelier.json` pour les écrans et le serveur.
 * Il signe les écrans du sommelier. Ce qui vient réellement de l'IA est toujours dit comme tel ; un calcul ne l'est jamais.
 */
export const CHARLES = sommelier.name;
export const CHARLES_TITLE = sommelier.title;
