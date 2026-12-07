# Qualification locale finale / Final local qualification

Statut / Status: draft, CT non exécutés / CT not executed. Utiliser uniquement un workspace et une BDD jetables. Jamais Choralys en production. Use only a disposable workspace and database, never production Choralys.

## Préparation / Preparation

FR : récupérer les révisions exactes CLI #26 et Tooling #90, vérifier la provenance du lanceur et du package installé (le canal --dev seul ne sélectionne pas une branche draft). Conserver la liste des SHA effectivement testés. Préparer les clients natifs SQL, une base indépendante et un projet avec Back/BO/App/Front. Arrêter serveur HTTP, workers, cron et autres écrivains avant les scénarios destructifs.

EN: obtain exact CLI #26 and Tooling #90 revisions and verify launcher/package provenance (the --dev channel alone does not select a draft branch). Record tested SHAs. Prepare native SQL clients, independent database and Back/BO/App/Front project. Stop HTTP, workers, cron and other writers before destructive scenarios.

| Étape / Step | Attendu / Expected |
|---|---|
| Installation neuve, Setup phases 1 et 2 / Fresh install and Setup | URLs, santé, premier admin, modules natifs et builds corrects / URLs, health, initial admin, native modules and builds correct |
| Require/update/remove d'un module optionnel / Optional module lifecycle | Manifests, vendor, migrations, reçus, inventaires et interfaces cohérents / consistent manifests, vendor, migrations, receipts, inventories and interfaces |
| Mise à jour globale et interface sélective / Global and selective interface update | Sources locales et provenance préservées / local files and provenance preserved |
| Échec tardif contrôlé / Controlled late failure | Rollback vérifié, données et schéma initiaux, absence des objets ajoutés, manifests et builds restaurés / verified rollback, original data/schema, no added objects, manifests/builds restored |
| Client SQL absent ou configuration contradictoire / Missing SQL client or conflicting configuration | Refus avant mutation / refusal before mutation |
| Deux opérations concurrentes / Concurrent operations | Seconde refusée, aucun second checkpoint / second refused, no second checkpoint |
| Arrêt brutal du coordinateur / Abrupt coordinator interruption | Marqueur persistant, preuves conservées, aucune reprise automatique / persistent marker, retained evidence, no automatic retry |
| Récupération opérateur / Operator recovery | Arrêt réel des descendants, restauration indépendante, inspection puis acquittement exact / actual descendant stop, independent restoration, inspection then exact acknowledgement |
| Contrôle final / Final check | Santé, login BO/App, Front, langues FR/EN, nouvelle transaction fonctionnelle / health, BO/App login, Front, FR/EN, subsequent transaction works |

FR : tester au moins SQLite et le moteur réellement utilisé localement, compléter PostgreSQL/MySQL/MariaDB selon les environnements disponibles ; ne pas assimiler les tests automatisés aux CT utilisateur. Ne pas confirmer --writers-stopped/--verified-workspace/--verified-database sans vérification. Les essais de coupure, restauration WAL interrompue et écritures externes ne constituent pas une garantie du produit. Le contrat production reste séparé, sans restauration automatique.

EN: test at least SQLite and the locally used engine, supplement PostgreSQL/MySQL/MariaDB as environments permit; automated qualification is not user CT. Never confirm recovery flags without verification. Power loss, interrupted WAL restore and external writes are not product guarantees. Production contract remains separate, without automatic restore.

## Décision de clôture / Closure decision

FR : CI Tooling et CLI vertes sur les SHA réellement examinés, CT consignés, documentation à jour et aucun défaut bloquant. PR draft vers dev uniquement après validation utilisateur ; aucune publication stable implicite.

EN: green Tooling and CLI CI on reviewed SHAs, recorded CT, current documentation, no blocking defect. Promote draft PRs to dev only after user approval; no implicit stable release.
