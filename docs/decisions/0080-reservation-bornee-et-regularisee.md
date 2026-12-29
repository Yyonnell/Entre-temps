# 0080 — Budget de l'IA : réservation bornée, puis régularisée

Statut : acceptée par Lionel le 29.12 (« Budget ok »), plafond de CHF 5 par mois inchangé. Remplace le calcul de 0065 et la règle « jamais abaissée sans facture » de 0028 pour l'API Gemini.

1. **Entrée bornée.** `GeminiApiProvider::guard()` refuse, avant tout appel, plus de 60 000 octets de texte (consignes et structure comprises) ou plus de deux images. Un jeton couvre au moins un octet ; chaque image est comptée 10 000 jetons, bien plus que sa taille réelle. La sortie reste comptée à la limite absolue du modèle, réflexion comprise. Réservation : CHF 0.148 au lieu de 0.451.
2. **Régularisation.** Après une réponse complète ou coupée, avec un relevé d'entrée et de sortie dont le total concorde, la réservation est ramenée au coût mesuré majoré de moitié : une écriture `ajustement` au registre, qui reste en ajout seul, une fois par appel, dans le mois de la réservation, tableau de bord compris.

Garde-fous : issue incertaine, blocage, relevé absent ou incohérent gardent toute la réservation. Un coût mesuré au-dessus de la borne coupe l'IA. Le plafond se vérifie toujours avant l'appel, sous verrou, avec la réservation entière.

Limite connue : le relevé du fournisseur n'a pas encore été comparé à une facture. Le plafond posé par Lionel chez Google reste la seconde barrière ; à comparer après le premier mois.
