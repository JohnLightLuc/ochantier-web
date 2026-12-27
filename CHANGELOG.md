# Journal des modifications

## Candidatures « Devenir ouvrier » (site public) — 2026-12-27
- Correctif : l’envoi d’une candidature affichait « Le service est momentanément indisponible ». Le pare-feu de l’hébergeur refusait les fichiers transmis à l’API sans en-tête `Authorization` ; le site y envoie désormais sa clé, en plus de `X-Landing-Key`.

## Corrections après relecture (API et Back Office) — 2026-12-27
- Un métier refusé lors de la commande des devis n’est plus repris dans l’offre contractuelle : ses professionnels ne sont ni prévenus, ni relancés, et ne peuvent pas répondre ; il disparaît aussi des filtres du Back Office.
- Recherches d’effectifs : liste paginée, recherche et nombre par statut dans l’API (`search`, `page`, `per_page`), et fiche `GET admin/staffing-requests/{id}`. L’API doit être mise en ligne avant le Back Office.
- Fiche d’une recherche d’effectifs : un ouvrier réservé ailleurs entre-temps est retiré du choix, au lieu de bloquer l’envoi de l’offre.

## Choix des ouvriers d’une recherche d’effectifs (API et Back Office) — 2026-12-27
- API : `GET admin/staffing-requests/{id}/candidates`, ouvriers validés, disponibles, du métier et libres sur toute la période, pour chaque besoin.
- API : l’offre avec des ouvriers choisis est refusée en entier si l’un d’eux ne remplit pas ces conditions, est répété ou inconnu, ou si l’effectif demandé est dépassé.
- Back Office : la fiche ne propose plus que les ouvriers libres sur la période. L’API doit être mise en ligne avant le Back Office.

## Recherches d’effectifs (Back Office) — 2026-12-27
- Nouveau module « Recherches d’effectifs » : demandes d’ouvriers des professionnels O’CHANTIER PRO, par statut, la file à traiter d’abord.
- Fiche : besoins par métier, conditions, acompte et échéances du solde ; envoi de l’offre avec les ouvriers contactés, ou par recherche automatique.

## Demandes de devis (Back Office) — 2026-12-27
- Statut « Refusé » dans le filtre et l’onglet « Clôturées » ; statut « Visite contestée » dans le filtre et l’onglet « En cours ».
- Fiche d’un corps de métier refusé : textes adaptés, et le paiement de la commande, qui ne le couvre pas, n’y figure plus.
- La fiche signale les autres métiers refusés de la demande (champ `refused` de `other_lines` dans l’API).

## Commande partielle des devis (API) — 2026-12-26
- Le promoteur peut refuser un ou plusieurs corps de métier au moment de commander ses devis (`refused_trade_ids`), même sans offre reçue. Le refus est définitif pour la demande et le paiement ne couvre que les métiers choisis.
- Nouveau statut de métier « Refusé » : offres en attente non retenues, professionnels prévenus avec un message propre, demande « Devis reçu » dès que les métiers commandés ont leur devis.
- `ready_to_order` et l’action « Choisir les offres de devis » s’activent dès qu’un métier a une offre ; nouveaux champs `refusable` et `refused_trades_count`.
- Back Office (API) : statut « Refusé » dans la liste, les filtres et la fiche des demandes de devis.
- Correctif : une demande de devis ne peut plus être annulée pendant le paiement de sa commande (l’argent était encaissé sans commande).
- Correctif : une offre envoyée pendant la commande ne peut plus arriver sur une demande déjà commandée.
- Correctif : une offre déjà payée est commandée même si de meilleures offres arrivent pendant le paiement (l’argent était encaissé sans commande).
- Migration à exécuter avant la mise en ligne : `2026_12_26_000100_add_refused_status_to_quote_request_trades`.

## O’CHANTIER PRO — 2026-11-16
- Ajout des modules Entrepreneurs / Techniciens, Demandes de devis, Offres contractuelles.
- Commission de service par type d’opportunité, collecte et reversement à O’CHANTIER.
- Visionneuse de pièces KYB/KYC (Confirmer / Demander un complément / Rejeter).
- Devis consultable et exportable en PDF.
- Devis accepté → offre contractuelle liée avec auteur du devis prioritaire.
- Règles centralisées sur Entrepreneurs / Techniciens ; acompte lu dans Paramètres.
- Vue d’ensemble enrichie (bloc O’CHANTIER PRO, priorités).
- Correctif : échappement des balises HTML du devis PDF dans la logique (empêchait l’affichage).
