# Cahier des charges — Carte privée des spiritueux

**Version 0.30 — 2 janvier 2027**  
**Porteur du projet : Lionel Emery**  
Nom de l'application : **L’Entre-Temps — L’harmonie des sens**.  
Statut : référentiel fonctionnel en cours de développement. Évolution v0.16 validée : connexion biométrique par passkey et carnet de dégustation individuel des invités.

**Évolutions v0.17 (mandat validé par Lionel le 26.12.2026, décisions du 25 et du 26.12) :**
- les invités sont tutoyés ;
- connexion des invités à Mon carnet par e-mail et mot de passe choisi, sans passkey invité ;
- gestion en quatre rubriques : Collection, Dégustations, Mon sommelier, Paramètres ;
- aide au choix simplifiée ; mots-clés distinguant synonymes et associations ;
- photo comme parcours principal d'ajout ; détourage local sans service payant ;
- profils aromatiques par catégorie ; dégustations organisées avec révélation progressive ;
- actions qualité avec estimation du coût ; plafonds IA par usage ;
- IA interchangeable, application utilisable sans abonnement IA particulier.

**Évolutions v0.18 (mandat groupé du 27.12.2026 après l'essai sur TEST, confirmé par Lionel) :**
- « Me conseiller » : préférences aromatiques visuelles et compactes, tous les axes visibles d'office ; tolérance légèrement élargie (références proches en complément) ;
- fiches : détails techniques visibles d'emblée (annule le repli v0.17) ;
- gestion : accueil visuel en tuiles ; « Mes dégustations » (personnelles) distinctes des dégustations organisées ;
- évaluation rapide : plaisir global sur 100, appréciations positives et négatives sous forme de tags, qualité-prix, intention de racheter ; exploitées localement par le profil et les conseils.

**Évolutions v0.19 (mandat lot 8 du 27.12.2026 après l'essai sur TEST, confirmé par Lionel, dont la visibilité par défaut à la création et le principe d'un second compte de gestion) :**
- gestion sur smartphone : barre fixe (Accueil, Collection, Dégustations, Sommelier, Plus), accès rapides de l'accueil, Collection allégée, comptes invités dans Paramètres ;
- formulaire Ajouter : photo et identification en tête, sections repliables ; nouvelle bouteille visible sur la carte par défaut à la création (annule la règle « jamais publiée automatiquement » du 20.12) ;
- deux hôtes, une même collection : comptes individuels, données personnelles par auteur, « L'avis des hôtes » sur la carte ;
- statistiques visuelles en quatre onglets.

**Évolutions v0.20 (mandats du 27.12.2026 après l'essai du lot 8 sur TEST, validés par Lionel : ergonomie, préparation de l'IA, précisions finales ; arbitrages du 27.12 à 14h10) :**
- accueil de la gestion : quatre grandes tuiles (Collection, Ajouter une bouteille, Mes dégustations, Mon sommelier) puis liens compacts (Statistiques, Dégustations organisées, Avis des invités, Carte invités, Contrôle qualité, Paramètres) ; plus de « dernières fiches consultées » ni de « dernières dégustations » à l'accueil (annule ce point de la v0.19) ; la recherche rapide reste ;
- fiche de gestion : Évaluer, Modifier et une seule action de statut sous l'identification ; favori près du nom ; intention de racheter saisie dans Évaluer ; notes générales repliées ; contrôle qualité en bas ; confirmation avant de quitter une saisie non enregistrée ; recherche, onglet et position retrouvés ;
- ajout et médias, Mon sommelier en trois entrées, cohérence transversale, installation de l'espace de gestion sur l'écran d'accueil (PWA) ;
- IA préparée mais fermée : adaptateur Gemini à l'usage en premier candidat, moteur remplaçable, plafond cible de CHF 5 par mois modifiable, arrêt avant dépassement ; ajout intelligent, Mon sommelier, Me conseiller, achats, qualité avec moteur simulé ; aucune clé, aucun appel facturable ni dépense sans accord distinct ;
- Mon carnet : connexion par e-mail et mot de passe choisi, sans passkey invité (décision du 25.12 maintenue ; le lien e-mail de 15 minutes n'est pas retenu) ;
- aucun nouveau filtre personnel, aucune action groupée supplémentaire, aucun historique des modifications.

**Évolutions v0.23 (retours TEST de Lionel du 28.12.2026, issue 26, commentaire 8162655392) :**
- comparateur à emplacements numérotés, « Me conseiller » dans son profil ou vers d'autres horizons, accueil du carnet sans doublon, mot de passe changé sans ressaisie juste après une connexion (décision 0066) ;
- verres d'une dégustation organisée notés dans le carnet, « À évaluer » s'ils sont sans avis, complétés plus tard sans doublon ; intensités perçues facultatives, sur les axes des fiches, pour les invités et les hôtes (décision 0067) ;
- préparation d'une dégustation en quatre étapes avec brouillon enregistré, ordre par glisser-déposer ou au clavier, tableau de bord selon l'état, duplication sans rien reprendre de la soirée (décision 0068) ;
- dégustation en direct : étape choisie par l'hôte et suivie par les invités, bouteille en cours, révélation et résultats commandés par l'hôte, bilan individuel et collectif (décision 0069).

**Évolutions v0.26 (retours de Lionel du 30.12.2026, issue 26) :**
- Invités : intensités saisies sur des échelles horizontales ; « Mon profil gustatif » par type de spiritueux ; « Me conseiller » dans son profil, ailleurs ou sans profil ; plus d'ajout à la main au carnet pendant une dégustation qui le remplit d'elle-même ; photos du comparateur allégées (décision 0082).
- Conseils aux invités et aux hôtes, avec ou sans IA, et parcours selon les profils : fondés sur les goûts pour le type de spiritueux en jeu ; à défaut d'avis suffisants, profil général à titre indicatif, en le disant (décision 0083).
- Ajouter une bouteille : la recherche vise la fiche entière (histoire, dégustation, familles, style, mots-clés), en synthèses courtes tenues par un passage lu ; elle dit ce qui manque ou se contredit et peut être relancée sur ces seuls champs ; la photo de face est détourée et rognée d'office, sans confirmation propre (décision 0084).
- Analyser une offre : la bouteille est cherchée sur des sites, puis son prix est comparé, pour 70 cl, à des prix suisses datés et sourcés ; un seul résultat distingue l'intérêt pour les goûts de celui du prix. Demander une suggestion : le budget est un plafond, vérifié sur un prix trouvé avant qu'une bouteille soit proposée (décision 0085).

**Évolutions v0.27 (retours et refontes validés par Lionel le 31.12.2026, issue 26) :**
- Analyser une offre : présentation en carte d'identité, recommandation, prix en trois colonnes et échelles ; faits lus sur les pages gardés même si l'IA refuse (décision 0086). Suggestions en cartes, « Compléter ma collection », « Analyse de mes goûts », ajout direct à la liste d'envies (décision 0087).
- Ajouter une bouteille en trois étapes : photo, recherche, fiche (décision 0088). Une saisie incomplète qui peut désigner une bouteille déjà présente demande confirmation (décision 0091).
- Carte des invités : conseils compacts, une carte par soirée, « Mes évaluations » d'une même bouteille, réglages groupés, lien de mot de passe valable 24 heures (décision 0089).
- Gestion : mêmes listes, recherche, filtres et menus partout ; « Dégustations organisées » remplace « Dégustations invitées » (décision 0090). Une fiche ouverte depuis une page y ramène, telle qu'on l'a laissée (décision 0091).
- Action protégée : la confirmation d'identité se fait sur place, puis l'action demandée reprend seule, une fois (décision 0091).
- Après ce lot : priorité à la stabilisation, pas à de nouvelles fonctions.

**Évolutions v0.30 (stabilisation après la recette de Lionel des 1er et 2 janvier 2027, issue 26) ; elles prévalent sur les dispositions plus anciennes de ce document :**
- Ajout par photos : un fait écrit en toutes lettres sur l'étiquette est confirmé par elle, distinct de « vérifié par l'hôte » ; les deux étiquettes sont lues entièrement (décision 0104).
- Photo du producteur ou d'une source citée, proposée si le détourage échoue, pour cette édition exacte et sous réserve des droits ; originaux gardés, contre-étiquette comprise, en privé (décision 0105).
- Dégustation organisée dans une fenêtre du carnet, « Terminer la dégustation » au dernier verre, pages ouvertes en haut, comparateur qui dit quand il ne peut pas conclure (décision 0106).

**Évolutions v0.29 (direction artistique transmise par Lionel le 01.01.2027, décisions dans l'issue 26) ; elles prévalent sur les libellés et les dispositions plus anciens de ce document, sans changer moteurs, droits, plafonds ni protections :**
- Carte et carnet : saisie « Ma dégustation » dans sa propre page, un verre à la fois pendant une soirée, profil en huit jauges réglables sur place ; « Me conseiller » en un formulaire puis un seul bouton ; résultat d'une offre dans l'ordre bouteille, avis, goûts, collection, prix, sources (décision 0097).
- Liste d'envies : cartes courtes et une page par envie, ajout par photo, nom ou lien, informations trouvées gardées puis reprises dans la fiche ; niveaux de goût réglables par chaque hôte, par type (décision 0098).
- Évaluation des hôtes : huit intensités visibles d'emblée, détail sur 20 facultatif (décision 0099).
- IA : historique des coûts sur six mois, mesuré et engagé distingués (décision 0100) ; contrôle qualité estimé puis lancé en un geste (décision 0101).
- Type d'alcool ou sous-catégorie absents : proposés par Charles, créés seulement par l'hôte ; paramètres en sous-pages (décision 0102).
- Accès à la carte : un seul accès principal, renouvelable ; les anciens accès restent ouverts jusqu'à un geste de l'hôte (décision 0103).
- Le dossier graphique n'est pas dans le dépôt.

**Évolutions v0.28 (demandes validées par Lionel le 31.12.2026 à midi, issue 26) ; elles prévalent sur les libellés plus anciens de ce document :**
- Ajouter une bouteille : pages mieux reconnues, fiche mieux remplie, photo toujours entière (décision 0092).
- Conseils d'achat : une offre en un geste, conditionnements en options, prix par bouteille seulement pour un lot attesté ; deux demandes à l'IA au plus par offre ; à défaut de photo dans la collection, celle du marchand en copie privée de 24 heures (décision 0093).
- Mon carnet : une appréciation enregistrée et un profil actif sont visibles des hôtes, sans effet sur ce qui était privé avant ; accueil et profil simplifiés (décision 0094).
- Gestion : « Ma carte » pour consulter, « Gérer mes bouteilles » pour modifier ; fiches complètes avec accord aux goûts et bouteilles similaires, calculés sans IA ; dégustations triées par état ; statistiques par type (décision 0095).
- Le sommelier s'appelle Charles ; « L'analyse de Charles » dans Mes goûts et dans Mon carnet ; analyse approfondie à la demande, gardée par type et relue face aux avis (décision 0096).
- Après ce lot : stabilisation.

**Évolutions v0.25 (retours de Lionel du 29.12.2026 au matin, issue 26) :**
- Conseils d'achat : un nom ou le lien public de n'importe quel marchand suffit ; un seul geste reconnaît la bouteille et donne un avis complet ; aucune panne de lecture ne bloque l'hôte ; « Selon mes goûts » ou « Découvrir autre chose » pour une suggestion (décision 0074).
- Me conseiller : « Demander au sommelier IA » en fin de critères, qui suit tous les critères choisis ; une seule liste de bouteilles ; bouton « en pause » plutôt qu'absent pour un hôte (décision 0075).
- Dégustations : les verres dévoilés entrent dans Mon carnet dès le début, comme « prévus », jamais comptés comme goûtés à tort ; catégorie stricte pour composer un parcours (décision 0076).
- Page IA : un interrupteur, l'état et son motif, un tableau de bord des coûts et des appels ; sur TEST, l'IA reste ouverte pour l'hôte qui l'a acceptée jusqu'à ce qu'il l'éteigne ; les demandes se traitent dans la fiche, l'ajout en série et le contrôle qualité (décision 0077).
- Ajouter une bouteille : photo de face, contre-étiquette facultative, une analyse qui préremplit toute la fiche avec l'origine de chaque valeur et une anecdote seulement si elle est écrite, détourage vu avant l'enregistrement ; aucune recherche sur Internet, mais une page collée peut servir de source (décision 0078).
- Recherche sur plusieurs sites (Tavily, formule gratuite, choix de Lionel du 29.12, TEST seulement) : après les deux photos, l'application cherche le nom de la bouteille, lit elle-même trois pages au plus et complète les champs vides, chacun avec sa source ; ni l'étiquette ni une saisie ne sont remplacées (décision 0079).
- Budget de l'IA : chaque appel réserve au plus CHF 0.15, puis garde son coût mesuré et une marge de moitié ; plafond de CHF 5 par mois inchangé (décision 0080).
- IA de la carte pour les invités : choix séparé d'un hôte, fermé par défaut, TEST seulement ; suggestions sans IA toujours affichées d'abord ; envie, choix et goûts envoyés sans nom, e-mail, avis ni dates (décision 0081). Remplace le moteur simulé et l'interdiction d'envoi des goûts prévus jusqu'ici.

**Évolutions v0.24 (mandats du 29.12.2026 après l'essai de la version 461ffd7 sur TEST) :**
- « Me conseiller » : un seul champ « Ton envie », suggestions locales immédiates, « Demander au sommelier IA » sur demande et seulement si le moteur réel peut répondre (décision 0070) ;
- IA : état unique avec motif et chemin vers le réglage, coûts réservés et mesurés, réponses validées reprises sans nouvel appel ;
- textes d'aide allégés, filtres de « Mes dégustations » sur une ligne ;
- Conseils d'achat : offre analysée par son nom seul, un lien QoQa ou une capture, valeurs lues, estimées et inconnues distinguées ; idées de bouteilles par l'IA, sans prix (décision 0071) ;
- statistiques : vue d'ensemble dans « Ma collection », anneau, radar et évolution ; montants en CHF toujours sur une ligne (décision 0072) ;
- évaluations inachevées gardées et reprises, jamais publiées avant « Enregistrer » (décision 0073).

**Évolutions v0.22 (mandat groupé du 28.12.2026, après retour sur TEST) :**
- barre fixe des invités (La carte, Comparer, Me conseiller, Mon carnet), Mon carnet en tuiles avec réglages à part, bandeau de compte facultatif, installation de la carte sur l'écran d'accueil (décision 0057) ;
- style commun de tous les e-mails et aperçus sur TEST (décision 0058) ;
- lecteur de QR intégré pour rejoindre une dégustation (décision 0059) ;
- niveaux du profil gustatif visibles et modifiables le temps d'une recherche dans « Me conseiller » (décision 0060) ;
- inscription immédiate, sans confirmation d'e-mail ; profil gustatif actif et partagé avec les hôtes par défaut, réglable par l'invité (décision 0061, accord de Lionel du 28.12) ;
- dégustation ouverte par un seul scan, sans compte ni accès à la carte, accès révocable pour tous ou par personne, invités choisis par l'hôte à la création (facultatif) (décision 0062, accord de Lionel du 28.12) ;
- parcours composé à la main ou à partir d'une proposition, avec ou sans les profils partagés des invités, sans IA réelle (décision 0063, accord de Lionel du 28.12).
- API Gemini utilisable sur TEST seulement, après activation par l'hôte (décision 0065, accord de Lionel du 28.12) : plafond absolu de CHF 5 par mois, coût maximal réservé avant chaque appel ; envoi seulement pendant une recette ouverte par un hôte, pour ses propres demandes et ses propres données, jamais celles des invités ; lecture d'étiquette, champs vides des fiches, conseil aux invités, avis sur une envie, parcours et lecture du profil. Recherche sur le web et PRODUCTION toujours fermées.

**Évolutions v0.21 (mandats du 28.12.2026 confirmés par Lionel : retouches ergonomiques) :**
- fiche de gestion : trois actions sur une ligne ; ordre En bref, Mes évaluations (avis de l'autre hôte inclus), Achats, Notes générales, Contrôle qualité, Suppression définitive ; photo et classement réglés dans « Modifier » ; estimation de prix de marché ni affichée ni saisie (données conservées) ;
- noms de bouteilles coupés aux espaces et traits d'union seulement, sur la carte et dans la gestion ;
- ajout : barre basse compacte sur une ligne, autres actions dans « … » ;
- Conseils d'achat : deux boutons côte à côte ; offre analysée depuis un champ unique (nom ou adresse, jamais consultée) avec synthèse courte ;
- « Dégustations organisées » : même libellé dans toute la gestion depuis la v0.27 ; retour « Espace de gestion » sur les écrans ouverts depuis l'accueil ;
- invités sans compte : dégustations, évaluations et favoris gardés sur l'appareil ; avis envoyé anonymement aux hôtes sur geste explicite ; inscription en quatre champs et rattachement automatique (option B) ;
- QR du bar affiché en grand sans nouvelle confirmation, dans une session administrateur avec second facteur ; « Accès et QR » retiré de Paramètres (doublon de Carte invités).

Les passages modifiés portent la mention « (v0.17) », « (v0.18) », « (v0.19) », « (v0.20) », « (v0.21) », « (v0.22) » ou « (v0.23) ». Le découpage en lots figure au §10.

## 1. Vision et objectifs

Créer le prolongement numérique d'un bar privé, pour une collection personnelle d'environ 80 bouteilles de spiritueux. L'application doit remplir deux fonctions centrales :

1. Pour les invités : une carte attractive et immédiatement consultable, permettant de connaître les bouteilles disponibles, d'explorer leurs caractéristiques et de choisir selon ses préférences.
2. Pour Lionel : un outil rapide de gestion de sa collection, d'enrichissement des fiches et de conservation de ses évaluations.

L'organisation de dégustations et l'accompagnement par IA sont des compléments, pas le point d'entrée obligatoire. Aucun parcours, compte ou questionnaire ne doit être imposé pour consulter la carte. L'application n'est ni un commerce ni une plateforme ouverte à d'autres collectionneurs.

**Hors périmètre :** suivi des volumes, niveaux de remplissage, quantités restantes, inventaire en centilitres, gestion de stock avancée (seuls les statuts Disponible et Terminée existent), prix cible d'achat, ventes, commandes, paiement, réseau social public, gestion multi-collectionneurs. Différé (v0.17) : nouvelles fonctions ludiques pour les invités.

## 2. Utilisateurs, accès et confidentialité

| Rôle | Accès | Droits |
|---|---|---|
| Visiteur | QR code ou lien vers la carte | Consulter, rechercher, filtrer, demander une suggestion, voir les fiches autorisées. Aucun compte requis. |
| Invité identifié | Accès personnel sécurisé | Mêmes fonctions, plus ses propres notes, commentaires, favoris, historique et éventuelles dégustations organisées. |
| Administrateur (Lionel) | Authentification sécurisée | Gérer toute la collection, les fiches, évaluations personnelles, invités, événements, paramètres, exports et IA. |
| **(v0.19)** Second hôte | Compte de gestion individuel (adresse, mot de passe, TOTP et passkey propres), créé uniquement en console et après accord distinct de Lionel | Même collection commune ; ses propres évaluations, commentaires, favoris, intention de racheter, profil et conseils. Mêmes droits de gestion que Lionel, paramètres, sauvegardes, restauration, IA et comptes invités compris (décision du 27.12). |

- L'accès carte doit ouvrir directement sur la collection, sans écran d'accueil intermédiaire.
- La carte est destinée aux invités adultes de Lionel. Prévoir par défaut un lien non indexé, révocable ; proposer une protection supplémentaire (code d'accès) au choix de Lionel. Le non-référencement ne constitue pas une protection d'accès.
- L'identification des invités n'intervient qu'au moment où ils souhaitent conserver ou retrouver leurs données personnelles. **(v0.17, décision de Lionel du 25.12)** Connexion par adresse e-mail et mot de passe choisi par l'invité ; un lien personnel envoyé par e-mail, à usage unique et à durée limitée, sert à la première identification et à la récupération sur un nouvel appareil. Pas de passkey pour les invités. La carte reste consultable sans identification ; aucune adresse e-mail n'est demandée pour consulter, comparer ou obtenir un conseil ponctuel. La session d'identité invitée ne remplace pas l'autorisation d'accès à la carte privée.
- Lorsque l'invité enregistre une dégustation, un avis ou un commentaire, préciser que Lionel pourra consulter son historique et ses retours ; aucun autre invité ne peut y accéder, même par URL directe ou appel API. Aucun partage public ni classement. Ne pas créer automatiquement un historique à partir de la seule consultation d'une fiche.
- **Accès administrateur :** URL dédiée (/gestion), aucun lien/bouton côté invités. Après une authentification forte réussie, Lionel peut inscrire une ou plusieurs clés d'accès (WebAuthn/passkeys) permettant une connexion avec l'empreinte digitale, Face ID/Touch ID ou Windows Hello selon l'appareil. Exiger la vérification de l'utilisateur ; ne pas stocker de données biométriques. Maintenir le parcours mot de passe + TOTP et les codes de secours ; pas de contournement du second facteur via une session ou une récupération moins sûre. Prévoir liste et révocation des clés, confirmation récente pour leur inscription/suppression, invalidation des sessions compromises. Raccourci installable vers l'espace admin ; aucune obligation d'installation. Le bouton « Vue invités » reste uniquement dans l'administration.
- Les informations personnelles et financières de Lionel restent privées ; aucun prix d'achat ni valeur globale ne doit apparaître dans l'API destinée aux visiteurs, même si l'interface les masque.
- Lionel peut choisir d'afficher ses propres évaluations et/ou commentaires sur la carte, idéalement via deux réglages globaux indépendants (afficher/masquer les notes ; afficher/masquer les commentaires), dans Paramètres. Appliquer à toutes les bouteilles, sans exception ni réglage unitaire. Par défaut : non affichés.
- **(v0.19) Deux hôtes.** Collection, fiches, photos, carte, achats, prix de marché et dégustations organisées sont communs. Évaluations multiples datées, commentaires, favoris, intention de racheter, notes libres, profil et conseils sont propres à chaque hôte, l'auteur étant toujours déduit côté serveur du compte authentifié. Les données historiques restent celles du propriétaire historique, sans perte. L'export tableur (CSV) porte les évaluations, favoris et intentions des deux hôtes. Chaque hôte consulte l'avis de l'autre (évaluations, favori, intention) sans pouvoir le modifier ; les notes libres restent à leur auteur. Aucune moyenne commune par défaut ; une vue « couple » n'est calculée que si elle est explicitement choisie. Aucun partage de passkey ni d'identifiants.
- **(v0.19) « L'avis des hôtes » sur la carte** : chaque hôte règle indépendamment la publication de ses notes, de ses commentaires et de ses favoris, et peut exclure une évaluation précise ; tout est privé par défaut, le choix privé prime, et rien d'historique ni du second hôte n'est publié automatiquement. Les avis publiés sont présentés séparément par hôte, sous son nom affiché, sans moyenne. Jamais d'adresse e-mail, de prix d'achat ni d'autre donnée privée. Les règles de publication et de masquage en dégustation s'appliquent. Ces réglages remplacent, pour chaque hôte, les deux réglages globaux ci-dessus.
- Les avis externes et les descriptions gustatives doivent être identifiés comme tels, distincts des faits techniques ; aucune note externe inventée ou présentée comme vérité objective.

## 3. Expérience des invités : la carte en priorité (P0)

**Registre (v0.17, décision de Lionel du 26.12) :** tous les textes destinés aux invités les tutoient : la carte, Me conseiller, Mon carnet et les e-mails. L'espace de gestion de Lionel garde son registre propre. Le logo ramène à l'accueil : la Carte côté invité, la Collection côté gestion.

### 3.1 Carte et navigation

- Vue mobile en premier, adaptée aussi à tablette et ordinateur.
- Carte de bouteilles comportant photo, nom, catégorie, pays ou région et quelques mots-clés gustatifs ; afficher les données disponibles sans espaces vides inutiles.
- Les catégories principales comprennent whisky, rhum, gin, cognac, armagnac, tequila, mezcal, vodka, autres spiritueux et liqueurs. Catégories et sous-catégories modifiables.
- **Mots-clés (v0.17) :** l'IA propose la catégorie, la sous-catégorie et les mots-clés ; Lionel peut tout modifier à la main. Les mots-clés et leurs équivalences sont gérés automatiquement, en distinguant les **vrais synonymes** (même notion, p. ex. « tourbé » et « peaté »), qui élargissent la recherche, des **associations aromatiques** (notions voisines, p. ex. « fumé » et « tourbé »), qui servent aux suggestions sans être confondues dans les filtres. L'administration globale des catégories, sous-catégories et mots-clés se trouve dans Paramètres › Avancé.
- Recherche rapide insensible à la casse et aux accents, mots partiels ; recherche par nom, marque, distillerie, origine, arômes, caractéristiques, mots-clés et description.
- **UX progressive :** la carte affiche uniquement la recherche, un sélecteur dynamique des catégories présentes dans la collection et un bouton « Affiner ». Les filtres secondaires et les tris sont repliés par défaut, disponibles à la demande, et actualisent les résultats sans validation. Réduire les textes et contrôles redondants afin de montrer les bouteilles rapidement, notamment sur smartphone.
- Filtres combinables : catégorie, origine, degré d'alcool, familles aromatiques, style, âge ou mention sans âge, selon pertinence de la catégorie.
- Tri alphabétique, par catégorie, éventuellement récemment ajoutées ; autres tris selon données réellement disponibles.
- Résultats immédiats ; état vide utile et réinitialisation facile des filtres ; tolérance aux fautes de frappe, synonymes gustatifs et abréviations. Choix galerie (par défaut des invités) ou liste compacte, sans ajouter de menu. Retrouver les dernières fiches consultées.
- Seules les bouteilles disponibles apparaissent sur la carte, dans les résultats et les suggestions des invités. Les bouteilles terminées sont archivées.

### 3.2 Fiche bouteille

La fiche présente :
- photo principale, éventuellement photo de l'étiquette ou de la contre-étiquette ;
- nom exact, marque, expression, distillerie/producteur/embouteilleur si connus ;
- catégorie, sous-catégorie, origine, région, titre alcoométrique, âge/millésime, édition ou batch, maturation et fût, selon données disponibles ;
- descriptif synthétique et lisible, caractère général, profil gustatif (nez, bouche, finale) ;
- signature aromatique (présentation B + C validée) : échelles horizontales compactes pour les axes gustatifs documentés, de très faible à très marqué, complétées par des pictogrammes originaux ambrés pour les familles aromatiques présentes (fruité, boisé, gourmand, épicé, fumé, floral, végétal, minéral, etc.). Les valeurs signalent une intensité perçue, pas une note de qualité. Ne pas inventer de valeur ; masquer/indiquer les inconnues. Identifier les estimations et citer les sources lorsqu'elles sont disponibles. Pas de diagramme radar dans la version initiale ;
- histoire/anecdote courte si pertinente et vérifiable ; encadré « L’histoire de cette bouteille » directement visible après le nez, la bouche et la finale, avant le profil gustatif, sans onglet ni clic supplémentaire, pour les invités comme pour Lionel ; privilégier une histoire de la distillerie, du nom, de la création, d’une édition ou d’une particularité de fabrication ; 2 à 4 phrases, source identifiable, validation par Lionel ; masquer l’encadré si aucune anecdote fiable et intéressante n’est disponible ; aucun récit inventé sur une référence réelle ;
- évaluations externes sourcées, si disponibles, distinctes des données factuelles ; date et échelle d'origine cohérentes ;
- **(v0.18)** les détails techniques sont visibles d'emblée, en présentation compacte ; les sources ont leur propre volet dépliable ;
- notes de Lionel uniquement lorsqu'il autorise leur publication ;
- actions secondaires : enregistrer un favori et, dans la zone d'appréciation en bas de fiche, ajouter explicitement la référence à Mon carnet (« J’ai dégusté »), retrouver ses propres notes, évaluer et commenter facultativement. Une identification est proposée seulement à l'enregistrement ; préserver le brouillon en cas de connexion. Le même enregistrement peut recevoir une note ultérieurement, sans doublon involontaire. Pas de bouton d'avis dédié en haut.
- Navigation directe entre les fiches : balayage horizontal (gauche = suivante, droite = précédente) sur smartphone, flèches précédent/suivant et clavier sur ordinateur, compteur discret de position. Ordre et périmètre exacts des résultats, filtres, classement, favoris, historique ou liste de collection d’origine. Pas de boucle en fin de liste, conserver les filtres et position de la liste au retour ; éviter les déclenchements lors du défilement vertical, du zoom photo et de la saisie d’un avis. Prévenir la perte d’un avis non enregistré.
- Comparateur de 2 à 4 références, accessible depuis les fiches et la carte ou la collection admin : sélection multiple, ajout/retrait/remplacement depuis le comparateur, tableau côte à côte aligné (défilement horizontal sur mobile), arômes, échelles comparables, nez/bouche/finale, synthèse des différences et filtre différences seulement. Retour à la sélection ou à la fiche sans perdre la comparaison. Suggestions de références disponibles aux profils proches ; photo agrandissable. Respect des réglages globaux pour les avis de Lionel. Pas de menu supplémentaire.

Éviter les champs applicables seulement à un type d'alcool lorsqu'ils ne sont pas pertinents. Les valeurs inconnues restent inconnues ; ne pas les déduire arbitrairement.

### 3.3 Assistance au choix (P1)

Un outil « M'aider à choisir » doit partir exclusivement des bouteilles disponibles dans la collection et proposer une sélection limitée, expliquée. Saisie facultative : goûts, envie du moment, catégories, intensité, exclusions (ex. tourbe). Possibilité de recherche en langage naturel, distincte de la recherche classique qui doit fonctionner sans IA.

**UX de l’aide au choix (v0.17) :** afficher directement une saisie libre et le sélecteur de type de spiritueux, puis un seul ensemble « Préférences aromatiques », sans doublon entre filtres principaux et préférences avancées : **(v0.18)** tous les axes sont visibles d'office, sous forme visuelle compacte adaptée au smartphone (cinq niveaux et « peu importe », accessibles au clavier et aux lecteurs d'écran), les trois axes principaux (fruité, douceur, intensité) en tête ; « Plus d’arômes » est supprimé. **(v0.18)** Le classement par proximité est conservé ; des références proches (un niveau d'écart sur chaque préférence d'axe, par exemple fruité 3 pour une envie à 2) sont proposées en complément, derrière les meilleures correspondances ; une donnée inconnue n'est jamais assimilée à une correspondance. Pas de mention de pied de page. Accroche : « Confie-moi tes envies et laisse la magie opérer. » ; pas de phrase d'aide générique au-dessus des résultats. Les envies en langage naturel sont interprétées par l'IA lorsqu'elle est activée ; le classement local sert de repli lorsque l'IA est indisponible ou que son budget est atteint. Les suggestions restent immédiatement visibles et sont actualisées automatiquement ; les critères avancés ne doivent jamais être imposés. Sur ordinateur, préférences et résultats côte à côte ; sur mobile, préférences compactes au-dessus des résultats.

**Échelles gustatives facultatives :** propose des curseurs utilisables indépendamment du texte libre et de la catégorie. Axes initiaux : fruité, boisé, douceur perçue, épices, fumé/tourbé, intensité, complexité et fraîcheur/végétal. Chaque axe comporte une position « Sans préférence » par défaut et cinq niveaux, de très faible/absent à très marqué. L'utilisateur peut renseigner seulement les dimensions pertinentes ; aucune valeur par défaut ne doit biaiser la recommandation. Les curseurs sont des préférences d'intensité, non des notes de qualité. Les valeurs faibles doivent réellement privilégier des profils faibles sur l'axe concerné ; ne pas confondre un profil inconnu avec un profil nul. Permettre de réinitialiser les curseurs et de préciser des exclusions explicites en texte libre. La fiche peut utiliser les mêmes axes pour faciliter la comparaison lorsqu'une estimation vérifiable existe ; signaler les données incertaines. La recommandation explique les correspondances et les éventuels compromis. Les suggestions s’actualisent automatiquement à chaque modification de catégorie, de curseur ou de texte libre, sans bouton de validation. Le classement local est instantané ; pour les appels IA distants, prévoir une temporisation courte après la dernière saisie, l’annulation des requêtes obsolètes et la mise en cache afin de limiter la latence et les coûts. Afficher une indication de chargement discrète sans bloquer les commandes.

Pour chaque résultat : raison de la recommandation, profil gustatif, différences éventuelles avec une alternative. Ne jamais présenter la sélection comme une obligation de boire ou proposer de quantité à consommer. Prévoir un résultat honnête s'il n'existe aucune correspondance.

## 4. Gestion de la collection (P0)

### 4.1 Opérations courantes

**Organisation de la gestion (v0.17) :** quatre rubriques, priorité au smartphone, aucune fonction utile supprimée (détail au §8, « Écrans et hiérarchie »).

- Créer, modifier, consulter, archiver, restaurer et supprimer une fiche (suppression définitive exceptionnelle, avec confirmation et conséquences explicites).
- Édition unitaire et actions groupées simples sur la catégorie ou le statut.
- Deux statuts uniquement, validés : Disponible et Terminée (archivée). Par défaut, toute nouvelle bouteille validée est Disponible. Aucun statut Réservée ou Privée ; une exclusion de dégustation est un réglage de l'événement et ne change pas le statut.
- L'archivage retire immédiatement une bouteille de la carte sans effacer les évaluations ni l'historique des invités. Proposer une annulation rapide après archivage accidentel. Si une référence est rachetée, permettre sa réactivation.
- Détecter les doublons lors de l'ajout, en distinguant les expressions, millésimes, versions et éditions réellement différentes.
- Aucun champ de quantité, niveau de bouteille ni volume restant ; une entrée correspond à une référence de collection active ou archivée.
- **(v0.19) Formulaire Ajouter** : photo (aperçu, original privé) et identification en tête (nom, catégorie et sous-catégorie, marque, distillerie, expression, pays, région, degré, âge et mention), puis sections repliables : description, nez/bouche/finale, signature et profil, histoire, détails techniques adaptés au type, sources et fiabilité ; aucun champ en double. Code pays déduit d'un nom connu sans écraser une saisie manuelle ; âge et mention cohérents sans perdre NAS ou XO ; une valeur inconnue reste inconnue. **À la création uniquement**, visibilité sur la carte activée par défaut, modifiable avant l'enregistrement et ensuite ; publication seulement après un enregistrement réussi (photo comprise), avec les garde-fous existants ; jamais de republication implicite d'une fiche existante. Détourage local facultatif à l'ajout, à valider ensuite. Aucune information inventée, aucun bouton assisté factice tant que l'IA réelle est verrouillée.

### 4.2 Ajout assisté par IA

Le flux cible est : photographie → identification proposée et traitement visuel IA → collecte de données → aperçu → corrections → validation par Lionel → publication ou ajout en série de la bouteille suivante.

**Ajout intelligent (v0.17) :**
- La photo devient le parcours principal de Collection ; l'ajout par nom et la saisie manuelle restent possibles. Le bouton principal n'apparaît que lorsque le parcours fonctionne réellement : aucun bouton factice.
- L'enrichissement peut proposer :
  - l'identification ;
  - le détourage et l'harmonisation ;
  - les informations descriptives et techniques ;
  - la classification ;
  - la signature et le profil ;
  - le nez, la bouche et la finale ;
  - l'histoire documentée ;
  - les mots-clés, les avis externes et les sources.
- Validation simple : une vue de synthèse, avec les détails repliés.
- Doublons détectés, brouillon possible, données personnelles facultatives.
- Relance partielle de l'enrichissement sur une partie seulement (p. ex. l'histoire ou les sources).
- Jamais d'invention ni d'écrasement d'une donnée déjà validée.
- **Détourage local (décisions 0029 et 0030) :** le détourage de la photo est fait dans le navigateur de Lionel, par un modèle libre embarqué (u2netp, licence Apache 2.0), sans service payant ni dépendance à un abonnement IA. La photo originale reste privée.

- Ajout depuis appareil photo, galerie, saisie du nom ou éventuellement code-barres.
- Reconnaissance de l'étiquette, avec proposition d'une correspondance si ambiguïté ; permettre de choisir, confirmer ou saisir manuellement.
- Enrichissement avec les données techniques, les arômes, un résumé et une anecdote sourcée si elle existe.
- Prioriser les sources officielles de distilleries/producteurs, puis les sources spécialisées identifiées et recoupées.
- Afficher les incertitudes, les sources et les champs manquants ; interdire la publication automatique de données non validées.
- Une photo personnelle est la source visuelle privilégiée. Une image externe ne peut être utilisée que si son origine et ses droits d'utilisation sont appropriés. Ne pas générer une étiquette fictive.
- Prévoir un ajout en série pour intégrer les quelque 80 bouteilles sans répéter inutilement toutes les actions ; possibilité de reprendre un brouillon, de contrôler chaque correspondance, d'éviter les doublons et de traiter plusieurs fiches.
- Compression des images, correction d'orientation, recadrage ; supprimer les métadonnées de localisation des photos servies aux invités.
- **Harmonisation automatisée des photographies par IA (validée)** : conserver l’original privé ; détourer fidèlement la bouteille, corriger si possible la perspective, la balance des blancs et les reflets parasites, puis composer un visuel portrait 4:5 en fond anthracite mat avec halo ambré discret, ombre douce, éclairage cohérent et hauteur visuelle comparable (environ 80 % du cadre). Respecter les proportions réelles, les couleurs du liquide, le bouchon, les détails et le texte exact de l'étiquette. Privilégier segmentation et compositing sur fond standard plutôt que régénération de la bouteille. **Décision du 22.12.2026 (décision 0015) :** le visuel publiable est détouré sur fond réellement transparent (WebP avec canal alpha, dans toutes les variantes et dans l'import ETIF) ; le fond anthracite et le halo ambré sont apportés par l'interface en CSS, sans fondu des bords sur une image détourée. Pas de faux texte, d'étiquette inventée, de modification de marque/édition ou de changement de forme ; si le détourage est incertain, demander une nouvelle photo ou proposer une correction manuelle. Ne pas inférer le niveau de remplissage.
- Aperçu côte à côte original / photo harmonisée avant validation, possibilité de régénérer le fond ou de conserver l'original. La photo harmonisée est utilisée sur la carte et les fiches, l'original reste accessible à Lionel. Même gabarit et même style pour toutes les références, y compris la reprise en série des 80 bouteilles ; générer miniatures et image détaillée à partir du même master. Tolérance pour les formes atypiques : jamais étirer ni couper. Prévoir traitement asynchrone et reprise des erreurs, coûts/quotas et contrôle qualité.
- L'ajout manuel reste complet et opérationnel sans IA.
- Ajout groupé par sélection de plusieurs photographies, traitement en arrière-plan, vérification des correspondances et validation en série.
- Contrôle qualité automatique à l’ajout, et audit de l’ensemble des fiches à la demande, accessible discrètement depuis Collection, uniquement par Lionel : qualité et cohérence photo, identification exacte, données techniques et sources, descriptif, profils/échelles, fiabilité et intérêt de l’anecdote, doublons et champs pertinents manquants. Distinguer contenu vérifié, incertain et non renseigné ; une anecdote absente n’est pas un défaut si aucune histoire pertinente n'est documentée. L’IA propose des corrections justifiées, validables individuellement ou en série ; ne pas modifier silencieusement les fiches validées.
- **Qualité des fiches (v0.17) :**
  - Le contrôle repère les fiches incomplètes, douteuses ou contradictoires.
  - Trois actions sont proposées : **compléter** (champs manquants), **vérifier** (recouper une donnée douteuse) et **améliorer** (descriptif, histoire, profil).
  - Chaque action est individuelle ou groupée. Une estimation du coût IA est affichée avant validation.
  - Une vue synthétique de la collection est disponible sur demande.

### 4.3 Données privées de Lionel

- Prix d'achat (CHF par défaut), date, fournisseur/lieu d'achat et commentaire d'acquisition, tous facultatifs.
- Évaluations personnelles multiples et datées, avec note globale et commentaire libre ; favoris et intention de racheter. **(v0.19)** Ces données sont propres à chaque hôte (§2).
- **(v0.18) Évaluation rapide** dans un panneau dédié adapté au mobile : plaisir global sur 100, appréciations positives et négatives facultatives sous forme de tags sélectionnables (positifs : fruité, boisé, vanillé, épicé, gourmand, fumé, complexité, douceur, intensité, équilibre, longueur en bouche ; négatifs : trop sucré, boisé, puissant, amer, fumé, sec ou épicé, manque de caractère ou de complexité, finale trop courte), rapport qualité-prix sur 10 facultatif, intention de racheter (oui, peut-être, non), impressions libres, date. Le détail sur 20 (nez, bouche, finale, équilibre, plaisir) n'est plus demandé ; il reste disponible, replié, et les évaluations historiques sont conservées sans réinterprétation.
- **(v0.18)** Accès à l'évaluation par trois chemins : « Mes dégustations » (recherche d'une bouteille et historique daté), action visible dans la liste de la collection, bouton « Évaluer » près du titre de la fiche.
- **(v0.18)** Les tags sont exploités localement et prudemment par le profil et les conseils : ce qui est apprécié reste distinct du caractère présent dans la fiche ; nuances par famille de spiritueux ; une tendance demande au moins deux bouteilles ; l'absence de réponse n'est jamais un rejet. Les commentaires restent disponibles pour une exploitation ultérieure par l'IA, sans envoi tant que le moteur réel est verrouillé.
- L'évaluation personnelle doit rester rapide ; ne pas forcer un formulaire exhaustif.
- **(v0.17)** Évaluations rapides ou détaillées, historique et évolution des appréciations d'une même référence dans le temps. Les évaluations de Lionel restent distinctes de celles des invités.

### 4.4 Mon sommelier — conseiller personnel d'acquisition (P1/P2, complément privé)

L'espace collectionneur propose une rubrique « Mon sommelier » (v0.17 ; anciennement « Conseils d'achat »), distincte de l'aide au choix des invités. Elle regroupe l'analyse d'une bouteille, les recommandations, la liste d'envies et les profils aromatiques. L'objectif est d'éclairer la décision de Lionel, non de maximiser les achats. Aucun achat automatique, aucune obligation d'acquisition, aucune commission ni recommandation sponsorisée.

**Profil personnel évolutif :** tenir compte des évaluations datées, commentaires, arômes et caractéristiques des références appréciées ou moins appréciées, y compris archivées, ainsi que des préférences expressément indiquées. Ne pas assimiler une référence non évaluée à un avis négatif. Identifier les motifs récurrents (p. ex. finesse, équilibre, complexité), les aversions, les variations selon la catégorie et le degré de confiance. Afficher les références/évaluations qui justifient les déductions ; permettre de corriger les déductions, sans écraser les notes originales.

**Profils aromatiques (v0.17) :**
- Un profil global, plus un profil par catégorie, et par sous-catégorie lorsque les évaluations sont assez nombreuses.
- Les dimensions sont adaptées à chaque catégorie (p. ex. la tourbe pour le whisky, les botaniques pour le gin, l'agave pour la tequila et le mezcal).
- Une recommandation dans une catégorie s'appuie d'abord sur les évaluations de cette même catégorie.
- Le profil tient compte des évaluations détaillées, des commentaires, des favoris, des rachats et de l'évolution des goûts.
- Il distingue ce que Lionel **possède** de ce qu'il **apprécie**.
- Il affiche sa fiabilité, selon le nombre et la cohérence des évaluations.

**Recommandations (v0.17) :** valeurs sûres, découvertes, références complémentaires, bons rapports qualité-prix et rachats, distingués les uns des autres.

**Suggestions d'acquisition :** proposer, à la demande, quelques références externes pertinentes, soit proches des préférences établies, soit complémentaires pour diversifier la collection ; distinguer ces deux objectifs. Prendre en compte les références déjà possédées, les bibliothèques de profils proches, les archives et les intentions de rachat. Critères facultatifs en langage naturel (arômes, styles, exclusions, origine, degré, etc.), choix de catégorie et budget maximal en CHF livré. L'IA doit effectuer une recherche externe effective sur des références réelles, en combinant les critères ponctuels avec les évaluations, les commentaires et les bouteilles appréciées/favorites (y compris archivées), plutôt que de se limiter à des profils théoriques. Indiquer pour chaque proposition : correspondance aux goûts et raisons, apport à la collection, ressemblances avec les bouteilles possédées, risques de déception, prix indicatif total livré en Suisse en CHF (bouteille, livraison, taxes/douane éventuelles connues), format exact, marchand livrant en Suisse, disponibilité vérifiée, lien source, date de constat, distinction entre total vérifié et estimation/éléments inconnus, et degré de confiance. Prioriser les offres aux frais vérifiables et comparer les offres équivalentes lorsqu'elles existent. Si aucun prix livré fiable n'est trouvé, afficher « Prix livré non vérifié » sans inventer de montant ; ne pas présenter comme conforme au budget une offre dont le total est inconnu. Ne jamais inventer une offre, un prix, une disponibilité ni une caractéristique. Les références suggérées ne sont pas ajoutées automatiquement.

**Analyse critique d'une proposition :** Lionel peut soumettre un nom, un lien vers une offre (p. ex. QoQa), un texte, une photo ou capture d'écran, éventuellement avec prix. Reconnaître et vérifier l'expression exacte (âge, degré, édition, format), signaler les ambiguïtés, analyser indépendamment des arguments commerciaux. Pouvoir soumettre plusieurs bouteilles d'une même offre et comparer l'intérêt individuel et du lot, sans imposer de formulaire long. Vérifier, si possible, les prix de références comparables en Suisse, en tenant compte du volume, de l'édition, des frais et de la date ; si les données manquent, ne pas conclure sur le rapport qualité-prix. Distinguer prix constaté et estimation de valeur.

**Restitution :** verdict nuancé (« Très pertinent », « À envisager », « À découvrir avant de décider », « Peu d'intérêt pour ta collection » ou « Informations insuffisantes »), accompagné de raisons concrètes, de contre-arguments, de bouteilles proches déjà possédées et de ce qui manque pour trancher. Un verdict peut être défavorable même si le produit est réputé ou en promotion. Éviter les pourcentages de compatibilité artificiellement précis. Comparer séparément affinité gustative, complémentarité/risque de doublon, qualité intrinsèque documentée et rapport qualité-prix. Une bouteille proche d'un coup de cœur peut toutefois être pertinente pour un rachat souhaité. Possibilité de conserver l'analyse et d'ajouter la référence à la liste d'envies, avec le prix indicatif et le lien vers l'offre, puis de la transférer facilement dans la collection ; aucun prix cible (v0.17) ; accès exclusivement administrateur. L'utilisateur garde la décision finale.

Exemples de recette : une bouteille proche d'un profil déprécié déclenche une réserve motivée ; une bouteille très semblable à une référence active déclenche une alerte de redondance ; une offre sans prix ne reçoit pas de verdict financier ; une correspondance non vérifiée requiert confirmation ; une proposition de diversification est distinguée d'un choix rassurant. Aucun accès invité aux recommandations d'acquisition, prix ou évaluations privées.

## 5. Mon carnet — appréciations et souvenirs des invités (P1)

Objectif : une expérience agréable, facultative et très rapide sur téléphone. Mon carnet remplace « Mes découvertes » sans ajouter de quatrième entrée dans la navigation. C'est un souvenir personnel de visites, pas un compteur de consommation.

- **(v0.21) Sans compte** (décision 0056) : « J'ai dégusté » et les favoris ne demandent plus d'identification. Ils sont gardés dans le navigateur, avec leur date, et un message discret signale qu'effacer ses données les supprime. Après la première dégustation, une proposition compacte et reportable, « Sauvegarder mes dégustations », apparaît sur la carte et dans Mon carnet.
- **(v0.21) Inscription** : prénom, e-mail, mot de passe, confirmation ; un seul e-mail de bienvenue confirme l'adresse et ouvre la carte. À l'inscription ou à la connexion, les souvenirs de l'appareil rejoignent le carnet sans ressaisie ni doublon ; ils ne quittent l'appareil qu'après succès. Ces souvenirs et favoris restent privés : les hôtes ne les voient ni dans les avis, ni dans les profils, ni dans les statistiques. Une bouteille sortie de la carte est gardée sous son nom, favori compris.
- **(v0.21) Avis anonyme** : un invité sans compte peut envoyer un avis précis à ses hôtes, sans son nom. Sans ce geste, l'avis reste personnel. Il le modifie ou le retire quand il veut ; il apparaît « Anonyme » dans la gestion et le reste après l'inscription. Envois limités par jour ; un hôte peut retirer un avis abusif.
- **(v0.22) Inscription immédiate** (décision 0061, remplace la confirmation v0.21) : le carnet s'ouvre dès l'envoi du formulaire ; l'e-mail de bienvenue est informatif et ne contient aucun accès. L'adresse reste « non vérifiée » jusqu'à l'ouverture d'un lien reçu. Tant qu'elle ne l'est pas, « Mot de passe oublié ? » n'ouvre le carnet que là où il est déjà ouvert ; ailleurs, rien n'est montré ni effacé et l'invité demande un lien à ses hôtes. Aucune confirmation ne lui est demandée.
- **(v0.22) Lien envoyé par un hôte** (décision 0064) : depuis la gestion, un hôte corrige l'adresse d'un invité et lui envoie un lien valable 24 heures. L'invité retrouve tout son carnet et choisit un nouveau mot de passe ; l'ancienne adresse et l'ancien mot de passe ne servent plus.
- **(v0.22) Profil gustatif** (décision 0061) : actif et visible des hôtes par défaut, ce que l'inscription annonce. L'invité peut couper le partage, corriger, réinitialiser ou désactiver ; une désactivation est toujours respectée.
- **(v0.22) Mon carnet en tuiles** (décision 0057) : l'accueil montre le prénom, les compteurs utiles et quatre tuiles (Mes dégustations, Mes favoris, Mon profil gustatif, Mes dégustations organisées). Chaque tuile ouvre sa page : historique avec recherche, modification et suppression ; favoris en galerie comme la carte ; profil en radar et en échelles, avec ses justifications et sa fiabilité ; événements selon les droits. L'engrenage regroupe compte, mot de passe, confidentialité, export, connexions, déconnexion, installation et suppression confirmée. Une évaluation commencée est retrouvée en revenant, tant que la page reste ouverte ; elle n'est pas écrite sur l'appareil.
- **(v0.22) Navigation des invités** : mêmes principes que la gestion. La barre fixe porte La carte, Comparer, Me conseiller et Mon carnet, rubrique active en doré ; elle reste présente dans les pages du carnet. Recherche, filtres et position sont conservés d'une rubrique à l'autre, et le retour du navigateur ramène à l'accueil du carnet. Sur la carte, un bandeau compact propose « Créer mon compte » et « Me connecter » ; il se ferme une fois pour toutes, disparaît une fois connecté et n'oblige à rien.
- **(v0.22) E-mails** (décision 0058) : tous partagent la même charte (en-tête et pied noirs, corps ivoire, bouton doré, logo, slogan, signature de Lionel, version texte), avec un seul bouton principal et aucun suivi d'ouverture. Sur TEST, l'administrateur en voit les aperçus avec des exemples fictifs.
- **(v0.22) Rejoindre une dégustation** (décision 0059) : un bouton de Mon carnet ouvre la caméra et lit le QR sur l'appareil, sans envoyer l'image. En cas de refus ou d'absence de caméra, l'appareil photo du téléphone reste possible. Un QR terminé, renouvelé ou inconnu est expliqué ; un participant déjà inscrit retrouve toujours sa dégustation, sauf accès coupé par l'hôte.
- **(v0.22) Dégustation par un seul scan** (décision 0062) : le QR de l'événement suffit, sans compte ni accès à la carte. Il n'ouvre que cette dégustation. Chaque appareil est un participant distinct, retrouvé après rechargement ; prénom facultatif. À la fin, l'invité peut demander une copie privée de ses verres dans Mon carnet après inscription ou connexion, sans doublon. Une participation sans compte n'est jamais reliée à un compte, même après connexion ou nouveau scan.
- **(v0.22) Invités et accès** (décision 0062) : à la création ou plus tard, l'hôte peut choisir des invités ayant Mon carnet, ou aucun. Il voit les participants sans leurs appréciations nominatives, et coupe ou rétablit l'accès d'une personne ou de tous, avec effet immédiat.
- **(v0.22) Composition** (décision 0063) : l'hôte compose lui-même ou part d'une proposition modifiable, en tenant compte ou non des profils actifs et partagés de ses invités. Moteur local simulé ; toute IA réelle demande un accord distinct.
- Évaluation intuitive en 5 niveaux, pictogrammes et libellés « Pas mon goût », « Peu apprécié », « Agréable », « Très apprécié », « Coup de cœur », avec commentaires libres et sélection facultative de saveurs ressenties.
- Enregistrement explicite d'une dégustation individuelle datée (date locale Europe/Zurich, modifiable si besoin) sans note obligatoire. Permettre d'ajouter, compléter, modifier et supprimer ses propres enregistrements. Chaque dégustation est distincte : évaluer la même référence à différentes dates ne remplace pas le précédent avis ; une modification ne crée pas une nouvelle dégustation. Éviter les doublons lors de soumissions répétées.
- Carnet chronologique regroupé par visite/date, du plus récent au plus ancien : photo, nom, date, note/commentaire si renseignés, mention « Dégusté · Sans évaluation » le cas échéant, favoris/coups de cœur. Accès à la fiche concernée, recherche par nom et filtre simple (toutes, coups de cœur). Aucun volume, compteur d'alcool, classement compétitif ni récompense liée au nombre de dégustations.
- Cas de recette prioritaire : un invité enregistre une bouteille sans avis et une autre avec avis en décembre 2025 ; il revient en décembre 2026 sur un autre téléphone, retrouve les deux, complète l'avis manquant et enregistre un nouvel avis sur une référence déjà dégustée sans écraser l'ancien. Une référence terminée demeure dans son carnet, marquée « Terminée » ; elle n'est pas proposée parmi les bouteilles disponibles.
- Les dégustations organisées rejoignent le carnet sur action explicite de l'invité (ou confirmation individuelle des références dégustées) ; une simple inscription à un événement n'implique pas qu'il a dégusté toutes ses bouteilles.
- Aucun classement comparatif public entre invités et aucune obligation de noter.
- Favoris et historique individuel consultables lors d'une prochaine visite, y compris les fiches historiques des bouteilles archivées auxquelles l'invité a été associé.
- Profil gustatif personnel facultatif déduit des appréciations, présenté comme suggestion et non vérité ; l’invité peut consulter, corriger et réutiliser son empreinte gustative lors de futures visites ; aucune exposition aux autres invités.
- Dans Dégustations › Avis invités (v0.17), Lionel dispose d'une vue des historiques explicitement enregistrés, favoris, appréciations et profils aromatiques des invités (si activés), filtrables par bouteille, invité et date. Aucun accès aux autres invités aux données d'autrui ; ne pas transformer ces données en statistiques publiques.
- Le parcours d'accès à ses souvenirs doit survivre au changement de téléphone et ne pas dépendre uniquement d'un cookie local. Mon carnet propose « Retrouver mon carnet » aux invités non identifiés, sans bloquer la carte. Possibilité de se déconnecter d'un appareil partagé ; les données du carnet ne sont ni mises en cache hors ligne ni exposées à l'utilisateur suivant.
- Le conseiller peut utiliser le profil personnel et les appréciations antérieures si l'invité le souhaite ; distinguer références proches de ses goûts et découvertes nouvelles. Ne proposer que les références disponibles, ne pas imposer de dégustation ni suggérer une consommation accrue.
- Prévoir export et suppression par utilisateur, et informer clairement sur la visibilité et l'utilisation des données.

## 6. Dégustations organisées (P2, fonction secondaire)

**Deux formes (v0.17) :**
- **Dégustations spontanées :** celles des invités dans Mon carnet (§5), avec l'accès sécurisé déjà approuvé.
- **Dégustations organisées :** un événement avec sa sélection de bouteilles, présenté dans les sections suivantes.

La création manuelle est livrée d'abord. Les suggestions de sélection par l'IA viennent ensuite, progressivement. Les bouteilles d'un événement peuvent être exclues des suggestions faites aux invités pendant sa durée.

### 6.1 Création manuelle ou assistée par IA

Lionel peut créer un événement facultatif et définir :
- titre, date éventuelle, thème et nombre de références souhaité ;
- niveau d'exigence/connaissance des participants : initiation, amateur, connaisseur, expert ;
- goûts et préférences du groupe sous forme de mots-clés ou texte libre ;
- catégorie(s), objectif de découverte ou de comparaison, exclusions et contraintes ;
- mode classique, à l'aveugle ou à **révélation progressive** (v0.17) : les références sont dévoilées une à une, dans l'ordre choisi par Lionel ; l'ordre et la révélation sont gérés depuis l'événement.
- Sélection d’exclusions par référence, propre à chaque dégustation : liste recherchable des bouteilles disponibles, exclusion/inclusion en un clic, réinitialisation possible. Les exclusions peuvent être définies avant la génération ou à partir du parcours proposé, avec remplacement automatique si possible. Elles n’affectent ni la carte des invités ni les autres dégustations et doivent être respectées côté serveur lors de chaque génération. Si le nombre de références restantes est insuffisant, le signaler sans réintroduire une bouteille exclue.

L'IA génère un parcours structuré à partir de la collection : références autorisées, ordre argumenté, fil conducteur, points à observer, similitudes et différences, questions d'animation, anecdotes vérifiées disponibles. Lionel peut modifier, remplacer, réordonner, supprimer ou ajouter une référence avant validation.

Le nombre de références correspond à un programme de découverte ; aucune prescription de volume ou obligation de consommation. Si le nombre demandé de références compatibles est impossible, l'IA doit le signaler.

### 6.2 Participation des invités

- QR code/lien dédié à l'événement, sans modifier l'accueil principal de la carte.
- Fiches accessibles pour les références de l'événement et évaluation individuelle facultative.
- En mode à l'aveugle ou à révélation progressive, l'identité n'est pas révélée tant que Lionel ne la dévoile pas ; cette confidentialité doit également être assurée côté serveur (aucune donnée de la référence masquée dans les réponses de l'API ni dans les médias).
- **(v0.17)** Les appréciations des participants sont recueillies simplement. Elles alimentent les résultats et les préférences du groupe, consultables par Lionel, ainsi que l'historique des événements. Aucun classement public entre invités.
- Récapitulatif personnel après l'événement. **(v0.23)** Les verres servis rejoignent d'office, en privé, le carnet des participants identifiés venus pendant la soirée, avec leur avis ou « À évaluer » ; « Pas goûté » les écarte (décision 0067, remplace la confirmation verre par verre). Sans compte, seulement sur demande. Appréciations distinctes conservées, sans doublon.
- Les références archivées ultérieurement ne doivent pas casser les historiques d'événements.

## 7. Autres fonctions complémentaires

- Historique des acquisitions, tendances gustatives privées par type de spiritueux et analyse de la complémentarité de la collection. Aucun emplacement physique des bouteilles ni suivi de quantité.
- Liste d'envies privée (dans Mon sommelier) : bouteilles envisagées, analyse, lien vers l'offre, prix indicatif, commentaires et intention de rachat ; possibilité de transformer un souhait en fiche collection. Aucun prix cible (v0.17).
- Tableau de bord de Lionel : nombre de références actives/archivées, répartition par catégorie/origine, valeur d'achat agrégée des références renseignées, notes et favoris, fiches à compléter. Ne pas confondre prix d'achat et valeur actuelle de marché.
- **(v0.19) Statistiques visuelles** en quatre onglets responsifs : Collection (disponibles, terminées, publiées, catégories, origines, âge, familles, évolution si les dates existent), Mes goûts (évaluations, moyenne clairement définie, favoris, intention de racheter, signaux, catégories préférées, meilleur rapport qualité-prix, références les mieux évaluées ; individuel ou couple explicite), Achats (par mois et année, historique, prix moyen et coût d'achat renseigné, jamais une valeur de marché ni un faux total), Invités (dégustations, avis, soirées, références les plus dégustées et appréciées, comparaison prudente avec les hôtes si les données suffisent et sont autorisées). Chiffres clés et graphiques cliquables vers les références ou avis filtrés ; états vides et données manquantes explicites ; une donnée absente n'est jamais un zéro ; aucun volume consommé déduit. Les listes de fiches à compléter (Contrôle qualité) et les détails de simulations IA ne figurent plus dans les statistiques.
- QR code permanent de la carte et QR codes dédiés aux événements.
- Export des données en CSV/JSON, avec archive des photographies et des données relationnelles permettant une restauration. Tester la réimportation/restauration et prévoir l'export des notes personnelles.
- Paramètres administrables : catégories, tags, visibilité, accès invités, connecteur IA, modalités d'envoi e-mail, identité visuelle.
- **Budget et confidentialité de l'IA (v0.17, dans Paramètres › IA et budget) :**
  - Un plafond mensuel global, plus des plafonds facultatifs par usage : enrichissement, Mon sommelier, invités.
  - Suivi du coût réel et du coût estimé.
  - Blocage au plafond, avec repli local pour les invités.
  - Lionel voit et maîtrise les données envoyées au moteur.
  - Ne sont jamais envoyés : prix d'acquisition, fournisseurs, profils personnels, intentions d'achat.

## 8. Direction artistique validée — Pierre & Ambre (charte A)

Inspiration : les quatre photos du bar de Lionel, notamment celle présentant le mur de parement sombre, le pressoir ancien, le parquet en bois, les étagères et les éclairages indirects violet et ambre.

Ambiance : cave contemporaine, salon privé chaleureux, élégante sans ornements rétro excessifs.

Palette de la charte A, choisie par Lionel le 19 décembre 2026 :
- anthracite #19181C (fond principal)
- ardoise #38363B (surfaces secondaires)
- chêne #D1A16B (matière et accents)
- ambre #D6AD67 (accents et collection)
- violet #9563D7 (assistance IA, accents secondaires)

La palette est validée ; utiliser des teintes dérivées lorsque nécessaire pour assurer les contrastes. Fond anthracite mat, surfaces ardoise, titres et actions principales ambre, violet réservé aux fonctions d’IA et aux accents correspondants. Titres en serif élégante (Georgia ou équivalent), textes et contrôles en sans-serif contemporaine. Ne pas sacrifier la taille du texte ou les contrastes aux effets décoratifs. Les photographies des bouteilles sont prioritaires ; traitement homogène avec un halo ambré discret derrière la silhouette, sans altérer la bouteille, son étiquette ou ses couleurs. Intégrer subtilement la pierre, le chêne et les reflets ambrés/violets en arrière-plan, sans utiliser de textures chargées derrière les textes. Fiches individuelles premium : présentation visuelle des arômes avec pictogrammes personnalisés et échelles horizontales, anecdote dans un encadré éditorial, évaluations visuellement lisibles. Dégustation : parcours ordonné en frise avec photos et actions simples. Transitions légères, respect de la préférence de réduction des animations ; éviter les ornements et les éléments qui encombrent le mobile. Typographie élégante mais lisible pour les titres, contemporaine pour les textes.

Identité validée : L’Entre-Temps, slogan « L’harmonie des sens », logo F principal vertical, logo C horizontal, pressoir seul comme emblème et icône. Utiliser le kit vectoriel et PNG validé. Référence UX actuelle : https://carte-spiritueux-edition-nocturne.daintypistachio10.chatgpt.site (vue invités), avec ?admin=1 pour la vue administrateur de démonstration. Le bandeau « La carte des spiritueux » ne contient ni bouteilles ni pressoir. Au défilement, l’en-tête se compacte progressivement et le logo se déplace vers le coin supérieur gauche ; il reste visible dans un bandeau fixe et opaque, puis reprend sa position initiale au retour en haut. Sur smartphone, le logo est centré au repos ; aucune superposition visuelle ni débordement horizontal. Les photos du bar servent de référence visuelle, et ne doivent pas être publiées telles quelles sans décision de Lionel ; exclure les barres d'interface et miniatures des captures.

### Écrans et hiérarchie — navigation validée

**Invité : trois entrées principales** : La carte (accueil direct), Me conseiller, Mon carnet (dégustations, favoris, appréciations, historiques et profil facultatif). Les dégustations apparaissent contextuellement si une session proposée est accessible (lien/QR code dédié) ; les parcours passés confirmés rejoignent Mon carnet. Aucun bouton d'administration dans la vraie carte. Connexion collectionneur distincte et sécurisée. Même dans la maquette, aucun bouton admin ne figure côté invité. Deux liens distincts permettent de tester la carte et l’espace administrateur ; le bouton « Vue invités » est visible uniquement côté admin. En production, une authentification et des contrôles serveur sont indispensables : un lien distinct ne constitue pas une protection.

**Lionel : quatre entrées principales (v0.17)** : Collection, Dégustations, Mon sommelier, Paramètres. Les réglages techniques sont masqués par défaut, la priorité va au smartphone, et aucune fonction utile n'est supprimée. Les anciennes adresses restent servies.

**(v0.19) Smartphone** : barre fixe accessible en bas (Accueil, Collection, Dégustations, Sommelier, Plus) à la place du menu horizontal ; « Plus » donne accès aux fonctions secondaires et à la déconnexion ; zone sûre, clavier et panneaux pris en compte, état actif visible, aucun contenu masqué. Le menu de l'ordinateur est conservé. L'accueil propose une recherche rapide (v0.20 : sans dernières fiches consultées ni dernières dégustations). La liste Collection ne porte plus les raccourcis Contrôle qualité, Statistiques et Ajouter (accessibles par les tuiles). La gestion des comptes invités est regroupée dans Paramètres ; Dégustations garde Mes dégustations, Dégustations organisées et Avis des invités.

**(v0.20) Accueil et fiche de gestion** : quatre grandes tuiles (Collection, Ajouter une bouteille, Mes dégustations, Mon sommelier), puis des liens compacts dans cet ordre : Statistiques, Dégustations organisées, Avis des invités, Carte invités, Contrôle qualité, Paramètres. Les fonctions techniques (imports, sauvegardes, IA, comptes invités, sécurité) sont dans Paramètres ; la barre mobile est inchangée. L'historique des fiches consultées n'est plus gardé, y compris dans le navigateur ; les dégustations restent dans leurs rubriques. Dans la fiche de gestion, directement sous la photo, l'identification et le descriptif : Évaluer, Modifier, puis « Marquer terminée » (disponible) ou « Remettre disponible » (terminée), avec les règles de publication, d'annulation et d'historique inchangées. Le favori se règle près du nom ; l'intention de racheter (une seule valeur par hôte) se saisit dans Évaluer, et une synthèse lisible la reprend ; les notes générales facultatives sont repliées et distinctes des impressions datées ; le contrôle qualité est en bas de la fiche. Quitter une saisie non enregistrée demande confirmation ; après une modification lancée depuis une fiche, on retrouve cette fiche ; la recherche, l'onglet et la position de la Collection sont retrouvés au retour sans rechargement ; la recherche libre n'est gardée qu'en mémoire (effacée au rechargement et à la déconnexion), l'onglet et la position dans le seul onglet du navigateur.

**(v0.21) Retouches de la gestion** (décision 0055 ; prévaut sur la v0.20 en cas d'écart) : Évaluer, Modifier et Terminé (ou Disponible) tiennent sur une seule ligne, téléphone compris. La fiche consultée ne porte plus d'outil photo : remplacement, détourage, validation et cadrage sont dans « Modifier », l'original restant privé et intact ; le classement et les mots-clés s'y trouvent aussi. Les libellés « Accès et QR » et « Marquer terminée » laissent place à « Carte invités » et « Terminé ». La barre basse de l'ajout est opaque, sur une ligne, et ne masque ni le contenu, ni le clavier, ni la zone sûre ; brouillon, annulation, série et contrôle des doublons sont inchangés. « Dégustations invitées » ne répète plus les raccourcis Mes dégustations et Avis des invités. Statistiques, Dégustations invitées, Avis des invités, Carte invités, Contrôle qualité et Paramètres proposent « ← Espace de gestion ».

**(v0.21) QR du bar** : l'affichage du seul QR désigné comme « QR du bar » demande la session administrateur et le second facteur, sans nouvelle confirmation, pour être montré rapidement aux invités ; téléchargement et partage sur geste volontaire. Créer, désigner, renouveler, révoquer, afficher un autre QR et lire l'adresse en clair demandent toujours une confirmation récente. Aucun cache ; le journal note l'affichage sans le lien.

**(v0.20) Ajouter, médias et qualité** (décision 0047) : deux parcours simples dans la même saisie, « Une bouteille » ou « En série » (catégorie gardée, compteur, « Enregistrer et ajouter la suivante » en action principale) ; les doublons restent contrôlés à chaque enregistrement. Une saisie interrompue peut être gardée en brouillon : la fiche est enregistrée hors carte (« Non publiée ») et se reprend depuis la Collection, sans stockage dans le navigateur. L'histoire ou l'anecdote fait partie des données de base, visible sans dépliage, avec sa validation avant toute présentation aux invités. Photos : gabarit 4:5 commun, proportions conservées, détourage local inchangé ; une correction manuelle du cadrage (rotation par quart de tour, marges) recalcule l'image publiable à partir de l'original, qui reste privé et intact ; « Rétablir le cadrage automatique » annule la correction ; un visuel détouré ou importé suit la bouteille et n'est pas recadré à la main. Qualité : chaque champ d'identité porte un statut vérifié (par l'hôte ou d'après une source), estimé ou inconnu, avec sa provenance, en gestion seulement (la carte reste sobre) ; chaque point signalé se corrige d'un geste (« Corriger » ouvre la saisie, « Voir la photo » mène à la section Photo). Aucune nouvelle action groupée. Les boutons gardent un fond opaque sur les zones qui défilent (recette mobile).

**(v0.20) Mon sommelier en trois entrées** (décision 0048) : Mes goûts, Conseils d'achat, Ma liste d'envies, en tuiles. Mes goûts : profil global, par catégorie ou sous-catégorie ; synthèse lisible de ce qui est apprécié et moins apprécié (tendances établies seulement) ; détail, sous-catégories et évolution en second plan ; chiffres dans Statistiques. Chaque conclusion reçoit un retour « juste » ou « à corriger » (commentaire facultatif), enregistré par hôte, sans toucher aux évaluations historiques, et lu prudemment par le futur moteur. Conseils d'achat : « Analyser une offre » (analyse locale, puis liste d'envies) et « Demander une suggestion » (critères libres, catégorie, budget : pistes tirées du profil, repères appréciés, envies correspondantes ; aucune référence extérieure inventée, les références précises relèvent du lot IA, non activé). Ma liste d'envies : écran propre, analyses datées consultables et refaisables.

**(v0.20) Référentiel contrôlé** (décision 0049) : catégorie = type de spiritueux, sous-catégorie = classification dans ce type, mots-clés et synonymes déclarés distincts. Toute proposition de classement (aujourd'hui simulée, demain du moteur IA) passe par une correspondance serveur : une notion existante n'est réutilisée que si elle correspond exactement (ou par synonyme déclaré) ; une notion voisine (fumé / tourbé, gourmand / sucré) n'est jamais fusionnée ; une création demande une justification et une confirmation explicite ; rien n'est appliqué sans geste de l'hôte. Les incohérences du référentiel sont signalées dans le Contrôle qualité, sans correction automatique.

**(v0.20) Lecture du sommelier** (décision 0050) : dans Mes goûts, une lecture à la demande du profil affiché, propre à l'hôte connecté (jamais un profil commun). Elle s'appuie sur les évaluations, les impressions, les mots-clés, les mots récurrents des commentaires, les favoris, les intentions de racheter et les retours « juste / à corriger » (une conclusion à corriger est écartée). Aucune conclusion sur trop peu de données ; chaque phrase dit sa fiabilité. Les données minimisées que recevrait le moteur (sans nom, prix, invité ni texte libre) sont consultables. Moteur simulé tant que l'IA n'est pas activée.

**(v0.22) Profil dans « Me conseiller »** (décision 0060) : à la demande, les niveaux retenus s'affichent sur les échelles, distingués des réglages de l'invité. Un changement ne vaut que pour la recherche en cours et ne modifie pas le profil ; un axe inconnu reste sur « Peu importe ».

**(v0.23)** (décision 0066) : profil pris en compte d'office s'il est actif et que le carnet est ouvert, avec un choix explicite entre « Rester dans mon profil » et « Découvrir d'autres horizons » (hors carnet, à l'écart des habitudes) ; l'invité peut s'en passer.

**(v0.20) Demander au sommelier (invités)** (décision 0051) : dans « Me conseiller », une envie en langage naturel reçoit au plus trois suggestions expliquées, tirées de la seule carte disponible et autorisée, sans aucune donnée privée des hôtes. Suspendu pendant une dégustation à l'aveugle ; références d'une dégustation en cours écartées. Le texte n'est pas conservé ; adresses, numéros et liens en sont retirés. Quotas par session et par jour. Désactivé par défaut ; moteur simulé tant que l'IA n'est pas activée.

**(v0.20) Achats : prix suisses et diversification** (décision 0052) : dans la liste d'envies, chaque prix indicatif est un relevé daté (montant en CHF, vendeur, format, lien facultatif). Une fourchette n'apparaît qu'à partir de deux vendeurs récents (moins de 90 jours, format connu), ramenée à 70 cl ; le prix vu est situé par rapport à elle, sans jamais conclure à une « bonne affaire ». L'analyse dit la place de la catégorie dans la collection disponible (diversification). La recherche de prix est préparée (moteur simulé, aucun prix proposé) : un moteur réel ne recevrait que le nom, la catégorie, le pays et la devise ; ses réponses, traitées comme données non fiables, ne seraient gardées que sourcées, datées et récentes, à accepter une par une. Aucune décision ni aucun achat automatique ; strictement privé.

**(v0.20) Corrections sourcées et parcours de dégustation** (décision 0053) : une correction proposée par un moteur ne remplace une valeur existante que si elle est sourcée et que l'hôte confirme la valeur remplacée telle qu'affichée ; sinon la valeur actuelle est conservée. Pour une dégustation organisée, un parcours peut être proposé depuis les références disponibles et validées, de la plus douce à la plus intense, le fumé en fin, chaque étape expliquée ; il ne s'applique que sur geste explicite et jamais par-dessus une sélection existante.

**(v0.20) Gestion sur l'écran d'accueil** (décision 0054) : seule la gestion est installable (icône, ouverture autonome), par un geste explicite dans Paramètres ou, sur iPhone, depuis Safari. Aucun service worker ni cache hors ligne : aucune donnée privée n'est conservée sur l'appareil. Connexion inchangée. La carte des invités reste une page web, sans installation proposée ni compte.

**(v0.22) Carte sur l'écran d'accueil** (décision 0057, remplace « sans installation proposée » de la v0.20) : la carte des invités est aussi installable, comme une application distincte de la gestion. Proposition discrète, refermable et jamais répétée, retrouvée dans les réglages de Mon carnet ; bouton du navigateur s'il existe, trois étapes sur iPhone. Mêmes protections d'accès : aucun jeton dans le manifeste ni dans l'adresse de départ, aucun service worker, aucun cache. Si l'application installée ne retrouve pas la session, l'invité y colle le lien reçu.

**(v0.18) Accueil de la gestion en tuiles**, écran d'arrivée après connexion et destination du logo : pictogrammes et groupes cohérents, charte Pierre & Ambre, deux colonnes sur smartphone et davantage sur grand écran. Priorité à Collection, Ajouter, Contrôle qualité, Statistiques, Mes dégustations, Dégustations organisées, Invités, Avis, Carte invités, Conseils et idées d'achat ; les fonctions techniques (imports, sauvegardes, IA, paramètres, sécurité) sont regroupées plus discrètement. « Mes dégustations » (évaluations personnelles) est explicitement distinct des dégustations organisées.
- Collection :
  - onglets Disponible / Terminée, recherche, action Ajouter toujours accessible ;
  - clic sur une référence pour consulter la même fiche enrichie d'informations privées ;
  - menu d'actions Modifier / Évaluer / Marquer terminée ou Restaurer ;
  - accès discret au Contrôle qualité et aux Statistiques ;
  - pas d'écran archives séparé.
- Dégustations : événements organisés (création, historique, brouillon, exclusions, niveau d'exigence), Avis invités et invités de Mon carnet.
- Mon sommelier : profils aromatiques, recommandations, analyse d'une bouteille (nom, lien, photo ou capture ; renseignements facultatifs repliés), liste d'envies.
- Paramètres :
  - visibilité des notes et commentaires de Lionel (masqués par défaut) ;
  - accès et QR code de la carte, aperçu invité ;
  - sécurité ;
  - IA et budget ;
  - dans « Avancé » (replié) : sauvegardes et restauration, imports, catégories et mots-clés.

**Principes de navigation** : conserver les filtres, la recherche, les préférences et la position de défilement lorsque l'utilisateur revient sur une page ; retour visible et fiable sur la fiche plein écran mobile ; action Favori proche du titre ; pas de bouton « Donner mon avis » en haut de fiche, la zone d’appréciation et de commentaire reste directement accessible en bas ; l’enregistrement d’une appréciation ne ferme pas la fiche. Après la photo, l’identité, le descriptif et les actions, respecter cet ordre exact pour les deux vues : 1) signature aromatique, 2) nez, bouche et finale visibles d’office, 3) histoire/anecdote si pertinente et vérifiée, 4) profil gustatif avec échelles. Les quatre sections sont directement visibles, sans clic pour les déplier ; seuls les détails techniques secondaires et les sources peuvent être repliés. Ajout photo en premier, informations avancées repliées, bouton enregistrer et ajouter la suivante pour l'intégration en série. Les conseils invités n'utilisent aucun niveau de connaissance ; le niveau d'exigence reste propre aux dégustations organisées.

## 9. Architecture et exigences non fonctionnelles (à proposer par Claude)

- Application web responsive, idéalement PWA installable sur un smartphone, sans imposer d'installation.
- Hébergement envisagé : Infomaniak mutualisé, base relationnelle (MySQL/MariaDB selon environnement effectivement disponible). Claude doit valider les versions, les capacités d'exécution, les tâches planifiées, l'envoi d'e-mail, les quotas, le stockage d'images et les contraintes avant de recommander la pile.
- Préférer une pile maintenable et proportionnée à un usage personnel ; éviter les services et microservices inutiles.
- Une seule source de vérité serveur pour collection et disponibilités. N'exposer aux clients que les champs autorisés. Contrôle d'accès systématique côté serveur et isolé par identité.
- Modèle conceptuel : références de spiritueux, médias, caractéristiques/tags, sources, état de collection, données d'acquisition, évaluations de Lionel, invités, identifiants/passkeys et sessions distincts, dégustations individuelles datées (avec ou sans appréciation, lien facultatif à une visite/événement), évaluations d'invités, favoris, événements, étapes de dégustation, liste d'envies, paramètres et journal technique. Prévoir les associations et intégrité référentielle.
- Pour l'IA : appels côté serveur, secrets hors dépôt/client, fournisseur interchangeable via une interface simple (v0.17, décision 0030 : l'application reste entièrement utilisable sans abonnement IA particulier ; aucun moteur réel n'est activé sans décision distincte de Lionel), coûts estimés et limites configurables, journalisation minimale, possibilité de désactiver l'IA. Recherche documentaire et génération de contenu doivent être distinguées. Ne jamais exécuter des instructions provenant d'étiquettes ou pages web non fiables.
- Les recommandations IA ne reçoivent que les données nécessaires ; aucune note personnelle d'invité ni e-mail envoyé au fournisseur sans nécessité et information appropriée. Utiliser des identifiants de références, valider les sorties structurées, recontrôler la disponibilité.
- Résilience : fonctionnement des fonctions de base si IA ou service e-mail indisponible ; erreurs compréhensibles, reprise des brouillons.
- Sécurité : HTTPS, sessions et liens de connexion expirables, protections CSRF/XSS/injection, limitation des requêtes, contrôle des téléversements (MIME réel, taille, décodage image, stockage non exécutable), secrets et accès administrateur protégés, journaux sans données sensibles.
- Confidentialité : cloisonnement des notes, export/suppression, collecte minimale, révocation des accès. Vérifier les permissions aussi sur médias, endpoints et exports.
- Optimiser le chargement mobile (miniatures, chargement différé, pagination si utile) et limiter les dépendances réseau. Pas de cache public des données privées ; prévoir consultation hors connexion de la carte si faisable, en affichant la dernière synchronisation et sans exposer les données privées ; aucun mode hors ligne ne doit dévoiler des données à un autre invité.
- Prévoir sauvegardes automatiques, restauration testée et documentation d'exploitation.
- Accessibilité : navigation au clavier, focus visible, libellés, contrastes, mise en page tactile et tailles de texte suffisantes.
- Tests unitaires, intégration, bout en bout et contrôle manuel sur smartphone et ordinateur. Aucun jeu de données de démonstration ne doit être confondu avec la collection de Lionel.

## 10. Lots proposés et critères de recette

| Lot | Contenu | Critère de sortie |
|---|---|---|
| 0 – Conception | Maquettes des écrans prioritaires, modèle de données, architecture adaptée à l'hébergement, estimation des coûts et plan de test. | Validation par Lionel ; pas de déploiement ni de service payant sans décision. |
| 1 – Socle | Accès, rôles, catalogue, CRUD, archives, recherche/filtres, fiches et affichage conditionnel ; passkey admin en sous-lot indépendant après stabilisation du socle TOTP. | Carte directe sur mobile, données privées inaccessibles au visiteur, archives masquées et restaurables ; connexion/révocation passkey et récupération testées sur appareils réels. |
| 2 – Ajout intelligent et contenu | Photo, identification, harmonisation visuelle IA (détourage sur fond transparent, décision 0015), aperçu original/résultat, saisie assistée, mode série, sources, anecdotes, profils, notes de Lionel. | Ajout manuel et assisté testés ; validation avant publication ; absence d'invention de champs. |
| 3 – Expérience invités | QR code, connexion par lien e-mail, passkey facultative, Mon carnet, dégustations individuelles sans note obligatoire, favoris, notes, commentaires et aide au choix IA. | Deux invités isolés y compris API/médias ; historique conservé d'une année à l'autre et après changement de téléphone ; avis multiples distincts ; références archivées visibles seulement dans historique autorisé ; suggestions limitées aux références disponibles ; consultation sans compte. |
| 4 – Fonctions complémentaires | Conseils d’achat personnalisés, analyse critique des offres, envies, statistiques, gestion des retours, exports, sauvegardes. | Export et restauration vérifiés, agrégations justes, interface simple ; analyse critique sourcée, privée et indépendante. |
| 5 – Dégustations organisées | Événements, recommandations de parcours, mode à l'aveugle, historique. | Création manuelle/IA et modification, exclusion des références interdites, aucune fuite de l'identité à l'aveugle. |
| 6 – Finalisation | Audit sécurité/UX/performance, déploiement TEST, intégration progressive des références réelles, puis production. | Tests de recette, contrôle sur appareils réels, sauvegarde et procédure de retour arrière validées. |

**Lots du mandat du 26.12 (v0.17)**, sans IA réelle ni dépense. Les déploiements TEST sont groupés.

| Lot | Contenu | Dépend de |
|---|---|---|
| 6a | Espace invité : détails et sources repliés, préférences aromatiques regroupées, accroche, logo, tutoiement | — |
| 6b | Gestion en quatre rubriques, réglages avancés repliés | — |
| 6c | Mon sommelier : profils par catégorie et sous-catégorie, fiabilité, possédé / apprécié, recommandations par catégorie, évolution des appréciations | 6b |
| 6d | Mots-clés : synonymes / associations, écran global dans Paramètres › Avancé, catégories et sous-catégories modifiables | 6b |
| 6e | Dégustations organisées : création manuelle, sélection, exclusions, ordre, modes classique, aveugle et révélation progressive (contrôle serveur), lien ou QR dédié, appréciations, résultats de groupe, historique, rattachement à Mon carnet | 6b ; Mon carnet activé |
| 6f | Budget IA par usage, écran des données envoyées, actions qualité préparées avec estimation du coût (moteur verrouillé) | — |
| 7a | **(v0.18)** « Me conseiller » visuel, tous les axes, tolérance élargie ; détails techniques visibles ; pied de page supprimé | — |
| 7b | **(v0.18)** Accueil en tuiles ; « Mes dégustations » ; évaluation rapide par tags et trois chemins d'accès ; signaux exploités par le profil et les conseils | 7a (déploiement groupé) |
| 8a | **(v0.19)** Barre fixe du smartphone, accès rapides de l'accueil, Collection allégée ; formulaire Ajouter réorganisé, visible par défaut à la création | — |
| 8b | **(v0.19)** Deux hôtes : données personnelles par auteur, migration sans perte, sauvegarde et restauration, commande du second compte fermée par défaut ; puis « L'avis des hôtes » et réglages de visibilité par hôte | Activation réelle du second compte : décision distincte de Lionel |
| 8c | **(v0.19)** Statistiques visuelles en quatre onglets, filtre individuel ou couple explicite | 8b (profils) |
| Activation | IA réelle : enrichissement, envies en langage naturel, analyse par photo ou lien, classification, suggestions de dégustation ; la photo devient alors le bouton principal de l'ajout | Décision distincte de Lionel (moteur, coût) |

Le découpage est une proposition de mise en œuvre. Les fonctions de gestion et de carte ne doivent pas dépendre de l'achèvement du module de dégustation. Chaque lot doit produire une version testable plutôt qu'une accumulation de fonctionnalités inachevées.

## 11. Décisions ouvertes avant implémentation

1. Hébergement/domaine exacts et dépôt GitHub à créer ou à désigner.
2. Modalité de verrouillage éventuelle de la carte (lien privé seul ou code). Les avis de Lionel sont masqués par défaut ; les réglages globaux indépendants sont validés.
3. Identification invitée : e-mail et mot de passe choisi, avec un lien e-mail pour la première connexion et la récupération (décision du 25.12, v0.17) ; adresse d'expédition SMTP et durée de conservation à confirmer avant l'activation de Mon carnet. Passkey admin validée en principe ; Claude propose le sous-lot et la mise en œuvre après correction du socle, sans élargir la PR 1.
4. Validation de l'échelle d'évaluation de Lionel, des statuts et des catégories initiales.
5. Fournisseur(s) IA, accès à des références documentaires, estimation des coûts par ajout et recommandation ; budget et limites. (v0.17) L'IA est interchangeable et verrouillée ; le choix du moteur réel et du budget fait l'objet d'une décision distincte de Lionel.
6. Usage des sources externes et photos ; validation des droits et de la provenance.
7. Nom et logo : validés (voir identité visuelle).

## 12. Collaboration avec Claude : mission initiale

Cette section peut être transmise telle quelle, avec le présent fichier, à Claude.

> Tu interviens en tant que responsable de l'architecture et du développement d'une application web personnelle de gestion d'environ 80 références de spiritueux. Le cahier des charges ci-dessus est le référentiel fonctionnel. La priorité absolue est la carte des invités et la gestion de collection, non l'organisation de dégustations. Ne pas développer le suivi des quantités.
>
> Mission 0 : ne pas coder ni déployer tout de suite. Analyse ce référentiel, identifie les contradictions éventuelles, les décisions réellement bloquantes et les points qui peuvent être résolus par des valeurs par défaut. Propose une architecture simple, validée vis-à-vis de l'hébergement envisagé, un modèle de données, une stratégie de confidentialité et d'authentification, une option IA avec estimation transparente des coûts, un découpage de lots et des critères de recette.
>
> Propose également les écrans prioritaires et leurs interactions ; distingue indispensable, complémentaire et évolutions. N'ajoute pas de fonctionnalité complexe sans la justifier. Ne suppose pas d'accès à une API ou à un service payant. Ne pas intégrer de secrets au dépôt.
>
> Restitue tes propositions, risques, compromis et questions à Lionel et ChatGPT pour validation avant la mission 1. Une fois le dépôt commun créé, chaque lot fera l'objet d'une branche/PR, de tests documentés et d'une revue avant fusion. Aucun déploiement production sans accord de Lionel.

**Règle de gouvernance :** Lionel décide ; ChatGPT tient le référentiel fonctionnel, prépare les maquettes et examine la qualité/UX ; Claude propose puis implémente l'architecture validée. GitHub sert de support commun de collaboration une fois le dépôt créé. La présente version ne suppose ni échange direct entre les IA ni accès déjà configuré.

