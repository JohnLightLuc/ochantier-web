# Journal des modifications

## Commande partielle des devis (API) — 2026-12-26
- Le promoteur peut refuser un ou plusieurs corps de métier au moment de commander ses devis (`refused_trade_ids`), même sans offre reçue. Le refus est définitif pour la demande et le paiement ne couvre que les métiers choisis.
- Nouveau statut de métier « Refusé » : offres en attente non retenues, professionnels prévenus avec un message propre, demande « Devis reçu » dès que les métiers commandés ont leur devis.
- `ready_to_order` et l’action « Choisir les offres de devis » s’activent dès qu’un métier a une offre ; nouveaux champs `refusable` et `refused_trades_count`.
- Back Office (API) : statut « Refusé » dans la liste, les filtres et la fiche des demandes de devis.
- Correctif : une offre envoyée pendant la commande ne peut plus arriver sur une demande déjà commandée.
- Migration à exécuter avant la mise en ligne : `2026_12_26_000100_add_refused_status_to_quote_request_trades`.
- Back Office (console) : métiers « Refusé » dans l’onglet Clôturées, le filtre et la fiche des demandes de devis. L’API doit être mise en ligne avant la console.

## O’CHANTIER PRO — 2026-11-16
- Ajout des modules Entrepreneurs / Techniciens, Demandes de devis, Offres contractuelles.
- Commission de service par type d’opportunité, collecte et reversement à O’CHANTIER.
- Visionneuse de pièces KYB/KYC (Confirmer / Demander un complément / Rejeter).
- Devis consultable et exportable en PDF.
- Devis accepté → offre contractuelle liée avec auteur du devis prioritaire.
- Règles centralisées sur Entrepreneurs / Techniciens ; acompte lu dans Paramètres.
- Vue d’ensemble enrichie (bloc O’CHANTIER PRO, priorités).
- Correctif : échappement des balises HTML du devis PDF dans la logique (empêchait l’affichage).
