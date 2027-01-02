<?php

use App\Http\Controllers\Card\AnonymousReviewController;
use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Controllers\Card\CardPageController;
use App\Http\Controllers\Card\CardSessionController;
use App\Http\Controllers\Card\EventAccessController;
use App\Http\Controllers\Card\GuestIdentityController;
use App\Http\Controllers\Card\NotebookController;
use App\Http\Controllers\Card\TastingParticipationController;
use App\Http\Controllers\Gestion\AdminPageController;
use App\Http\Controllers\Gestion\AdviceController;
use App\Http\Controllers\Gestion\AiController;
use App\Http\Controllers\Gestion\CardLinkController;
use App\Http\Controllers\Gestion\Collection\BottleController;
use App\Http\Controllers\Gestion\Collection\BulkController;
use App\Http\Controllers\Gestion\Collection\ClassificationController;
use App\Http\Controllers\Gestion\Collection\CutoutController;
use App\Http\Controllers\Gestion\Collection\OwnerDataController;
use App\Http\Controllers\Gestion\Collection\ProductPhotoController;
use App\Http\Controllers\Gestion\Collection\RatingDraftController;
use App\Http\Controllers\Gestion\Collection\ReferenceController;
use App\Http\Controllers\Gestion\CutoutModelController;
use App\Http\Controllers\Gestion\ExportController;
use App\Http\Controllers\Gestion\GuestController;
use App\Http\Controllers\Gestion\GuestReviewController;
use App\Http\Controllers\Gestion\HostController;
use App\Http\Controllers\Gestion\ImportController;
use App\Http\Controllers\Gestion\LiveAiController;
use App\Http\Controllers\Gestion\MailPreviewController;
use App\Http\Controllers\Gestion\OfferController;
use App\Http\Controllers\Gestion\PasskeyController;
use App\Http\Controllers\Gestion\PurchaseIdeaController;
use App\Http\Controllers\Gestion\QualityActionController;
use App\Http\Controllers\Gestion\QualityController;
use App\Http\Controllers\Gestion\RestoreController;
use App\Http\Controllers\Gestion\StatisticsController;
use App\Http\Controllers\Gestion\TastingEventController;
use App\Http\Controllers\MediaController;
use App\Http\Middleware\ConfirmTimedOpening;
use Illuminate\Support\Facades\Route;

/*
| Carte des invités. Accès sans compte, par lien privé révocable.
| Aucune route ni aucun lien vers l'administration depuis la carte.
*/
Route::get('/', CardPageController::class)->name('card');

Route::prefix('api/card')->middleware('no-store')->group(function () {
    Route::post('session', [CardSessionController::class, 'store'])->middleware('throttle:'.config('entretemps.card_session_per_minute').',1');
    Route::delete('session', [CardSessionController::class, 'destroy']);

    Route::middleware('card')->group(function () {
        Route::get('bottles', [CardCatalogController::class, 'index']);
        Route::get('conseil', [CardCatalogController::class, 'advisorState']);
        // Lot 9D : « Demander au sommelier » (désactivé par défaut, moteur simulé), quotas en plus de cette limite.
        Route::post('conseil/sommelier', [CardCatalogController::class, 'askSommelier'])->middleware('throttle:6,1,conseil-sommelier');
    });

    // Dégustation ouverte par son seul QR (décision 0062) : ni compte, ni accès à la carte ; limité aux événements rejoints.
    Route::prefix('degustation')->middleware(['guest.notebook', 'serialize.writes'])->group(function () {
        // Un groupe partage souvent la même adresse IP : limite adaptée, complétée par un plafond par événement.
        Route::post('rejoindre', [EventAccessController::class, 'join'])->middleware('throttle:'.config('entretemps.event_joins_per_minute').',1,degustation-acces');
        // Sans cookie valable, liste vide : la carte peut la demander sans provoquer d'erreur.
        Route::get('/', [EventAccessController::class, 'index']);
        Route::middleware('event.session')->group(function () {
            Route::get('{event}', [EventAccessController::class, 'show'])->whereUuid('event');
            Route::put('{event}/prenom', [EventAccessController::class, 'rename'])->whereUuid('event')->middleware('throttle:20,1,degustation-prenom');
            Route::put('{event}/verres/{position}', [EventAccessController::class, 'rate'])->whereUuid('event')->whereNumber('position')->middleware('throttle:120,1,degustation-verres');
        });
    });

    // Mon carnet : identité invitée (lot 3b, décision 0020), distincte de l'accès à la carte.
    Route::prefix('moi')->middleware('guest.notebook')->group(function () {
        // Ouverture du lien reçu par e-mail : possible sans session de carte (nouvel appareil).
        Route::post('connexion', [GuestIdentityController::class, 'consume'])->middleware(['serialize.writes', 'throttle:'.config('entretemps.guest.logins_per_minute').',1,carnet-connexion']);
        Route::delete('session', [GuestIdentityController::class, 'logout']);

        // Identité et participation : accès à la carte ou à une dégustation (décision 0062).
        Route::middleware('card.or.event')->group(function () {
            Route::get('/', [GuestIdentityController::class, 'show']);
            Route::post('lien', [GuestIdentityController::class, 'requestLink'])->middleware('throttle:'.config('entretemps.guest.links_per_minute').',1,carnet-lien');
            // Connexion par e-mail et mot de passe (lot 3f, décision 0025) : pas de passkey pour les invités.
            Route::post('connexion-mot-de-passe', [GuestIdentityController::class, 'loginWithPassword'])->middleware(['serialize.writes', 'throttle:'.config('entretemps.guest.logins_per_minute').',1,carnet-mdp']);
            // Inscription immédiate (décision 0061).
            Route::post('inscription', [GuestIdentityController::class, 'register'])->middleware(['serialize.writes', 'throttle:'.config('entretemps.guest.links_per_minute').',1,carnet-inscription']);

            Route::middleware('guest.identity')->group(function () {
                // Dégustations organisées (lot 6e-2) : participation par lien dédié, appréciations, résultats.
                Route::prefix('degustations-organisees')->middleware('serialize.writes')->group(function () {
                    Route::get('/', [TastingParticipationController::class, 'index']);
                    Route::post('rejoindre', [TastingParticipationController::class, 'join'])->middleware('throttle:10,1,degustation-rejoindre');
                    Route::get('{event}', [TastingParticipationController::class, 'show'])->whereUuid('event');
                    Route::put('{event}/verres/{position}', [TastingParticipationController::class, 'rate'])->whereUuid('event')->whereNumber('position')->middleware('throttle:60,1,carnet-ecritures');
                    Route::post('{event}/verres/{position}/carnet', [TastingParticipationController::class, 'toNotebook'])->whereUuid('event')->whereNumber('position')->middleware('throttle:60,1,carnet-ecritures');
                    // Copie privée des verres appréciés sans compte sur cet appareil, sur demande seulement (décision 0062).
                    Route::post('{event}/appareil/carnet', [TastingParticipationController::class, 'deviceToNotebook'])->whereUuid('event')->middleware('throttle:60,1,carnet-ecritures');
                    Route::post('{event}/carnet', [TastingParticipationController::class, 'allToNotebook'])->whereUuid('event')->middleware('throttle:60,1,carnet-ecritures');
                });
            });
        });

        Route::middleware('card')->group(function () {
            // Avis transmis anonymement, sans compte (décision 0056).
            Route::prefix('avis-anonymes')->middleware(['serialize.writes', 'throttle:30,1,carnet-avis-anonymes'])->group(function () {
                Route::post('/', [AnonymousReviewController::class, 'store']);
                Route::put('{key}', [AnonymousReviewController::class, 'update'])->whereUuid('key');
                Route::delete('{key}', [AnonymousReviewController::class, 'destroy'])->whereUuid('key');
            });

            Route::middleware('guest.identity')->group(function () {
                Route::put('mot-de-passe', [GuestIdentityController::class, 'setPassword'])->middleware(['serialize.writes', 'throttle:10,1,carnet-mdp-choix']);
                Route::post('sessions/fermeture', [GuestIdentityController::class, 'closeOthers']);
                Route::delete('/', [GuestIdentityController::class, 'destroy']);

                // Analyse du profil par l'IA (décision 0096) : le verrou des écritures n'est pris que pour l'enregistrer.
                Route::post('carnet/profil/analyse', [NotebookController::class, 'analyseProfile'])->middleware('throttle:6,1,carnet-analyse');

                // Mon carnet (lot 3c, décision 0021) : dégustations et favoris de l'invité.
                Route::prefix('carnet')->middleware('serialize.writes')->group(function () {
                    Route::get('/', [NotebookController::class, 'index']);
                    // Profil gustatif facultatif (lot 3d, décision 0022).
                    Route::get('profil', [NotebookController::class, 'profile']);
                    Route::put('profil', [NotebookController::class, 'updateProfile'])->middleware('throttle:60,1,carnet-ecritures');
                    Route::get('export', [NotebookController::class, 'export']);
                    Route::post('rattachement', [NotebookController::class, 'attach'])->middleware('throttle:20,1,carnet-rattachement');
                    Route::post('degustations', [NotebookController::class, 'store'])->middleware('throttle:60,1,carnet-ecritures');
                    Route::put('degustations/{tasting}', [NotebookController::class, 'update'])->whereUuid('tasting');
                    Route::delete('degustations/{tasting}', [NotebookController::class, 'destroy'])->whereUuid('tasting');
                    Route::put('favoris/{bottle}', [NotebookController::class, 'favorite'])->whereUuid('bottle');
                    Route::delete('favoris/{bottle}', [NotebookController::class, 'unfavorite'])->whereUuid('bottle');
                    Route::delete('favoris-enregistres/{favorite}', [NotebookController::class, 'destroyFavorite'])->whereUuid('favorite');
                });
            });
        });
    });
});

Route::get('media/{media}', [MediaController::class, 'show'])->name('media.show');

/*
| Administration (Lionel). Connexion Fortify sous /gestion, TOTP obligatoire.
*/
require __DIR__.'/gestion-auth.php';

Route::prefix('gestion')->middleware(['auth', 'two-factor-confirmed'])->group(function () {
    Route::get('/{page?}', AdminPageController::class)
        ->where('page', 'accueil|mes-degustations|acces|carte|collection|plus|parametres|degustations|sommelier|securite|imports|sauvegarde|ia|conseils|invites|avis|statistiques|qualite')
        ->middleware('no-store')
        ->name('gestion');
    Route::get('/imports/{lot}', AdminPageController::class)->whereUuid('lot')->middleware('no-store');
    Route::get('/degustations/nouvelle', AdminPageController::class)->middleware('no-store');
    Route::get('/degustations/{soiree}', AdminPageController::class)->whereUuid('soiree')->middleware('no-store');
    Route::get('/parametres/{reglage}', AdminPageController::class)->where('reglage', 'profil|visibilite|application|avance|types|mots-cles')->middleware('no-store');
    Route::get('/sommelier/{entree}', AdminPageController::class)->where('entree', 'gouts|conseils|envies')->middleware('no-store');
    Route::get('/sommelier/envies/{vue}', AdminPageController::class)->where('vue', 'ajouter|[0-9a-f-]{36}')->middleware('no-store');
    // Modèle de détourage local (décision 0029, lot 5c) : servi à l'administrateur seulement.
    Route::get('/modeles/detourage/{model}', CutoutModelController::class)->where('model', '[a-z0-9-]+\.onnx');

    // Aperçus des e-mails (décision 0058) : exemples fictifs, absents en production.
    Route::get('/apercus-emails', [MailPreviewController::class, 'index'])->middleware('no-store')->name('gestion.apercus-emails');
    Route::get('/apercus-emails/{model}/{format}', [MailPreviewController::class, 'show'])->where(['model' => '[a-z-]+', 'format' => 'html|texte'])
        ->middleware('no-store')->name('gestion.apercus-emails.modele');

    // Écritures sérialisées avec la restauration (décision 0016) : rien ne s'intercale pendant un remplacement.
    Route::prefix('api')->middleware(['no-store', 'serialize.writes'])->group(function () {
        // Lot 8b : hôtes de la collection (nom affiché de l'hôte connecté seulement).
        Route::get('hotes', [HostController::class, 'index']);
        Route::put('hotes/moi', [HostController::class, 'updateMe']);
        // Collection (sous-lot 1b-B). Toutes les routes : administrateur avec TOTP confirmé.
        Route::prefix('collection')->group(function () {
            Route::get('meta', [ReferenceController::class, 'meta']);
            Route::get('bottles', [BottleController::class, 'index']);
            Route::post('bottles', [BottleController::class, 'store']);
            Route::get('carte', [BottleController::class, 'card']);
            Route::post('duplicates', [BottleController::class, 'checkDuplicates']);
            Route::post('bulk', BulkController::class);
            Route::get('bottles/{bottle}', [BottleController::class, 'show']);
            Route::put('bottles/{bottle}', [BottleController::class, 'update']);
            Route::post('bottles/{bottle}/archive', [BottleController::class, 'archive']);
            Route::post('bottles/{bottle}/restore', [BottleController::class, 'restore']);
            Route::get('bottles/{bottle}/deletion-impact', [BottleController::class, 'deletionImpact']);
            Route::get('bottles/{bottle}/qualite', [QualityController::class, 'bottle']);
            Route::delete('bottles/{bottle}', [BottleController::class, 'destroy'])->middleware('password.confirm');
            Route::post('bottles/{bottle}/photo', [BottleController::class, 'photo']);
            Route::delete('bottles/{bottle}/photo', [BottleController::class, 'destroyPhoto']);
            // Classement contrôlé (lot 9B, décision 0049) : propositions simulées, réutilisation exacte, création justifiée.
            Route::get('bottles/{bottle}/classement', [ClassificationController::class, 'suggest']);
            Route::post('bottles/{bottle}/classement', [ClassificationController::class, 'apply'])->middleware('throttle:60,1,classement');
            Route::post('referentiel/correspondance', [ClassificationController::class, 'match'])->middleware('throttle:60,1,referentiel');
            Route::get('referentiel/incoherences', [ClassificationController::class, 'inconsistencies']);
            Route::post('bottles/{bottle}/photo/cadrage', [BottleController::class, 'reframePhoto'])->middleware('throttle:30,1,cadrage');
            Route::post('bottles/{bottle}/visuals/{media}/approve', [BottleController::class, 'approveVisual'])->whereUuid('media');
            // Détourage automatique local (décision 0029) : masque calculé sur l'appareil, sans IA externe.
            Route::post('bottles/{bottle}/photo/source', [ProductPhotoController::class, 'store'])->middleware('throttle:10,1,photo-source');
            Route::post('bottles/{bottle}/photo/retour', [ProductPhotoController::class, 'restore'])->middleware('throttle:20,1,photo-retour');
            Route::post('bottles/{bottle}/photo/contre-etiquette', [ProductPhotoController::class, 'backLabel'])->middleware('throttle:20,1,contre-etiquette');
            Route::post('bottles/{bottle}/detourage', [CutoutController::class, 'store'])->middleware('throttle:20,1,detourage');
            Route::post('bottles/{bottle}/detourage/validation', [CutoutController::class, 'approve']);
            Route::post('bottles/{bottle}/detourage/refus', [CutoutController::class, 'refuse']);
            // « Mes dégustations » (lot 7b) : historique de mes évaluations, toutes bouteilles confondues.
            Route::get('evaluations', [OwnerDataController::class, 'history']);
            // Évaluations inachevées (décision 0073) : privées à leur auteur, jamais publiées.
            Route::get('evaluations/brouillons', [RatingDraftController::class, 'index']);
            Route::get('bottles/{bottle}/brouillon', [RatingDraftController::class, 'show']);
            Route::put('bottles/{bottle}/brouillon', [RatingDraftController::class, 'update'])->middleware('throttle:120,1,brouillon-evaluation');
            Route::delete('bottles/{bottle}/brouillon', [RatingDraftController::class, 'destroy']);
            Route::post('bottles/{bottle}/ratings', [OwnerDataController::class, 'storeRating']);
            Route::put('bottles/{bottle}/ratings/{rating}', [OwnerDataController::class, 'updateRating']);
            Route::delete('bottles/{bottle}/ratings/{rating}', [OwnerDataController::class, 'destroyRating']);
            Route::put('bottles/{bottle}/ratings/{rating}/carte', [OwnerDataController::class, 'ratingCard']);
            Route::put('bottles/{bottle}/owner-note', [OwnerDataController::class, 'updateNote']);
            Route::post('bottles/{bottle}/acquisitions', [OwnerDataController::class, 'storeAcquisition']);
            Route::put('bottles/{bottle}/acquisitions/{acquisition}', [OwnerDataController::class, 'updateAcquisition']);
            Route::delete('bottles/{bottle}/acquisitions/{acquisition}', [OwnerDataController::class, 'destroyAcquisition']);

            Route::get('settings', [ReferenceController::class, 'settings']);
            Route::put('settings', [ReferenceController::class, 'updateSettings']);
            Route::get('preview', [ReferenceController::class, 'preview']);
            Route::post('categories', [ReferenceController::class, 'storeCategory']);
            Route::put('categories/{category:slug}', [ReferenceController::class, 'updateCategory']);
            Route::delete('categories/{category:slug}', [ReferenceController::class, 'destroyCategory']);
            Route::put('tags/{tag}', [ReferenceController::class, 'updateTag']);
            Route::delete('tags/{tag}', [ReferenceController::class, 'destroyTag']);
            Route::post('tags/{tag}/synonyms', [ReferenceController::class, 'storeSynonym']);
            Route::put('synonyms/{synonym}', [ReferenceController::class, 'updateSynonym']);
            Route::delete('synonyms/{synonym}', [ReferenceController::class, 'destroySynonym']);
        });

        // Imports (lot 1c-2) : appliquer et annuler exigent une confirmation récente.
        Route::prefix('imports')->group(function () {
            Route::get('/', [ImportController::class, 'index']);
            Route::post('/', [ImportController::class, 'store']);
            Route::get('{batch}', [ImportController::class, 'show']);
            Route::delete('{batch}', [ImportController::class, 'destroy']);
            Route::get('{batch}/items/{record}/media/{media}', [ImportController::class, 'media']);
            Route::put('{batch}/items/{record}', [ImportController::class, 'update']);
            Route::put('{batch}/items/{record}/target', [ImportController::class, 'target']);
            Route::post('{batch}/refresh', [ImportController::class, 'refresh']);
            Route::post('{batch}/apply', [ImportController::class, 'apply'])->middleware('password.confirm');
            Route::get('{batch}/revert', [ImportController::class, 'revertPreview']);
            Route::post('{batch}/revert', [ImportController::class, 'revert'])->middleware('password.confirm');
        });

        // Sauvegarde (sous-lot 1b-D) : tout exige une confirmation récente ; journalisé.
        Route::prefix('exports')->middleware('password.confirm')->group(function () {
            Route::get('/', [ExportController::class, 'index']);
            Route::post('/', [ExportController::class, 'store']);
            Route::get('{name}', [ExportController::class, 'download'])->where('name', '[A-Za-z0-9.-]+');
            Route::delete('{name}', [ExportController::class, 'destroy'])->where('name', '[A-Za-z0-9.-]+');
        });

        // Restauration d'une sauvegarde (distincte de l'import ETIF) : confirmation récente, puis renforcée pour l'appliquer.
        Route::prefix('restaurations')->middleware('password.confirm')->group(function () {
            Route::get('derniere', [RestoreController::class, 'last']);
            Route::post('televersement', [RestoreController::class, 'upload']);
            Route::post('analyse', [RestoreController::class, 'analyse'])->middleware('throttle:10,1,restauration-controle');
            Route::post('/', [RestoreController::class, 'apply'])->middleware(['strong.confirm', 'throttle:5,1,restauration-application']);
        });

        // Invités Mon carnet (lot 3b) : liste et effacement sous confirmation récente.
        Route::prefix('invites')->group(function () {
            Route::get('/', [GuestController::class, 'index']);
            Route::post('{guest}/lien', [GuestController::class, 'sendLink'])->whereUuid('guest')->middleware(['password.confirm', 'throttle:10,1,invites-lien']);
            Route::delete('{guest}', [GuestController::class, 'destroy'])->whereUuid('guest')->middleware('password.confirm');
        });

        // Statistiques privées (lot 4d, décision 0027) : lecture seule.
        Route::get('statistiques', [StatisticsController::class, 'index']);

        // Contrôle qualité des fiches (lot 5b, décision 0032) : lecture seule, sans IA.
        Route::get('qualite', [QualityController::class, 'index']);

        // Avis invités (lot 3e, CDC §5) : lecture seule des carnets et des profils activés.
        Route::get('avis', [GuestReviewController::class, 'index']);
        Route::delete('avis/anonymes/{review}', [GuestReviewController::class, 'destroyAnonymous'])->whereUuid('review')->middleware('throttle:30,1,avis-anonymes');

        // Appels directs du moteur réel (décision 0065) : le verrou des écritures n'est pris que pour réserver le coût.
        Route::prefix('ia-directe')->withoutMiddleware('serialize.writes')->group(function () {
            Route::get('/', [LiveAiController::class, 'status']);
            Route::post('lecture', [LiveAiController::class, 'reading'])->middleware('throttle:6,1,ia-lecture');
            Route::post('envies/{idea}', [LiveAiController::class, 'offer'])->whereUuid('idea')->middleware('throttle:6,1,ia-offre');
            // Offre et suggestions (décision 0071).
            Route::post('identification', [LiveAiController::class, 'identify'])->middleware('throttle:6,1,ia-identification');
            Route::post('offre', [LiveAiController::class, 'offerResearch'])->middleware('throttle:6,1,ia-offre-recherche');
            Route::post('capture', [LiveAiController::class, 'capture'])->middleware('throttle:6,1,ia-capture');
            Route::post('etiquettes', [LiveAiController::class, 'labels'])->middleware('throttle:6,1,ia-etiquettes');
            Route::post('recherche', [LiveAiController::class, 'research'])->middleware('throttle:6,1,ia-recherche');
            Route::post('suggestion', [LiveAiController::class, 'suggest'])->middleware('throttle:6,1,ia-suggestion');
            Route::post('degustations/{event}', [LiveAiController::class, 'route'])->whereUuid('event')->middleware('throttle:6,1,ia-parcours');
        });

        // Dégustations organisées (lot 6e-1, décision 0036) : gestion seulement, aucune route invitée.
        Route::prefix('degustations')->group(function () {
            Route::get('/', [TastingEventController::class, 'index']);
            Route::post('/', [TastingEventController::class, 'store'])->middleware('throttle:30,1,degustations');
            Route::get('{event}', [TastingEventController::class, 'show'])->whereUuid('event');
            Route::put('{event}', [TastingEventController::class, 'update'])->whereUuid('event');
            Route::delete('{event}', [TastingEventController::class, 'destroy'])->whereUuid('event');
            Route::post('{event}/duplication', [TastingEventController::class, 'duplicate'])->whereUuid('event')->middleware('throttle:20,1,degustations-duplication');
            Route::post('{event}/bouteilles', [TastingEventController::class, 'addBottle'])->whereUuid('event');
            Route::delete('{event}/bouteilles/{item}', [TastingEventController::class, 'removeBottle'])->whereUuid('event')->whereNumber('item');
            Route::put('{event}/ordre', [TastingEventController::class, 'reorder'])->whereUuid('event');
            // Parcours proposé (lot 9F) : lecture seule, puis application explicite sur une dégustation vide.
            Route::get('{event}/parcours', [TastingEventController::class, 'proposeRoute'])->whereUuid('event')->middleware('throttle:30,1,degustations-parcours');
            Route::post('{event}/parcours', [TastingEventController::class, 'applyRoute'])->whereUuid('event')->middleware('throttle:30,1,degustations-parcours-application');
            Route::put('{event}/bouteilles/{item}/revelation', [TastingEventController::class, 'reveal'])->whereUuid('event')->whereNumber('item');
            Route::put('{event}/etape', [TastingEventController::class, 'step'])->whereUuid('event');
            Route::put('{event}/resultats', [TastingEventController::class, 'showResults'])->whereUuid('event');
            Route::post('{event}/revelation-suivante', [TastingEventController::class, 'revealNext'])->whereUuid('event');
            // Lien de participation des invités (lot 6e-2) : révélé une fois, sous confirmation récente comme les QR de la carte.
            // Invités choisis et accès (décision 0062).
            Route::post('{event}/participants', [TastingEventController::class, 'invite'])->whereUuid('event')->middleware('throttle:30,1,degustations-invites');
            Route::put('{event}/appareils/{device}', [TastingEventController::class, 'deviceAccess'])->whereUuid('event')->whereNumber('device');
            Route::put('{event}/participants/{participant}', [TastingEventController::class, 'participantAccess'])->whereUuid('event')->whereNumber('participant');
            Route::put('{event}/acces', [TastingEventController::class, 'access'])->whereUuid('event');
            Route::post('{event}/lien', [TastingEventController::class, 'createLink'])->whereUuid('event')->middleware('password.confirm');
            Route::delete('{event}/lien', [TastingEventController::class, 'revokeLink'])->whereUuid('event');
        });

        // Conseils d'achat (lot 4, socle local, décision 0019) : lecture et analyse, sans écriture.
        Route::prefix('conseils')->group(function () {
            Route::get('profil', [AdviceController::class, 'profile']);
            Route::post('analyse', [AdviceController::class, 'analyse'])->middleware('throttle:30,1,conseils-analyse');
            // Offre par nom ou par lien marchand (décision 0071) : sans écriture, la lecture du site ne tient aucun verrou.
            Route::prefix('offre')->withoutMiddleware('serialize.writes')->group(function () {
                Route::post('nom', [OfferController::class, 'name'])->middleware('throttle:30,1,offre-nom');
                Route::post('lien', [OfferController::class, 'link'])->middleware('throttle:10,1,offre-lien');
                Route::post('prix', [OfferController::class, 'prices'])->middleware('throttle:20,1,offre-prix');
                Route::post('budget', [OfferController::class, 'budget'])->middleware('throttle:4,1,offre-budget');
                Route::get('image/{token}', [OfferController::class, 'image'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1,offre-image');
            });
            // Mon sommelier en trois entrées (mandat du 27.12) : suggestion locale et retours sur le profil.
            Route::post('suggestion', [AdviceController::class, 'suggest'])->middleware('throttle:30,1,conseils-suggestion');
            // Lot 9C : lecture « sommelier » (moteur simulé), sans écriture.
            Route::get('lecture', [AdviceController::class, 'reading'])->middleware('throttle:60,1,conseils-lecture');
            Route::put('niveaux', [AdviceController::class, 'saveLevels'])->middleware(['serialize.writes', 'throttle:60,1,conseils-niveaux']);
            Route::put('retours', [AdviceController::class, 'saveFeedback'])->middleware(['serialize.writes', 'throttle:60,1,conseils-retours']);
            // Liste d'envies et analyses conservées (lot 4b, décision 0024).
            Route::prefix('envies')->middleware('serialize.writes')->group(function () {
                Route::get('/', [PurchaseIdeaController::class, 'index']);
                Route::post('/', [PurchaseIdeaController::class, 'store'])->middleware('throttle:30,1,envies');
                Route::put('{idea}', [PurchaseIdeaController::class, 'update'])->whereUuid('idea');
                Route::put('{idea}/enrichissement', [PurchaseIdeaController::class, 'enrich'])->whereUuid('idea')->middleware('throttle:30,1,envies-enrichissement');
                Route::get('{idea}/photo', [PurchaseIdeaController::class, 'showPhoto'])->whereUuid('idea');
                Route::post('{idea}/photo', [PurchaseIdeaController::class, 'photo'])->whereUuid('idea')->middleware('throttle:30,1,envies-photo');
                Route::delete('{idea}/photo', [PurchaseIdeaController::class, 'removePhoto'])->whereUuid('idea');
                Route::post('{idea}/analyse', [PurchaseIdeaController::class, 'reanalyse'])->whereUuid('idea')->middleware('throttle:30,1,envies');
                Route::post('{idea}/fiche', [PurchaseIdeaController::class, 'convert'])->whereUuid('idea');
                // Lot 9E : prix indicatifs suisses sourcés et datés, recherche préparée (moteur simulé).
                Route::post('{idea}/prix', [PurchaseIdeaController::class, 'addPrice'])->whereUuid('idea')->middleware('throttle:30,1,envies-prix');
                Route::delete('{idea}/prix/{price}', [PurchaseIdeaController::class, 'removePrice'])->whereUuid('idea')->whereUuid('price');
                Route::post('{idea}/prix/recherche', [PurchaseIdeaController::class, 'researchPrices'])->whereUuid('idea')->middleware('throttle:10,1,envies-prix-recherche');
                Route::delete('{idea}', [PurchaseIdeaController::class, 'destroy'])->whereUuid('idea');
            });
        });

        // Saisie assistée (lot 2a, décision 0017) : réglages, coûts et jeton sous confirmation récente.
        Route::prefix('ia')->group(function () {
            Route::get('/', [AiController::class, 'index']);
            Route::get('historique', [AiController::class, 'history'])->middleware('throttle:60,1,ia-historique');
            Route::post('demandes', [AiController::class, 'request'])->middleware('throttle:30,1,ia-demandes');
            // Demandes en cours et propositions à revoir, affichées dans la fiche, l'ajout et le contrôle qualité (décision 0077).
            Route::get('demandes', [AiController::class, 'jobs']);
            Route::post('recette', [AiController::class, 'openTrial'])->middleware(ConfirmTimedOpening::class);
            // Refermer ne demande aucune confirmation : c'est l'arrêt immédiat.
            Route::delete('recette', [AiController::class, 'closeTrial']);
            // IA de la carte pour les invités (décision 0081) : accord exprès d'un hôte, coupure immédiate.
            Route::post('invites', [AiController::class, 'openGuests'])->middleware(ConfirmTimedOpening::class);
            Route::delete('invites', [AiController::class, 'closeGuests']);
            Route::post('envois', [AiController::class, 'launch'])->middleware('throttle:10,1,ia-envois');
            Route::post('demandes/{job}/annulation', [AiController::class, 'cancel'])->whereUuid('job');
            Route::post('photos', [AiController::class, 'photos'])->middleware('throttle:10,1,ia-photos');
            Route::get('demandes/{job}', [AiController::class, 'show'])->whereUuid('job');
            Route::post('demandes/{job}/decisions', [AiController::class, 'decide'])->whereUuid('job');
            Route::post('audit', [AiController::class, 'audit'])->middleware('throttle:10,1,ia-audit');
            // Actions qualité (lot 6g) : estimation sans appel, puis préparation des demandes validées.
            Route::post('qualite/estimation', [QualityActionController::class, 'estimate'])->middleware('throttle:30,1,ia-qualite');
            Route::post('qualite/demandes', [QualityActionController::class, 'prepare'])->middleware('throttle:10,1,ia-qualite-demandes');
            Route::post('demandes/{job}/visuel/validation', [AiController::class, 'approveVisual'])->whereUuid('job');
            Route::post('demandes/{job}/visuel/refus', [AiController::class, 'refuseVisual'])->whereUuid('job');
            Route::post('brouillons/{bottle}/sortie-simulation', [AiController::class, 'leaveSimulation'])->whereUuid('bottle');
            Route::middleware('password.confirm')->group(function () {
                Route::put('reglages', [AiController::class, 'updateSettings']);
                Route::put('demandes/{job}/cout-reel', [AiController::class, 'actualCost'])->whereUuid('job');
                Route::post('jetons', [AiController::class, 'createToken']);
                Route::post('jetons/{token}/revocation', [AiController::class, 'revokeToken'])->whereNumber('token');
            });
        });

        Route::get('card-links', [CardLinkController::class, 'index']);
        // QR du bar désigné, lui seul : TOTP confirmé, sans confirmation récente (décision 0055, 28.12).
        Route::get('card-links/bar/qr.svg', [CardLinkController::class, 'barQr'])->middleware('throttle:30,1,carte-qr-bar');
        // Création, désignation du QR du bar, autres QR, renouvellement, révocation et adresse en clair : confirmation récente (mot de passe + TOTP) exigée.
        Route::middleware('password.confirm')->group(function () {
            Route::post('card-links', [CardLinkController::class, 'store']);
            Route::post('card-links/{link}/bar', [CardLinkController::class, 'bar']);
            Route::get('card-links/{link}/qr.svg', [CardLinkController::class, 'qr']);
            Route::post('card-links/{link}/revoke', [CardLinkController::class, 'revoke']);
            Route::post('card-links/{link}/renew', [CardLinkController::class, 'renew']);
            Route::get('card-links/{link}/url', [CardLinkController::class, 'url']);
            Route::delete('passkeys/{passkey}', [PasskeyController::class, 'destroy']);
            Route::post('sessions/close-others', [PasskeyController::class, 'closeOtherSessions']);
        });

        // Clés d'accès. Inscription : confirmation récente par mot de passe + TOTP uniquement.
        Route::get('passkeys', [PasskeyController::class, 'index']);
        Route::middleware(['strong.confirm', 'throttle:passkey'])->group(function () {
            Route::post('passkeys/options', [PasskeyController::class, 'options']);
            Route::post('passkeys', [PasskeyController::class, 'store']);
        });
    });
});
