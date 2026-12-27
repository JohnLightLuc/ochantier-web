<?php

use App\Http\Controllers\AdminAccountController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\Auth\CommercialActivationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\ClaimController;
use App\Http\Controllers\ClosingController;
use App\Http\Controllers\ContractOfferController;
use App\Http\Controllers\ContractOfferDecisionController;
use App\Http\Controllers\ContractorController;
use App\Http\Controllers\ContractorReviewController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DisputeController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\LandingContentController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\MatchingController;
use App\Http\Controllers\NeedController;
use App\Http\Controllers\NeedDecisionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PayoutController;
use App\Http\Controllers\PromoterController;
use App\Http\Controllers\PromoterFormController;
use App\Http\Controllers\PromoterReviewController;
use App\Http\Controllers\ProRulesController;
use App\Http\Controllers\QuoteRequestController;
use App\Http\Controllers\QuoteRequestDecisionController;
use App\Http\Controllers\RatingController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalesAgentAccessController;
use App\Http\Controllers\SalesAgentController;
use App\Http\Controllers\SalesAgentFormController;
use App\Http\Controllers\SalesRankingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteDecisionController;
use App\Http\Controllers\StaffingRequestController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\WorkerController;
use App\Http\Controllers\WorkerFormController;
use App\Http\Controllers\WorkerStatusController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->middleware('throttle:6,1')->name('login.store');

    Route::get('/connexion/verification', [OtpController::class, 'create'])->name('login.otp');
    Route::post('/connexion/verification', [OtpController::class, 'store'])->middleware('throttle:6,1')->name('login.otp.store');
    Route::post('/connexion/verification/renvoi', [OtpController::class, 'resend'])->middleware('throttle:6,1')->name('login.otp.resend');

    Route::get('/mot-de-passe-oublie', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/mot-de-passe-oublie', [PasswordResetLinkController::class, 'store'])->middleware('throttle:6,1')->name('password.email');

    // Lien reçu par e-mail (adresse fixée côté API : ADMIN_PASSWORD_RESET_URL).
    Route::get('/reinitialiser-mot-de-passe', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reinitialiser-mot-de-passe', [NewPasswordController::class, 'store'])->middleware('throttle:6,1')->name('password.store');
});

// Lien reçu par un commercial (adresse fixée côté API : COMMERCIAL_ACTIVATION_URL).
Route::get('/activation-commercial', [CommercialActivationController::class, 'create'])->name('commercial-activation');
Route::post('/activation-commercial', [CommercialActivationController::class, 'store'])->middleware('throttle:6,1')->name('commercial-activation.store');

Route::middleware('auth')->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/mot-de-passe/nouveau', [PasswordController::class, 'create'])->name('password.change');
    Route::put('/mot-de-passe', [PasswordController::class, 'update'])->middleware('throttle:6,1')->name('password.update');
});

Route::middleware(['auth', 'password.changed'])->group(function () {

    Route::get('/', DashboardController::class)->name('dashboard');

    // Promoteurs : données de l’API (api/v1/admin/promoters). Liste, fiche et ses onglets, création, modification
    // et décisions sur le dossier.
    Route::prefix('promoteurs')->name('promoters.')->group(function () {
        Route::get('/', [PromoterController::class, 'index'])->name('index');
        Route::get('/export', [PromoterController::class, 'export'])->name('export');
        Route::get('/nouveau', [PromoterFormController::class, 'create'])->name('create');
        Route::post('/', [PromoterFormController::class, 'store'])->name('store');
        Route::post('/validation-groupee', [PromoterReviewController::class, 'approveMany'])->name('validate-many');

        Route::prefix('{promoter}')->whereUuid('promoter')->group(function () {
            Route::get('/modifier', [PromoterFormController::class, 'edit'])->name('edit');
            Route::patch('/', [PromoterFormController::class, 'update'])->name('update');
            Route::post('/documents', [PromoterFormController::class, 'storeDocument'])->name('documents.store');
            Route::post('/validation', [PromoterReviewController::class, 'approve'])->name('validate');
            Route::post('/corrections', [PromoterReviewController::class, 'requestCorrections'])->name('corrections');
            Route::post('/refus', [PromoterReviewController::class, 'reject'])->name('reject');
            Route::post('/suspension', [PromoterReviewController::class, 'suspend'])->name('suspend');
            Route::delete('/suspension', [PromoterReviewController::class, 'reactivate'])->name('reactivate');
            Route::post('/notifications', [PromoterReviewController::class, 'message'])->name('notify');
            Route::post('/documents/{document}/validation', [PromoterReviewController::class, 'approveDocument'])->whereUuid('document')->name('documents.approve');
            Route::post('/documents/{document}/rejet', [PromoterReviewController::class, 'rejectDocument'])->whereUuid('document')->name('documents.reject');

            Route::get('/{tab?}/{item?}', [PromoterController::class, 'show'])
                ->where(['tab' => 'kyc|chantiers|offres|paiements|avis|activite', 'item' => '[A-Za-z0-9_-]+'])
                ->name('show');
        });

        Route::get('/{promoter}/{rest?}', [PromoterController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Ouvriers : données de l’API (api/v1/admin/workers). Liste, création et modification, fiche, contrôle du dossier
    // (pièces, validation, corrections, refus), suspension et exclusion.
    Route::prefix('ouvriers')->name('workers.')->group(function () {
        Route::get('/', [WorkerController::class, 'index'])->name('index');
        Route::get('/export', [WorkerController::class, 'export'])->name('export');
        Route::post('/validation-groupee', [WorkerStatusController::class, 'approveMany'])->name('validate-many');
        Route::get('/nouveau', [WorkerFormController::class, 'create'])->name('create');
        Route::post('/', [WorkerFormController::class, 'store'])->name('store');

        Route::prefix('{worker}')->whereUuid('worker')->group(function () {
            Route::get('/modifier', [WorkerFormController::class, 'edit'])->name('edit');
            Route::patch('/', [WorkerFormController::class, 'update'])->name('update');
            Route::post('/documents', [WorkerFormController::class, 'storeDocument'])->name('documents.store');
            Route::post('/validation', [WorkerStatusController::class, 'approve'])->name('validate');
            Route::post('/corrections', [WorkerStatusController::class, 'requestCorrections'])->name('corrections');
            Route::post('/rejet', [WorkerStatusController::class, 'reject'])->name('reject');
            Route::post('/suspension', [WorkerStatusController::class, 'suspend'])->name('suspend');
            Route::delete('/suspension', [WorkerStatusController::class, 'reactivate'])->name('reactivate');
            Route::post('/exclusion', [WorkerStatusController::class, 'exclude'])->name('exclude');
            Route::post('/documents/{document}/validation', [WorkerStatusController::class, 'approveDocument'])->whereUuid('document')->name('documents.approve');
            Route::post('/documents/{document}/rejet', [WorkerStatusController::class, 'rejectDocument'])->whereUuid('document')->name('documents.reject');

            Route::get('/{tab?}', [WorkerController::class, 'show'])
                ->where('tab', 'identite-documents|metiers-competences|disponibilites|affectations|pointages|paiements|avis|remplacements|historique')
                ->name('show');
        });

        Route::get('/{worker}/{rest?}', [WorkerController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Commerciaux : données de l’API (api/v1/admin/commercials). Liste, fiche et décisions sur le compte.
    Route::prefix('commerciaux')->name('sales-agents.')->group(function () {
        Route::get('/', [SalesAgentController::class, 'index'])->name('index');
        Route::get('/export', [SalesAgentController::class, 'export'])->name('export');
        Route::get('/nouveau', [SalesAgentFormController::class, 'create'])->name('create');
        Route::post('/', [SalesAgentFormController::class, 'store'])->name('store');

        Route::get('/classement/export', [SalesRankingController::class, 'export'])->name('ranking.export');
        Route::post('/classement/cloture', [SalesRankingController::class, 'close'])->name('ranking.close');
        Route::post('/classement/publication', [SalesRankingController::class, 'publish'])->name('ranking.publish');
        Route::get('/classement', [SalesRankingController::class, 'show'])->name('ranking.show');

        Route::prefix('{commercial}')->whereUuid('commercial')->group(function () {
            Route::get('/modifier', [SalesAgentFormController::class, 'edit'])->name('edit');
            Route::patch('/', [SalesAgentFormController::class, 'update'])->name('update');
            Route::post('/documents', [SalesAgentFormController::class, 'storeDocument'])->name('documents.store');
            Route::post('/documents/{document}/validation', [SalesAgentAccessController::class, 'approveDocument'])->whereUuid('document')->name('documents.approve');
            Route::post('/documents/{document}/rejet', [SalesAgentAccessController::class, 'rejectDocument'])->whereUuid('document')->name('documents.reject');
            Route::post('/lien-acces', [SalesAgentAccessController::class, 'sendLink'])->name('link.send');
            Route::delete('/lien-acces', [SalesAgentAccessController::class, 'revokeLink'])->name('link.revoke');
            Route::delete('/sessions/{session?}', [SalesAgentAccessController::class, 'revokeSessions'])->whereUuid('session')->name('sessions.revoke');
            Route::post('/ouvriers/transfert', [SalesAgentAccessController::class, 'transfer'])->name('workers.transfer');
            Route::post('/zones', [SalesAgentAccessController::class, 'addZone'])->name('zones.store');
            Route::delete('/zones/{commune}', [SalesAgentAccessController::class, 'removeZone'])->whereUuid('commune')->name('zones.destroy');
            Route::post('/demandes-zone/{zoneRequest}/acceptation', [SalesAgentAccessController::class, 'acceptZoneRequest'])->whereUuid('zoneRequest')->name('zone-requests.accept');
            Route::post('/demandes-zone/{zoneRequest}/refus', [SalesAgentAccessController::class, 'refuseZoneRequest'])->whereUuid('zoneRequest')->name('zone-requests.refuse');
            Route::post('/objectifs', [SalesAgentAccessController::class, 'saveObjective'])->name('objectives.save');
            Route::post('/ajustements', [SalesAgentAccessController::class, 'proposeAdjustment'])->name('adjustments.store');
            Route::post('/ajustements/{adjustment}/approbation', [SalesAgentAccessController::class, 'approveAdjustment'])->whereUuid('adjustment')->name('adjustments.approve');
            Route::post('/ajustements/{adjustment}/refus', [SalesAgentAccessController::class, 'refuseAdjustment'])->whereUuid('adjustment')->name('adjustments.refuse');
            Route::post('/appreciations', [SalesAgentAccessController::class, 'storeAppreciation'])->name('appreciations.store');
            Route::post('/notifications', [SalesAgentAccessController::class, 'notify'])->name('notify');
            Route::post('/suspension', [SalesAgentAccessController::class, 'suspend'])->name('suspend');
            Route::post('/reactivation', [SalesAgentAccessController::class, 'reactivate'])->name('reactivate');
            Route::post('/fin-de-contrat', [SalesAgentAccessController::class, 'terminate'])->name('terminate');
            Route::get('/{tab?}', [SalesAgentController::class, 'show'])->where('tab', 'profil-documents|ouvriers|activite|zones|objectifs|gains|acces-securite|historique')->name('show');
        });

        Route::get('/{commercial}/{rest?}', [SalesAgentController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Chantiers : données de l’API (api/v1/admin/sites). Liste, fiche et décisions.
    Route::prefix('chantiers')->name('sites.')->group(function () {
        Route::get('/', [SiteController::class, 'index'])->name('index');
        Route::get('/export', [SiteController::class, 'export'])->name('export');

        Route::prefix('{site}')->whereUuid('site')->group(function () {
            Route::post('/suspension', [SiteDecisionController::class, 'suspend'])->name('suspend');
            Route::delete('/suspension', [SiteDecisionController::class, 'resume'])->name('resume');
            Route::post('/annulation', [SiteDecisionController::class, 'cancel'])->name('cancel');
            Route::post('/cloture', [SiteDecisionController::class, 'close'])->name('close');
            Route::post('/archivage', [SiteDecisionController::class, 'archive'])->name('archive');
            Route::post('/incidents', [SiteDecisionController::class, 'declareIncident'])->name('incidents.store');
            Route::post('/incidents/{incident}/prise-en-charge', [SiteDecisionController::class, 'startIncident'])->whereUuid('incident')->name('incidents.start');
            Route::post('/incidents/{incident}/resolution', [SiteDecisionController::class, 'resolveIncident'])->whereUuid('incident')->name('incidents.resolve');
            Route::get('/{tab?}', [SiteController::class, 'show'])->where('tab', 'equipe|incidents|documents|historique')->name('show');
        });

        Route::get('/{site}/{rest?}', [SiteController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Entrepreneurs / Techniciens (O’CHANTIER PRO) : données de l’API (api/v1/admin/contractors). Liste, fiche,
    // contrôle du dossier KYB/KYC et de chaque pièce, suspension.
    Route::prefix('entrepreneurs')->name('contractors.')->group(function () {
        Route::get('/', [ContractorController::class, 'index'])->name('index');
        Route::post('/regles', [ProRulesController::class, 'update'])->name('rules');

        Route::prefix('{contractor}')->whereUuid('contractor')->group(function () {
            Route::post('/validation', [ContractorReviewController::class, 'approve'])->name('validate');
            Route::post('/complement', [ContractorReviewController::class, 'requestCorrections'])->name('corrections');
            Route::post('/rejet', [ContractorReviewController::class, 'reject'])->name('reject');
            Route::post('/suspension', [ContractorReviewController::class, 'suspend'])->name('suspend');
            Route::delete('/suspension', [ContractorReviewController::class, 'reactivate'])->name('reactivate');
            Route::post('/pieces/{document}/confirmation', [ContractorReviewController::class, 'approveDocument'])->whereUuid('document')->name('documents.approve');
            Route::post('/pieces/{document}/rejet', [ContractorReviewController::class, 'rejectDocument'])->whereUuid('document')->name('documents.reject');
            Route::get('/{tab?}', [ContractorController::class, 'show'])->where('tab', 'pieces|reponses|versements|historique')->name('show');
        });
    });

    // Demandes de devis (O’CHANTIER PRO) : données de l’API (api/v1/admin/quote-requests). Une ligne par métier,
    // fiche, prolongation, annulation et relances.
    Route::prefix('demandes-devis')->name('quotes.')->group(function () {
        Route::get('/', [QuoteRequestController::class, 'index'])->name('index');

        Route::prefix('{quote}')->whereUuid('quote')->group(function () {
            Route::get('/', [QuoteRequestController::class, 'show'])->name('show');
            Route::post('/prolongation', [QuoteRequestDecisionController::class, 'extend'])->name('extend');
            Route::post('/annulation', [QuoteRequestDecisionController::class, 'cancel'])->name('cancel');
            Route::post('/relance', [QuoteRequestDecisionController::class, 'remind'])->name('remind');
            Route::post('/visite', [QuoteRequestDecisionController::class, 'decideVisit'])->name('visit');
        });
    });

    // Offres contractuelles (O’CHANTIER PRO) : données de l’API (api/v1/admin/contract-offers). Liste, fiche,
    // prolongation, relances et annulation avant l’acompte.
    Route::prefix('offres-contractuelles')->name('contract-offers.')->group(function () {
        Route::get('/', [ContractOfferController::class, 'index'])->name('index');

        Route::prefix('{offer}')->whereUuid('offer')->group(function () {
            Route::get('/', [ContractOfferController::class, 'show'])->name('show');
            Route::post('/prolongation', [ContractOfferDecisionController::class, 'extend'])->name('extend');
            Route::post('/annulation', [ContractOfferDecisionController::class, 'cancel'])->name('cancel');
            Route::post('/relance', [ContractOfferDecisionController::class, 'remind'])->name('remind');
        });
    });

    // Landing Page : demandes du site public (api/v1/admin/landing). Candidatures, messages, newsletter.
    Route::prefix('landing-page')->name('landing.')->controller(LandingPageController::class)->group(function () {
        Route::get('/candidatures/{application}', 'application')->whereUuid('application')->name('applications.show');
        Route::post('/candidatures/{application}/prise-en-charge', 'review')->whereUuid('application')->name('applications.review');
        Route::post('/candidatures/{application}/refus', 'refuse')->whereUuid('application')->name('applications.refuse');
        Route::get('/messages/{message}', 'message')->whereUuid('message')->name('messages.show');
        Route::post('/messages/{message}/statut', 'handle')->whereUuid('message')->name('messages.status');
        Route::get('/newsletter/export', 'exportNewsletter')->name('newsletter.export');
        Route::get('/{tab?}', 'index')->where('tab', 'candidatures|messages|newsletter')->name('index');
    });
    Route::prefix('landing-page')->name('landing.')->controller(LandingContentController::class)->group(function () {
        Route::get('/contenu/{section?}', 'edit')->where('section', '[a-z_]+')->name('content');
        Route::put('/contenu/{section}', 'save')->where('section', '[a-z_]+')->name('content.save');
        Route::post('/contenu/{section}/retablir', 'reset')->where('section', '[a-z_]+')->name('content.reset');
        Route::put('/structure', 'layout')->name('content.layout');
        Route::post('/brouillon/annuler', 'discard')->name('content.discard');
        Route::post('/publier', 'publish')->name('content.publish');
        Route::get('/publications', 'versions')->name('versions');
        Route::post('/publications/{number}/restaurer', 'restore')->whereNumber('number')->name('versions.restore');
        Route::post('/fichiers', 'upload')->name('content.upload');
    });

    // Besoins : données de l’API (api/v1/admin/offers). Liste, fiche, onglets et décisions.
    Route::prefix('besoins')->name('needs.')->group(function () {
        Route::get('/', [NeedController::class, 'index'])->name('index');
        Route::get('/export', [NeedController::class, 'export'])->name('export');

        Route::prefix('{need}')->whereUuid('need')->group(function () {
            Route::post('/suspension', [NeedDecisionController::class, 'suspend'])->name('suspend');
            Route::delete('/suspension', [NeedDecisionController::class, 'resume'])->name('resume');
            Route::post('/prolongation', [NeedDecisionController::class, 'extend'])->name('extend');
            Route::post('/annulation', [NeedDecisionController::class, 'cancel'])->name('cancel');
            Route::post('/cloture', [NeedDecisionController::class, 'close'])->name('close');
            Route::get('/{tab?}', [NeedController::class, 'show'])->where('tab', 'ouvriers|documents|historique')->name('show');
        });

        Route::get('/{need}/{rest?}', [NeedController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Matching : données de l’API (api/v1/admin/matching). File des besoins, lancement et résultats.
    Route::prefix('matching')->name('matching.')->group(function () {
        Route::get('/', [MatchingController::class, 'index'])->name('index');
        Route::post('/besoins/{offer}/lancement', [MatchingController::class, 'run'])->whereUuid('offer')->name('run');
        Route::post('/besoins/{offer}/envoi', [MatchingController::class, 'dispatch'])->whereUuid('offer')->name('dispatch');
        Route::post('/suggestions/{suggestion}/contact', [MatchingController::class, 'contact'])->whereUuid('suggestion')->name('contact');
        Route::post('/suggestions/{suggestion}/reponse', [MatchingController::class, 'respond'])->whereUuid('suggestion')->name('respond');
        Route::post('/suggestions/{suggestion}/ecart', [MatchingController::class, 'exclude'])->whereUuid('suggestion')->name('exclude');
        Route::delete('/exclusions/{exclusion}', [MatchingController::class, 'lift'])->whereUuid('exclusion')->name('lift');
        Route::post('/exclusions/{exclusion}/derogation', [MatchingController::class, 'requestDerogation'])->whereUuid('exclusion')->name('derogation');
        Route::post('/derogations/{derogation}/approbation', [MatchingController::class, 'approveDerogation'])->whereUuid('derogation')->name('derogation.approve');
        Route::delete('/derogations/{derogation}', [MatchingController::class, 'revokeDerogation'])->whereUuid('derogation')->name('derogation.revoke');
        Route::get('/besoins/{offer}', [MatchingController::class, 'show'])->whereUuid('offer')->name('show');
        Route::get('/{rest}', [MatchingController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Recherches d’effectifs (O’CHANTIER PRO) : données de l’API (api/v1/admin/staffing-requests). Liste par statut,
    // fiche et envoi de l’offre d’ouvriers.
    Route::prefix('recherches-effectifs')->name('staffing.')->group(function () {
        Route::get('/', [StaffingRequestController::class, 'index'])->name('index');
        Route::get('/{staffing}', [StaffingRequestController::class, 'show'])->whereUuid('staffing')->name('show');
        Route::post('/{staffing}/offre', [StaffingRequestController::class, 'offer'])->whereUuid('staffing')->name('offer');
    });

    // Affectations : données de l’API (api/v1/admin/assignments). Liste, fiche, accord de l’ouvrier et indisponibilité.
    Route::prefix('affectations')->name('assignments.')->group(function () {
        Route::get('/', [AssignmentController::class, 'index'])->name('index');
        Route::get('/export', [AssignmentController::class, 'export'])->name('export');
        Route::post('/remplacements/{replacement}/recherche', [AssignmentController::class, 'searchReplacement'])->whereUuid('replacement')->name('replacement.search');
        Route::post('/remplacements/{replacement}/envoi', [AssignmentController::class, 'sendReplacement'])->whereUuid('replacement')->name('replacement.send');
        Route::post('/{assignment}/indisponibilite', [AssignmentController::class, 'declareUnavailability'])->whereUuid('assignment')->name('unavailability');
        Route::post('/{assignment}/accord', [AssignmentController::class, 'agreement'])->whereUuid('assignment')->name('agreement');
        Route::get('/{assignment}', [AssignmentController::class, 'show'])->whereUuid('assignment')->name('show');
        Route::get('/{rest}', [AssignmentController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    // Pointages : données de l’API (api/v1/admin/attendance). Liste, fiche, relance du promoteur, anomalies et corrections.
    Route::prefix('pointages')->name('attendances.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('/export', [AttendanceController::class, 'export'])->name('export');
        Route::get('/anomalies', [AttendanceController::class, 'anomalies'])->name('anomalies');
        Route::post('/anomalies/{anomaly}/prise-en-charge', [AttendanceController::class, 'startAnomaly'])->whereUuid('anomaly')->name('anomalies.start');
        Route::post('/anomalies/{anomaly}/cloture', [AttendanceController::class, 'closeAnomaly'])->whereUuid('anomaly')->name('anomalies.close');
        Route::get('/corrections', [AttendanceController::class, 'corrections'])->name('corrections');
        Route::post('/corrections/{correction}/approbation', [AttendanceController::class, 'approveCorrection'])->whereUuid('correction')->name('corrections.approve');
        Route::post('/corrections/{correction}/refus', [AttendanceController::class, 'refuseCorrection'])->whereUuid('correction')->name('corrections.refuse');
        Route::post('/{attendance}/corrections', [AttendanceController::class, 'requestCorrection'])->whereUuid('attendance')->name('corrections.store');
        Route::post('/{attendance}/anomalies', [AttendanceController::class, 'reportAnomaly'])->whereUuid('attendance')->name('anomalies.report');
        Route::post('/{attendance}/relance', [AttendanceController::class, 'remind'])->whereUuid('attendance')->name('remind');
        Route::get('/{attendance}', [AttendanceController::class, 'show'])->whereUuid('attendance')->name('show');
        Route::get('/{rest}', [AttendanceController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });

    Route::prefix('paiements')->name('payouts.')->controller(PayoutController::class)->group(function () {
        Route::get('/a-reverser', 'payable')->name('payable');
        Route::post('/a-reverser/lot', 'prepare')->name('prepare');
        Route::get('/reversements', 'index')->name('index');
        Route::get('/reversements/export', 'export')->name('export');
        Route::get('/reversements/{payout}', 'show')->whereUuid('payout')->name('show');
        Route::post('/reversements/{payout}/retrait', 'cancel')->whereUuid('payout')->name('cancel');
        Route::post('/reversements/{payout}/renvoi', 'retry')->whereUuid('payout')->name('retry');
        Route::post('/reversements/{payout}/ajustements', 'propose')->whereUuid('payout')->name('adjustments.store');
        Route::post('/reversements/{payout}/ajustements/{adjustment}/approbation', 'approveAdjustment')->whereUuid(['payout', 'adjustment'])->name('adjustments.approve');
        Route::post('/reversements/{payout}/ajustements/{adjustment}/refus', 'refuseAdjustment')->whereUuid(['payout', 'adjustment'])->name('adjustments.refuse');
        Route::get('/lots', 'batches')->name('batches');
        Route::get('/lots/{batch}', 'batch')->whereUuid('batch')->name('batches.show');
        Route::post('/lots/{batch}/soumission', 'submit')->whereUuid('batch')->name('batches.submit');
        Route::post('/lots/{batch}/validation', 'approve')->whereUuid('batch')->name('batches.approve');
        Route::post('/lots/{batch}/renvoi', 'reject')->whereUuid('batch')->name('batches.reject');
        Route::post('/lots/{batch}/annulation', 'cancelBatch')->whereUuid('batch')->name('batches.cancel');
        Route::post('/lots/{batch}/reprise', 'resume')->whereUuid('batch')->name('batches.resume');
        Route::get('/numeros', 'methods')->name('methods');
        Route::get('/commerciaux', 'commercialPayable')->name('commercials.payable');
        Route::post('/commerciaux/versements', 'prepareCommercial')->name('commercials.prepare');
        Route::get('/commerciaux/versements', 'commercialPayouts')->name('commercials.index');
        Route::get('/commerciaux/versements/export', 'exportCommercial')->name('commercials.export');
        Route::get('/commerciaux/versements/{payout}', 'commercialPayout')->whereUuid('payout')->name('commercials.show');
        Route::post('/commerciaux/versements/{payout}/validation', 'approveCommercial')->whereUuid('payout')->name('commercials.approve');
        Route::post('/commerciaux/versements/{payout}/renvoi', 'retryCommercial')->whereUuid('payout')->name('commercials.retry');
        Route::post('/commerciaux/versements/{payout}/annulation', 'cancelCommercial')->whereUuid('payout')->name('commercials.cancel');

        Route::get('/professionnels', 'contractorPayouts')->name('contractors.index');
        Route::post('/professionnels/versements', 'prepareContractor')->name('contractors.prepare');
        Route::get('/professionnels/versements/{payout}', 'contractorPayout')->whereUuid('payout')->name('contractors.show');
        Route::post('/professionnels/versements/{payout}/validation', 'approveContractor')->whereUuid('payout')->name('contractors.approve');
        Route::post('/professionnels/versements/{payout}/renvoi', 'retryContractor')->whereUuid('payout')->name('contractors.retry');
        Route::post('/professionnels/versements/{payout}/annulation', 'cancelContractor')->whereUuid('payout')->name('contractors.cancel');

        foreach (['ouvriers' => 'workers', 'commerciaux' => 'commercials', 'professionnels' => 'contractors'] as $segment => $owner) {
            Route::post("/{$segment}/{id}/numero", 'storeMethod')->whereUuid('id')->defaults('owner', $owner)->name("methods.{$owner}.store");
            Route::post("/{$segment}/{id}/numero/{method}/confirmation", 'approveMethod')->whereUuid(['id', 'method'])->defaults('owner', $owner)->name("methods.{$owner}.approve");
            Route::post("/{$segment}/{id}/numero/{method}/refus", 'rejectMethod')->whereUuid(['id', 'method'])->defaults('owner', $owner)->name("methods.{$owner}.reject");
        }
    });

    Route::prefix('paiements')->name('refunds.')->controller(RefundController::class)->group(function () {
        Route::get('/regularisations', 'regularisations')->name('regularisations');
        Route::get('/regularisations/{mission}', 'regularisation')->whereUuid('mission')->name('regularisations.show');
        Route::post('/regularisations/{mission}/calcul', 'run')->whereUuid('mission')->name('regularisations.run');
        Route::post('/regularisations/{mission}/remboursement', 'requestRefund')->whereUuid('mission')->name('regularisations.refund');
        Route::get('/remboursements', 'index')->name('index');
        Route::get('/remboursements/export', 'export')->name('export');
        Route::get('/remboursements/{refund}', 'show')->whereUuid('refund')->name('show');
        Route::post('/remboursements/{refund}/numero-enregistre', 'chooseNumber')->whereUuid('refund')->name('method');
        Route::post('/remboursements/{refund}/numero', 'enterNumber')->whereUuid('refund')->name('number');
        Route::post('/remboursements/{refund}/validation', 'approve')->whereUuid('refund')->name('approve');
        Route::post('/remboursements/{refund}/renvoi', 'retry')->whereUuid('refund')->name('retry');
        Route::post('/remboursements/{refund}/refus', 'refuse')->whereUuid('refund')->name('refuse');
    });

    Route::prefix('paiements')->name('payments.')->controller(PaymentController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/export', 'export')->name('export');
        Route::get('/echeances', 'schedules')->name('schedules');
        Route::get('/echeances/export', 'exportSchedules')->name('schedules.export');
        Route::get('/echeances/{schedule}', 'schedule')->whereUuid('schedule')->name('schedules.show');
        Route::post('/echeances/{schedule}/relance', 'remind')->whereUuid('schedule')->name('schedules.remind');
        Route::get('/{transaction}', 'show')->whereUuid('transaction')->name('show');
        Route::post('/{transaction}/remboursement', 'refund')->whereUuid('transaction')->name('refund');
        Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
    });

    // Abonnements : données de l’API (api/v1/admin/subscriptions et subscription-plans).
    Route::prefix('abonnements')->name('subscriptions.')->controller(SubscriptionController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/export', 'export')->name('export');
        Route::post('/formules', 'storePlan')->name('plans.store');

        Route::prefix('formules/{plan}')->whereUuid('plan')->name('plans.')->group(function () {
            Route::put('/', 'updatePlan')->name('update');
            Route::post('/retrait', 'retirePlan')->name('retire');
            Route::post('/remise', 'restorePlan')->name('restore');
        });

        Route::prefix('{subscription}')->whereUuid('subscription')->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/relance', 'remind')->name('remind');
            Route::post('/formule', 'schedulePlan')->name('schedule-plan');
            Route::delete('/formule', 'cancelPlanChange')->name('cancel-plan');
            Route::post('/suspension', 'suspend')->name('suspend');
            Route::post('/reactivation', 'reactivate')->name('reactivate');
            Route::post('/resiliation', 'terminate')->name('terminate');
            Route::delete('/resiliation', 'resume')->name('resume');
        });

        Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
    });

    // Finance : données de l’API (api/v1/admin/finance). Vue d’une période et journal des commissions.
    Route::prefix('finance-reporting')->name('finance.')->controller(FinanceController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/commissions', 'commissions')->name('commissions');
        Route::get('/commissions/export', 'export')->name('commissions.export');
        Route::prefix('rapprochements')->name('reconciliations.')->controller(ReconciliationController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('/{run}', 'show')->whereUuid('run')->name('show');
            Route::post('/{run}/ecarts/{item}/acceptation', 'accept')->whereUuid(['run', 'item'])->name('accept');
            Route::post('/{run}/ecarts/{item}/resolution', 'resolve')->whereUuid(['run', 'item'])->name('resolve');
        });
        Route::prefix('clotures')->name('closings.')->controller(ClosingController::class)->group(function () {
            Route::get('/', 'index')->name('index');

            Route::prefix('{month}')->where(['month' => '20\d{2}-(0[1-9]|1[0-2])'])->group(function () {
                Route::get('/', 'show')->name('show');
                Route::get('/export', 'export')->name('export');
                Route::post('/preparation', 'prepare')->name('prepare');
                Route::post('/cloture', 'close')->name('close');
                Route::post('/reouverture', 'reopen')->name('reopen');
            });
        });
        Route::redirect('/chantiers', '/finance-reporting/commissions?axe=chantier');
        Route::redirect('/promoteurs', '/finance-reporting/commissions?axe=promoteur');
        Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
    });

    Route::prefix('avis-litiges')->group(function () {
        Route::get('/', [DisputeController::class, 'overview'])->name('quality.index');
        Route::get('/moderation', [RatingController::class, 'moderationQueue'])->name('quality.moderation');
        Route::get('/signalements', [RatingController::class, 'moderationQueue'])->name('quality.reports');
        Route::redirect('/recours', '/avis-litiges/litiges?statut=en_recours');
        Route::get('/{page}', [DisputeController::class, 'legacyOverview'])->whereIn('page', ['mediations', 'rapports', 'notifications', 'audit']);
        Route::get('/rapports/{rest}', [DisputeController::class, 'legacyOverview'])->where('rest', '.*');

        // Avis : données de l’API (api/v1/admin/ratings). Liste, fiche et modération.
        Route::prefix('avis')->name('reviews.')->controller(RatingController::class)->group(function () {
            Route::get('/', 'index')->name('index');

            Route::prefix('{rating}')->whereUuid('rating')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/signalement', 'report')->name('report');
                Route::post('/suspicion', 'suspect')->name('suspect');
                Route::post('/maintien', 'keep')->name('keep');
                Route::post('/masquage', 'hide')->name('hide');
                Route::post('/retablissement', 'restore')->name('restore');
            });

            Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
        });

        // Réclamations : données de l’API (api/v1/admin/claims). Liste, saisie, fiche et traitement.
        Route::prefix('reclamations')->name('claims.')->controller(ClaimController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');

            Route::prefix('{claim}')->whereUuid('claim')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/prise-en-charge', 'take')->name('take');
                Route::post('/priorite', 'prioritize')->name('priority');
                Route::post('/resolution', 'resolve')->name('resolve');
                Route::post('/rejet', 'reject')->name('reject');
                Route::post('/litige', 'escalate')->name('escalate');
                Route::post('/cloture', 'close')->name('close');
            });

            Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
        });

        // Litiges : données de l’API (api/v1/admin/disputes). Liste, ouverture, instruction, décision et recours.
        Route::prefix('litiges')->name('disputes.')->controller(DisputeController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');

            Route::prefix('{dispute}')->whereUuid('dispute')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/prise-en-charge', 'take')->name('take');
                Route::post('/urgence', 'urgency')->name('urgency');
                Route::post('/mission', 'linkMission')->name('mission');
                Route::post('/messages', 'message')->name('messages');
                Route::post('/preuves', 'proof')->name('proofs');
                Route::post('/decision', 'decide')->name('decide');
                Route::post('/recours', 'appeal')->name('appeal');
                Route::post('/recours/decision', 'decideAppeal')->name('appeal-decision');
                Route::post('/cloture', 'close')->name('close');
                Route::post('/remboursement', 'requestRefund')->name('refund');
            });

            Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
        });
    });

    // Rapports : données de l’API (api/v1/admin/reports). Vue d’ensemble et rapports par période.
    Route::prefix('rapports')->name('analytics.')->controller(ReportController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/bibliotheque', 'library')->name('library');
        Route::post('/programmations', 'storeSchedule')->name('schedules.store');
        Route::post('/programmations/{schedule}/statut', 'toggleSchedule')->whereUuid('schedule')->name('schedules.toggle');
        Route::delete('/programmations/{schedule}', 'destroySchedule')->whereUuid('schedule')->name('schedules.destroy');
        Route::get('/fichiers/{run}', 'download')->whereUuid('run')->name('download');
        Route::post('/{kind}/generation', 'generate')->whereIn('kind', ['financier', 'missions', 'chantiers', 'ouvriers'])->name('generate');
        Route::get('/{kind}', 'show')->whereIn('kind', ['financier', 'missions', 'chantiers', 'ouvriers'])->name('show');
        Route::get('/{kind}/export', 'export')->whereIn('kind', ['financier', 'missions', 'chantiers', 'ouvriers'])->name('export');
        Route::get('/{rest}', 'legacy')->where('rest', '.*')->name('legacy');
    });

    Route::prefix('parametres')->name('settings.')->group(function () {
        Route::get('/', [SettingsController::class, 'index'])->name('index');
        Route::post('/valeurs', [SettingsController::class, 'saveValue'])->name('values');
        Route::post('/matching', [SettingsController::class, 'saveMatching'])->name('matching');
        Route::post('/taux', [SettingsController::class, 'proposeRate'])->name('rates.propose');
        Route::post('/taux/{rate}/validation', [SettingsController::class, 'approveRate'])->whereUuid('rate')->name('rates.approve');
        Route::post('/taux/{rate}/refus', [SettingsController::class, 'refuseRate'])->whereUuid('rate')->name('rates.refuse');
        Route::post('/commission-commerciaux', [SettingsController::class, 'proposeCommission'])->name('commission.propose');
        Route::post('/commission-commerciaux/{rule}/validation', [SettingsController::class, 'approveCommission'])->whereUuid('rule')->name('commission.approve');
        Route::post('/commission-commerciaux/{rule}/refus', [SettingsController::class, 'refuseCommission'])->whereUuid('rule')->name('commission.refuse');
        Route::post('/metiers', [SettingsController::class, 'storeTrade'])->name('trades.store');
        Route::put('/metiers/{trade}', [SettingsController::class, 'updateTrade'])->whereUuid('trade')->name('trades.update');
        Route::post('/metiers/{trade}/statut', [SettingsController::class, 'toggleTrade'])->whereUuid('trade')->name('trades.toggle');

        // Utilisateurs et journal : données de l’API (api/v1/admin/admins et audit).
        Route::controller(AdminAccountController::class)->group(function () {
            Route::get('/utilisateurs', 'index')->name('admins.index');
            Route::post('/utilisateurs', 'store')->name('admins.store');
            Route::get('/utilisateurs/roles', 'roles')->name('admins.roles');
            Route::get('/audit', 'audit')->name('audit');
            Route::get('/audit/export', 'auditExport')->name('audit.export');

            Route::prefix('utilisateurs/{admin}')->whereUuid('admin')->name('admins.')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::post('/invitation', 'resend')->name('resend');
                Route::delete('/invitation', 'revoke')->name('revoke');
                Route::put('/roles', 'updateRoles')->name('update-roles');
                Route::post('/suspension', 'suspend')->name('suspend');
                Route::post('/reactivation', 'reactivate')->name('reactivate');
                Route::post('/desactivation', 'deactivate')->name('deactivate');
            });
        });

        Route::get('/{rest}', [SettingsController::class, 'legacy'])->where('rest', '.*')->name('legacy');
    });
});
