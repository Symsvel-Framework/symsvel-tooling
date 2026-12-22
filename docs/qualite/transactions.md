# Transactions, checkpoints et restauration

> **Contrat courant du chantier draft (7 décembre 2026).** Les descriptions datées ci-dessous constituent l'historique, non des limitations cumulatives. Voir le [bilan de qualification](transaction-hardening-review.md) et le [contrat opérationnel Composer](../composer-transactions.md). La CI et les CT locaux restent requis avant publication.
>
> **Current draft contract (December 7, 2026).** Dated descriptions below are historical, not cumulative limitations. See the qualification review and operational Composer contract. CI and local CT remain required before release.

Le Tooling encadre des opérations locales avec préconditions, checkpoints, tentatives de restauration indépendantes et vérifications. Composer, fichiers, npm et base de données **ne forment pas une transaction atomique unique**.

## Distinguer les parcours

- `symsvel require/update/remove <package>` : lanceur Composer transactionnel de Tooling, non appliqué aux commandes Composer natives.
- `symsvel update bo|app|front` : installation ou mise à jour native du composant, avec manifeste de provenance, analyse des conflits et checkpoints.
- `php bin/console symsvel:update` : parcours global natif de développement via `BackendNativeUpdater` et le runner Composer commun, distinct de la mise à jour d'une seule interface. `WorkspaceUpdater` est historique.

## Garanties et limites

Le lanceur Composer exige un `composer.lock` initial, conserve les manifests et les sources, `vendor/` et les artefacts pertinents des interfaces. Flex et scripts Composer sont exécutés ; les options qui les désactivent sont refusées. Pour un Setup configuré, la sauvegarde globale BDD qualifiée est obligatoire : PostgreSQL, MySQL, MariaDB ou SQLite. Dotenv, Doctrine et les clients SQL doivent identifier la même cible, sinon refus. Le bootstrap pending sans BDD explicite est distinct ; il ne promet pas de restauration SQL.

La mise à jour native des interfaces compare trois états : référence native installée, source amont et fichiers locaux. Elle refuse les collisions et n'impose ni propreté Git ni fusion Git des dépôts du projet. Voir [le contrat technique](../component-updates-v1.md).

En cas d'échec, les restaurations possibles sont tentées et vérifiées indépendamment. Un rollback incomplet est signalé ; les checkpoints correspondants restent disponibles pour diagnostic et ne doivent jamais être inscrits au nettoyage différé. Les opérations sur services externes et les références Git ne sont pas restaurées par ces snapshots.

Après une opération réussie, le registre `backend/.symsvel/cleanup-pending.json` permet de reprendre le nettoyage via `php bin/console symsvel:cleanup`. Aucun cron n'est installé automatiquement.

## Statut de validation

Les tests automatisés utilisent notamment des dépôts Git locaux pour éprouver Composer et les sources natives. Ils ne prouvent pas l'accès aux dépôts GitHub/Satis officiels ni le parcours complet CLI/Setup Wizard. La CI des PR est un jalon ; les crash-tests XT et les scénarios de rollback dégradé restent requis avant validation finale.

Voir [le lanceur Composer](../composer-transactions.md) et [le diagnostic](incidents.md).

## Technical diagnostics (ADR 0012)

Development transaction entry points, database target/identity/integrity errors, recovery and rollback summaries use stable identities and FR/EN with English fallback. Historical low-level source/runtime snapshot, deferred cleanup and third-party diagnostics may still contain their original messages; streamed external output is not universally sanitized. Backup validation, rollback order and preservation of incomplete checkpoints remain mandatory.

Module-specific SQL backup, removal and recovery transaction errors are in English. Backup validation, recovery journal retention, restoration and receipt verification remain unchanged.

## Livraison incrémentale en production / Incremental production delivery (2026-12-01)

FR : `symsvel:production:migrate --env=prod --maintenance-confirmed --no-interaction` est une opération CLI Tooling réservée à un Setup terminé. Elle consomme exclusivement les migrations Doctrine déjà compilées et livrées par Git. Elle ne modifie ni les sources ni le lock, n'installe aucun module et ne reconstruit pas les Svelte. Le lecteur de migrations versionnées est partagé avec le Setup initial ; la compilation reste interdite en production.

Le contrôle compare les empreintes des sources Composer et les reçus du workspace `.symsvel/migrations.json`, refuse les suppressions, collisions, modifications de sources intégrées et versions Doctrine absentes. Le journal de livraison `.symsvel/production-migrations.json` et le verrou empêchent une reprise concurrente ou avec un plan différent. Arrêter réellement les écritures applicatives (maintenance au niveau hébergeur) avant d'autoriser la commande. Le checkpoint global existant doit réussir avant la première écriture SQL et reste dans `backend/.symsvel/transactions/` en mode privé ; ne jamais versionner ces sauvegardes. Aucun restore automatique. Doctrine exécute les versions manquantes ; les reçus sont publiés uniquement après confirmation par `doctrine_migration_versions`, puis les commandes Settings et Languages synchronisent les données natives sans régénérer le catalogue de traductions local versionné. Une interruption après SQL peut être reprise sans rejouer les versions confirmées. Si des migrations restent absentes dans le journal Doctrine, inspection SQL et `--verified-db` explicite sont obligatoires avant reprise du même plan, notamment avec DDL non transactionnel. Le journal est retiré après synchronisation réussie. Le checkpoint est conservé pour récupération et rétention opérateur. Les suppressions de modules restent hors périmètre.

EN: the production-only CLI operation requires completed Setup and explicit maintenance confirmation. It consumes versioned Doctrine migrations and installed Composer sources, without compilation, dependency resolution, module installation or Svelte assembly. The existing workspace receipt registry and the database execution ledger must agree. Missing or modified integrated sources and removed executed versions are refused. A private checkpoint is required before writes; it is retained, never automatically restored or committed to Git. The deployment journal binds retries to the same migration plan and backup. Doctrine executes missing versions, and receipts are written only after their execution metadata is confirmed. Existing Settings and Languages commands then consume the shipped translation catalog. Completed SQL is never replayed; partial/uncertain SQL requires manual verification and explicit --verified-db before retry. The journal is removed only after metadata synchronization succeeds. Module removal and external side effects remain separate. Hosting maintenance and real multi-engine deployment CT are mandatory.

FR : les diagnostics SQL et clients restent dans le fichier privé `workspace/.symsvel/production-deployment-error.log` (0600), pas dans les logs Actions. Ce fichier est nettoyé après une livraison réussie. Ne pas publier son contenu sans retirer les données sensibles.

EN: SQL and client diagnostics are kept in the private workspace log `production-deployment-error.log` (0600), never emitted to Actions logs. Successful delivery removes the log. Redact sensitive details before sharing it.

## Exclusion transactionnelle de développement / Development transaction exclusion (draft)

FR : les opérations Composer transactionnelles et les mises à jour natives Back/globales ou d'une interface existante partagent un verrou exclusif non bloquant dans `workspace/.symsvel/development-transaction.lock`. Il est permanent, hors snapshots et distinct des verrous de maintenance HTTP et du registre de nettoyage. Un marqueur non vide laissé après interruption bloque toute nouvelle opération couverte ; conserver le fichier et les checkpoints, ne pas forcer sa suppression. La procédure de reprise et le raccordement des installations d'interfaces absentes restent à qualifier avant publication. Les commandes Composer natives et les écritures externes ne sont pas interceptées.

EN: transactional Composer and native Back/global/existing-interface updates share a nonblocking exclusive lock in `workspace/.symsvel/development-transaction.lock`. It is permanent, outside snapshots and independent from HTTP maintenance and cleanup locking. A nonempty marker left after interruption blocks covered operations; retain the file and checkpoints and do not forcibly delete it. Recovery and missing-interface installation integration remain to be qualified before release. Native Composer and external writes are not intercepted.

FR (lot 1b, draft) : l'installation d'interface via ComponentLifecycleInstaller partage la garde. Le bootstrap natif App pending réutilise le runner sans sous-processus de transaction ni contournement du verrou ; le build final est exécuté avant commit. Une récupération incomplète typée conserve le marqueur et les checkpoints. L'installation App après Setup reste à qualifier avec le contrat BDD ; ne pas considérer ce parcours comme validé. La procédure de reprise du marqueur est encore ouverte.

EN (lot 1b, draft): interface lifecycle installation shares the guard. Pending-Setup native App bootstrap reuses the runner without a nested transaction subprocess or lock bypass; final build precedes commit. Typed incomplete recovery retains marker and checkpoints. Post-Setup App installation remains pending database-contract qualification. Marker recovery procedure remains open.

### Acquittement après interruption / Interrupted transaction acknowledgement (draft)

FR : depuis backend/, `php scripts/symsvel-composer-transaction.php recovery:status` affiche l'identifiant du marqueur interrompu. Arrêter tous les écrivains et descendants, conserver les checkpoints, vérifier/restaurer manuellement le workspace et la base, résoudre les journaux de récupération. Uniquement ensuite : `php scripts/symsvel-composer-transaction.php recovery:finalize --transaction=ID --writers-stopped --verified-workspace`. Le verrou exclusif et l'identifiant exact sont vérifiés ; les checkpoints ne sont jamais supprimés par cette commande. Elle acquitte un incident après vérification opérateur, sans restauration automatique ni preuve de cohérence. Voir [la revue](transaction-hardening-review.md).

EN: from backend/, `php scripts/symsvel-composer-transaction.php recovery:status` reports the interrupted marker identity. Stop all writers and descendants, preserve checkpoints, manually verify/restore workspace and database, resolve recovery journals. Only then run `php scripts/symsvel-composer-transaction.php recovery:finalize --transaction=ID --writers-stopped --verified-workspace`. The exclusive lock and exact identity are checked; checkpoints are never removed by this command. It acknowledges an incident after operator verification, without automatic restore or proof of consistency. See [the review](transaction-hardening-review.md).

### Identité BDD (lot 2a, draft) / Database identity

FR : la résolution Dotenv effective est désormais contrôlée avant le checkpoint Composer. Une divergence avec la cible historique, une configuration explicite non prise en charge ou un environnement de checkpoint hors dev entraîne un refus avant mutation. La comparaison d'URL ne suffit pas à prouver la connexion Doctrine ; les sources exclusivement externes, la qualification DBAL et les chemins SQLite restent à intégrer avant publication.

EN: native effective Dotenv resolution is now checked before the Composer checkpoint. Mismatch with the legacy target, unsupported explicit configuration, or non-dev checkpoint environment fails before mutation. URL comparison alone does not prove Doctrine connection identity; external-only configuration, DBAL qualification and SQLite paths remain pending before release.

FR (lot 2b.1, draft) : le runner sélectionne désormais la cible réseau effective via Dotenv et le parseur DBAL. L'URL du checkpoint est canonique et les commandes backend reçoivent la configuration figée. Les options de connexion non qualifiées sont refusées. SQLite Composer est provisoirement bloqué jusqu'à qualification du chemin et des snapshots. La comparaison avec la connexion réelle du noyau et les clients SQL reste requise avant publication.

EN (lot 2b.1, draft): the runner now selects the effective network target using Dotenv and DBAL parsing. The checkpoint URL is canonical and backend commands receive the pinned environment. Unqualified connection options are rejected. SQLite Composer transactions are temporarily blocked until path/snapshot qualification. Actual kernel connection and SQL clients still require qualification before release.

FR (lot 2b.2a, draft) : SQLite réintégré avec DSN natif, placeholder Setup, chemin canonique existant et exclusion exacte BDD/WAL/SHM/journal des snapshots de sources. Le test réel de rollback tardif reste obligatoire et utilise une BDD WAL dans backend/var.

EN (lot 2b.2a, draft): SQLite restored with native DSN, Setup placeholder, existing canonical path and exact DB/WAL/SHM/journal exclusions. The real late-failure rollback test remains mandatory and uses a WAL database in backend/var.

FR (lot 2b.2b, draft) : les connexions Doctrine effectives sont comparées via le Runtime natif du projet avant checkpoint et avant les phases SQL après renouvellement des dépendances. Les projets configurés ne peuvent pas ignorer une sonde indisponible. Identité physique du serveur et clients de sauvegarde encore à qualifier.

EN (lot 2b.2b, draft): effective Doctrine connection parameters are compared via the project's native Runtime before checkpoint and before SQL phases after dependency renewal. Configured projects cannot skip an unavailable probe. Physical server identity and backup clients still require qualification.

FR (lot 2c.1, draft) : les checkpoints de développement utilisent des clients à routage explicite ; les overrides libpq non qualifiés sont refusés, les fichiers de configuration MySQL/MariaDB ne pilotent plus les opérations, le transport TCP/socket est explicite. Production inchangée. Identité physique SQL et qualification Back assemblé restent à valider.

EN (lot 2c.1, draft): development checkpoints use explicit native client routing; unqualified libpq overrides are refused, MySQL/MariaDB option files no longer control operations, and TCP/socket transport is explicit. Production unchanged. Physical SQL identity and assembled Back qualification remain pending.

FR : les clients MySQL 8.0 sans --no-login-paths utilisent MYSQL_TEST_LOGIN_FILE explicitement vide pour empêcher la lecture de .mylogin.cnf, conformément au code natif MySQL 8.0.46. Les clients non qualifiés restent refusés.

EN: MySQL 8.0 clients without --no-login-paths receive explicitly empty MYSQL_TEST_LOGIN_FILE to prevent .mylogin.cnf loading, as implemented in native MySQL 8.0.46. Unqualified clients remain refused.

FR (lot 2c.2, draft) : empreinte SQL read-only comparée entre Doctrine, clients de checkpoint et restauration réseau ; la connexion de maintenance PostgreSQL doit correspondre à la même instance. Une divergence refuse la restauration et conserve le checkpoint. Cette empreinte n'est pas une identité physique absolue derrière un proxy ou cluster. Reprise contrôlée et qualification Back assemblé encore ouvertes.

EN (lot 2c.2, draft): read-only SQL fingerprints compared between Doctrine, checkpoint clients and network restore; PostgreSQL maintenance connection must match the instance. Mismatch refuses restore and retains the checkpoint. This is not absolute physical identity behind a proxy or cluster. Controlled recovery and assembled Back qualification remain open.

FR (lot 3a, draft) : le journal database-recovery.json et le dump résident dans le checkpoint Composer. L'état restoring est publié avant restauration, après vérification SHA-256 ; une restauration incertaine conserve les preuves. Aucun rejeu automatique. Les états finaux seuls autorisent le nettoyage différé de ce checkpoint. Qualification des interruptions réelles encore ouverte.

EN (lot 3a, draft): database-recovery.json and dump reside in the Composer checkpoint. Restoring is published before restore after SHA-256 verification; uncertain recovery retains evidence. No automatic replay. Only final states authorize deferred cleanup of this checkpoint. Real interruption qualification remains open.

FR (lot 3b.1, draft) : un journal BDD non final ou invalide bloque également le nettoyage différé, même si le registre contient déjà le checkpoint. Test d'interruption réelle de restauration MySQL/MariaDB sur les services dédiés de CI ; pas de rejeu automatique. PostgreSQL/SQLite restent à qualifier.

EN (lot 3b.1, draft): a non-final or invalid database journal also blocks deferred cleanup, even if already queued. Actual MySQL/MariaDB restore interruption tested on dedicated CI services; no automatic replay. PostgreSQL/SQLite qualification remains pending.

FR : le test d'interruption MySQL/MariaDB supervise le serveur sans sélectionner la base restaurée, qui peut temporairement disparaître. Il attend la fermeture de la connexion interrompue avant la restauration de la fixture.

EN: the MySQL/MariaDB interruption test monitors the server without selecting the temporarily absent target database and waits for the interrupted connection to close before restoring the fixture.

FR (lot 3b.2, draft) : qualification PostgreSQL par interruption réelle pendant COPY et SQLite par refus de restauration native sous verrou exclusif. Les deux tests exigent la conservation des preuves et le refus de nouvelle transaction. L'arrêt brutal en cours de copie SQLite reste à qualifier séparément.

EN (lot 3b.2, draft): PostgreSQL native COPY interruption and SQLite native restore refusal under an exclusive lock. Both require retained evidence and refusal of new transactions. Mid-copy SQLite termination remains a separate qualification.

FR (lot 3c.1, draft) : les restaurations SQLite de développement exigent désormais integrity_check et comparaison SHA3 logique native du schéma/données, user_version et application_id. Une divergence refuse la certification et conserve le checkpoint. Coût des scans et intégrité des moteurs réseau restent à qualifier.

EN (lot 3c.1, draft): development SQLite restoration now requires integrity_check and native logical SHA3 schema/data, user_version and application_id comparison. Mismatch refuses certification and retains evidence. Scan cost and network engine integrity remain pending.

FR (lot 3c.2a, draft) : les restaurations réseau de développement comparent l'inventaire visible des tables et colonnes et la cardinalité exacte des tables ordinaires, avant/après capture et après restauration. Les empreintes sont conservées dans le journal. Ce contrôle ne prouve pas l'égalité des valeurs à cardinalité constante ni de tous les objets SQL. Mesures et qualification complémentaires requises.

EN (lot 3c.2a, draft): development network restores compare visible table/column inventory and exact ordinary-table cardinality before/after capture and after restore. Digests are retained in the journal. This does not prove equal values at unchanged cardinality or equality of every SQL object. Further qualification and measurement required.

FR (lot 3c.2b, draft) : troisième empreinte réseau calculée sur les SHA-256 natifs des lignes, triés et agrégés en flux ; doublons conservés et aucune clé primaire requise. Elle détecte les changements de valeurs dans la sérialisation native même à cardinalité constante. Les types spécialisés et objets hors tables ne sont pas intégralement certifiés. Mesures requises.

EN (lot 3c.2b, draft): third network digest aggregates sorted native SHA-256 row hashes in a stream; duplicates retained and no primary key required. Detects native serialized value changes even at unchanged cardinality. Specialized types and non-table objects are not fully certified. Measurement required.

FR (lot 3d.1, draft) : depuis backend, php scripts/symsvel-composer-transaction.php recovery:status indique le checkpoint associé et son état/contrôle SHA-256. Après arrêt de tous les écrivains et vérification manuelle du workspace ET de la BDD, recovery:finalize --transaction=ID --writers-stopped --verified-workspace --verified-database acquitte le marqueur associé. Le dernier flag est obligatoire si un journal BDD correspondant existe ; aucune restauration ni suppression de preuve. Journal malformé : diagnostic manuel, pas de contournement du verrou. Commande interne en attendant l'intégration CLI publique.

EN (lot 3d.1, draft): from backend, php scripts/symsvel-composer-transaction.php recovery:status reports the associated checkpoint and state/SHA-256 check. After stopping all writers and manually verifying workspace AND database, recovery:finalize --transaction=ID --writers-stopped --verified-workspace --verified-database acknowledges the associated marker. Last flag required if an associated database journal exists; no restore or evidence deletion. Malformed journal requires manual diagnosis, not lock bypass. Internal command pending public CLI integration.


FR (lot 3d.2, draft) : les mêmes opérations sont exposées par symsvel recovery:status et symsvel recovery:finalize avec les mêmes arguments et codes de sortie. Dossier standard backend uniquement (depuis lui-même ou la racine du projet). Le job assembled-recovery qualifie le chemin CLI → lanceur Back → Tooling assemblé et un vrai checkpoint SQLite isolé ; aucune restauration automatique ni modification du parcours de livraison. CT opérateur et validation CI requis.

EN (lot 3d.2, draft): the same operations are exposed through symsvel recovery:status and symsvel recovery:finalize with identical arguments and exit codes. Standard backend directory only (from it or the project root). The assembled-recovery job qualifies CLI → Back launcher → assembled Tooling and a real isolated SQLite checkpoint; no automatic recovery or change to delivery. Operator crash-tests and CI validation required.


FR (lot 4a, draft) : les erreurs connues du lanceur de développement sont préfixées par leur identifiant stable entre crochets (lock.*, database.*, bootstrap.*, process_failed, database_process_failed, rollback_restored, recovery_required). Les codes de sortie publics ne changent pas. Les journaux, et non les messages traduits, déterminent la récupération. Les erreurs des clients SQL en mode strict de développement ne reproduisent pas leurs sorties brutes ; vérifier client/version, connexion, droits et écrivains. Les sorties externes en direct de Composer/npm/Symfony peuvent contenir des informations sensibles ; ne pas les partager sans vérification. Pas de modification du parcours de livraison non strict.

EN (lot 4a, draft): known development launcher failures are prefixed with stable bracketed identifiers (lock.*, database.*, bootstrap.*, process_failed, database_process_failed, rollback_restored, recovery_required). Public exit codes unchanged. Journals, not translated messages, determine recovery. Strict development SQL client errors do not reproduce raw output; check client/version, connection, permissions and writers. Live external Composer/npm/Symfony output may contain sensitive information; review before sharing. Non-strict delivery unchanged.

FR (lot 4b) : les préconditions de transaction et les points d’entrée de maintenance de développement utilisent les mêmes catalogues FR/EN, avec identifiants stables et familles d’exceptions PHP conservées. Les erreurs d’usage du lanceur restent code 2 même sans autoload. Les messages externes et historiques des couches partagées ne sont pas tous traduits.

EN (lot 4b): development maintenance entry points and transaction preconditions use the same FR/EN catalogues with stable identities and preserved PHP exception families. Launcher usage remains exit 2 even without autoload. External and shared historical messages are not all translated.

## Qualification des projections pendant une mise à jour / Projection qualification during updates

FR : Tooling appelle la vérification native en lecture seule `symsvel:documents:projections:verify` après les migrations et la synchronisation Settings/Languages, avant la fin de la transaction Composer et avant l'effacement du journal de migrations de production. La vérification finale du noyau de production la répète avant libération du verrou HTTP. Elle exige le service de la version Contents livrée et ne crée/supprime aucun fichier ; une incohérence (y compris une tentative interrompue) refuse la livraison. Le code de vérification Contents est la seule autorité sur les destinations. Un changement incompatible de catalogue ou d'éligibilité nécessite le retrait explicite des publications concernées AVANT livraison, puis leur republication après succès. La restauration SQL ne doit jamais être utilisée comme compensation d'une mutation physique. Une livraison prod refusée conserve son état de maintenance/journal selon le mécanisme existant ; pas de rollback automatique. Les URL statiques déjà connues et caches CDN ne sont pas bloqués par le verrou HTTP : la barrière n'est pas une révocation physique. La quiescence de tous les écrivains pendant toute la transaction reste obligatoire. La vérification ne certifie pas la présence physique ou le SHA des octets. L'opération de première adoption doit installer Tooling avant l'activation runtime (un ancien lanceur Composer déjà chargé ne reçoit pas les nouveaux hooks en cours d'exécution). Les anciens Contents stables, dépourvus de journal, ne déclenchent pas ce contrôle. Aucun changement dans Back/Core ni activation des écrivains dans cette passe. Qualification réelle des commandes et parité FR/EN, CT de mise à jour/rollback et de livraison encore requis.

EN: Tooling invokes native read-only `symsvel:documents:projections:verify` after migrations and Settings/Languages synchronization, before the Composer transaction completes and before clearing the production migration journal. Final production kernel verification repeats it before releasing the HTTP gate. It requires the delivered Contents service and creates/deletes no files; inconsistent or interrupted attempts refuse delivery. Contents verification is the sole authority on destinations. Incompatible catalogue/eligibility changes require explicit withdrawal of affected publications BEFORE delivery, then explicit republication after success. SQL restore must never compensate for physical mutations. Refused production delivery retains maintenance/journal state under existing mechanisms; no automatic rollback. Previously known static URLs and CDN caches are not blocked by the HTTP gate: this is not physical revocation. Full-transaction writer quiescence remains mandatory. Verification does not certify physical presence or byte digests. First adoption must install Tooling before runtime activation (a previously loaded Composer runner does not gain new hooks mid-execution). Older stable Contents versions without a journal do not trigger this check. No Back/Core changes or writer activation in this increment. Real command qualification and FR/EN parity, update/rollback and delivery CT still required.

FR : requalification des commandes de projections sur le candidat Contents `ba19a338` (Documents `22f8de06`, Settings `982c4d41`, Languages `eaf8c321`), sans remplacer les fixtures historiques contrôlant les contrats antérieurs. Le workflow et les sources sont désormais qualifiés sur le même événement ; aucune activation runtime ou changement aux règles de récupération. CT et qualification du noyau complet restent requis.

EN: requalify projection commands against Contents candidate `ba19a338` (Documents `22f8de06`, Settings `982c4d41`, Languages `eaf8c321`), without replacing historical fixtures that cover prior contracts. Workflow and source now qualify the same event; no runtime activation or change to recovery rules. Crash tests and full-kernel qualification remain required.
