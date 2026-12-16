# Transactions Composer SymSvel

## Contrat courant / Current contract (draft, 2026-12-07)

FR : le verrou coopératif permanent `workspace/.symsvel/development-transaction.lock` protège les opérations natives de développement Composer, Back global et interfaces, y compris l'installation d'interface. Il ne couvre ni Composer natif direct, ni Setup, ni écritures externes ni livraison production. Un marqueur interrompu bloque une nouvelle mutation ; ne jamais supprimer ou vider le fichier. Un Setup configuré exige une cible explicitement résolue via Dotenv, qualifiée avec le Runtime/Doctrine, et les clients de capture/restauration disponibles. Le bootstrap sans BDD explicite ne crée pas de checkpoint SQL. Les quatre moteurs sont pris en charge avec contrôles d'identité/intégrité adaptés ; quiescence réelle nécessaire, pas d'atomicité globale. Les interfaces nouvellement apparues hors de leur propriétaire natif ne sont pas supprimées automatiquement. En cas d'incertitude, conserver le checkpoint et le journal `database-recovery.json`.

EN: the permanent cooperative guard protects native development Composer, global Back and interface operations including interface installation. It does not guard direct native Composer, Setup, external writers or production delivery. An interrupted marker blocks new mutations; never remove or truncate it. Configured Setup requires an explicit Dotenv target qualified against Runtime/Doctrine and available capture/restore clients. Pending bootstrap without explicit database has no SQL checkpoint. Four engines have engine-specific identity/integrity checks; actual quiescence is required and there is no global atomicity. Unexpected interface roots are not automatically deleted without proven ownership. Preserve checkpoints and the database recovery journal on uncertainty.

### Récupération opérateur / Operator recovery

Depuis la racine du workspace ou backend / From workspace root or backend:

```bash
symsvel recovery:status
````

FR : arrêter tous les écrivains et descendants (PHP, Composer, npm, Git, workers, cron, accès BDD), inspecter l'identifiant et les preuves, sauvegarder indépendamment l'état actuel et restaurer/contrôler sources, manifests, vendor, artefacts, reçus et BDD si nécessaire. Résoudre tout journal de migration ou maintenance. Ne jamais rejouer automatiquement un dump incertain. Seulement après vérification réelle, acquitter l'identifiant affiché, avec `--verified-database` si une preuve SQL existe. Cette commande ne restaure rien, ne certifie pas l'état et conserve les preuves.

EN: stop all writers and descendants, inspect the exact ID and evidence, independently preserve current state and manually recover/verify sources, manifests, vendor, artifacts, receipts and database as needed. Resolve migration/maintenance journals. Never automatically replay an uncertain dump. Only after actual verification acknowledge the displayed ID, adding `--verified-database` when SQL evidence exists. This command restores nothing, certifies nothing and preserves evidence.

```bash
symsvel recovery:finalize --transaction=ID --writers-stopped --verified-workspace --verified-database
```

FR : les descriptions datées qui suivent sont historiques. Pas de publication avant CI et CT utilisateur. EN: dated descriptions below are historical. No release before CI and user CT.

Le lanceur transactionnel est **optionnel** : les commandes natives `composer require`, `composer update` et `composer remove` ne sont **pas interceptées**. Le script est publié dans `backend/scripts/` lors de l'installation des hooks Composer par le Tooling, notamment via le parcours `symsvel:update`. La CLI peut également utiliser le lanceur pour ses opérations transactionnelles.

Depuis `backend/` :

```bash
php scripts/symsvel-composer-transaction.php require symsvel-framework/module-test-back:dev-main
php scripts/symsvel-composer-transaction.php update symsvel-framework/module-test-back
php scripts/symsvel-composer-transaction.php remove symsvel-framework/module-test-back
```

## Périmètre et prérequis

Le lanceur exige un `composer.lock` initial et crée un checkpoint dans `backend/.symsvel/transactions/<id>/`. Il sauvegarde :

- les manifests `composer.json`, `composer.lock` et `symfony.lock` s'il existe ;
- les fichiers sources du workspace BACK/BO/APP/FRONT, y compris les inventaires `.symsvel` (hors checkpoints transactionnels, registre de nettoyage, dépendances, builds et Git) ;
- `backend/vendor/` et les artefacts `node_modules/`, `build/`, `dist/`, `.svelte-kit/` des interfaces présentes.

La commande Composer est exécutée avec les plugins Flex et les scripts Composer actifs, afin d'inclure les recettes et la synchronisation SymSvel dans la transaction. Les options `--no-scripts` et `--no-plugins` sont refusées par le lanceur. Les options modifiant le répertoire de travail sont également refusées.

## Échec et restauration

Si Composer échoue, le lanceur tente de restaurer les manifests, `vendor/`, les sources et les artefacts des interfaces. Il compare ensuite les empreintes des fichiers sources à leur état initial. Si une restauration ou une vérification échoue, la commande signale une **récupération incomplète** et conserve le checkpoint. Elle ne prétend pas avoir restauré ce qu'elle n'a pas pu vérifier.

**Limites importantes :** le lanceur Composer peut créer un checkpoint global de la base lorsque `DATABASE_URL` est explicitement disponible ; cette sauvegarde prend en charge PostgreSQL, MySQL, MariaDB et SQLite. En l'absence de configuration BDD, aucune restauration globale de la base ne peut être garantie. Il ne restaure pas les références Git et ne compense pas les effets sur des services externes. Le parcours global natif `symsvel:update` réutilise le runner avec ses plans Back/interfaces ; il ne se résume pas à un update Composer sélectif. En particulier, un script tiers ou une action manuelle hors de son périmètre ne bénéficie pas d'une transaction complète.

Après succès, le lanceur inscrit son checkpoint dans `backend/.symsvel/cleanup-pending.json` **avant** de lancer son nettoyage. Comme pour `symsvel:update`, une suppression interrompue est reprise par `php bin/console symsvel:cleanup` (éventuellement via cron). Si l'enregistrement échoue, l'opération Composer reste réussie, le checkpoint est conservé et un avertissement est émis via le suivi de progression. Les checkpoints d'une récupération incomplète ne sont jamais inscrits au registre.

## Mise à jour globale du workspace

`php bin/console symsvel:update` (en environnement Symfony `dev`) utilise `BackendNativeUpdater` et le runner commun : plans natifs, checkpoints Composer, sources, dépendances, builds et **base de données**. Le parcours actif des composants ne fusionne plus les dépôts Git du projet. PostgreSQL, MySQL, MariaDB et SQLite sont pris en charge ; une `DATABASE_URL` valide est obligatoire. Les échecs de restauration sont signalés et leurs checkpoints conservés.

Après une **mise à jour globale réussie**, les checkpoints sont inscrits dans `backend/.symsvel/cleanup-pending.json`. Le nettoyage peut être repris par :

```bash
php bin/console symsvel:cleanup
```

Cette commande est conçue pour être exécutée périodiquement par cron, mais aucun cron n'est installé automatiquement. Elle ne doit jamais supprimer les checkpoints d'un rollback incomplet.

Voir également [le README](../README.md).

## Provenance des nouveaux modules en canal dev

Pour un projet dont `backend/.symsvel/project.json` déclare `channel: dev`, la transaction `require symsvel-framework/module-*` prépare désormais le dépôt Git officiel `https://github.com/Symsvel-Framework/symsvel-module-*.git` **après la prise du checkpoint Composer et avant le require**. L'entrée `repositories.module-<nom>-dev` est vérifiée lorsqu'elle existe déjà : une définition incompatible provoque un échec sans écrasement. Les dépendances tierces et les opérations `update`/`remove` ne déclenchent aucune déclaration de dépôt.

En cas d'échec, `composer.json` est restauré par le mécanisme transactionnel existant ; un test vérifie ce scénario par injection d'une erreur Composer. Le bootstrap initial est désormais délégué au même lanceur transactionnel par la CLI en cours de refonte (PR #10) ; sa déclaration VCS n'est plus effectuée avant le checkpoint. La résolution réelle via GitHub/Satis et les crash-tests XT restent à valider.

### Fixtures de bootstrap (07/11/2026)

Les tests de bootstrap des modules créent explicitement un canal `stable` lorsque la transaction atteint la résolution des sources. Cela évite de confondre une fixture sans provenance avec un défaut de la logique métier. Le nettoyage des fixtures retire également `backend/.symsvel/project.json`. La CI de la PR #62 était verte au commit `998642fb` le 07/11/2026, avant cette actualisation documentaire.

### Intégration VCS Git locale (07/11/2026)

Un test d'intégration supplémentaire initialise un vrai dépôt Git local avec un package `symsvel-framework/module-demo` sur `main`. Le lanceur transactionnel déclare le dépôt officiel puis l'injection de commande substitue uniquement l'URL par la fixture locale pour éviter le réseau. Composer effectue un vrai `require` en `dev-main`, suivi d'un échec injecté ; le test vérifie la restauration byte-à-byte de `composer.json` et `composer.lock` et l'absence du module dans `vendor`. Ce test ne prouve pas encore l'accès au dépôt GitHub réel. La CI de la PR #62 était verte au commit `998642fb` le 07/11/2026 ; les crash-tests XT restent à effectuer.

### Dépôts VCS déjà déclarés

Deux tests unitaires supplémentaires contrôlent la réutilisation sans mutation d'un dépôt officiel identique et le rejet d'un dépôt de même clé pointant vers une autre URL, avant tout `composer require`. Le rejet préserve le manifeste original. Ces scénarios sont couverts par la CI verte de la PR #62 au commit `998642fb` ; la vérification réseau réelle reste distincte.

### Matrice finale avant crash-test XT

- `dev` : intégration Composer réelle avec dépôt Git local sur `main`, installation réussie de `module-demo:dev-main` et conservation du canal ; un second scénario injecte un échec après l'installation et vérifie le rollback.
- `stable` : test de non-déclaration VCS développement lors d'un `require` avec contrainte explicite.
- Dépendances tierces : aucun dépôt VCS SymSvel ajouté en canal `dev`.
- Dépôts existants : réutilisation de la définition officielle, refus des conflits sans écrasement.

Les tests locaux Git substituent l'URL officielle par un dépôt temporaire uniquement dans l'exécuteur de test. Ils ne valident ni l'accès réseau GitHub, ni Satis, ni le parcours complet CLI/Setup Wizard. Ces points constituent les crash-tests XT à exécuter après confirmation de la CI.

### Fixture Git de réussite

La fixture de résolution Composer réussie inclut un manifeste `module.json` conforme au contrat SymSvel v1 et les répertoires `back/` et `docs/dev/`. Un simple `composer.json` suffit à la résolution Composer mais pas à la synchronisation des modules SymSvel après installation. La CI de la PR #62 était verte au commit `998642fb` ; le test sur XT reste nécessaire.

## Modules locaux en développement

En canal `dev`, `symsvel require symsvel-framework/module-<slug>` privilégie le package présent dans `modules/<slug>/composer.json` lorsqu'il existe et que son champ `name` correspond exactement à la demande. Tooling configure alors, **dans la transaction Composer existante**, un repository `path` relatif à `backend/`, avec lien symbolique et version `dev-main` explicite pour les modules sans tag Git. Le module reste éditable directement dans le workspace. Si le répertoire local n'existe pas, la résolution VCS officielle précédente reste inchangée.

Un dossier local avec un `composer.json` absent, symbolique ou dont le nom diffère provoque un refus explicite, sans basculement silencieux vers Satis. Un repository déjà déclaré sous la même clé doit être identique ; aucun écrasement implicite n'est autorisé. Le checkpoint transactionnel protège les modifications du manifeste Composer et les restaure en cas d'échec. Ce raccordement ne modifie pas à lui seul la découverte ORM de `symsvel module:migrate`, qui reste à crash-tester après installation.

Tests unitaires : priorité du `path`, validation du nom, comportement VCS distant et conflit de repository. Validation finale requise : CI verte et crash-test dans XT.

## Correctif du nettoyage des migrations compilées (12/11/2026)

Lors de `symsvel remove symsvel-framework/module-<slug>`, le lanceur utilise le registre du workspace `.symsvel/migrations.json` pour retrouver les versions Doctrine du module, exécuter les migrations descendantes avant le retrait Composer, puis supprimer les fichiers correspondants de `backend/migrations/`. La table `doctrine_migration_versions` conserve le suivi d'exécution propre à Doctrine.

Un défaut d'échappement dans l'expression régulière de `ComposerTransactionRunner::removeCompiledMigrations()` rejetait les identifiants valides de forme `DoctrineMigrations\\Version20261112092244`, provoquant l'annulation transactionnelle après l'étape Composer. L'expression a été alignée sur celle de `ModuleMigrationRemovalExecutor` et un test de non-régression vérifie la suppression effective du fichier compilé.

**Validation restante :** CI du dépôt et crash-test complet `require → migrations → remove` sur XT ; contrôler ensemble les tables SQL, les versions Doctrine, le registre SymSvel et les fichiers compilés. Un message de restauration ne dispense pas de vérifier l'état final en cas d'échec.


## Builds Svelte sélectifs après synchronisation Composer (12/11/2026)

Le hook `assets/symsvel-module-sync.php` exécute toujours `symsvel:module:sync --source=composer`. Il compare ensuite les inventaires du registre existant `backend/.symsvel/svelte-files.json` avant et après la synchronisation, en utilisant les empreintes SHA-256 des fichiers gérés. Une création, modification ou suppression sous `bo/src/`, `app/src/` ou `front/src/` déclenche `npm run build` **uniquement pour le composant concerné**. Un composant sans modification gérée affiche `unchanged, skipping build`. Les vérifications de présence du composant et de `package.json`, ainsi que l'échec bloquant des builds réellement lancés, restent inchangés.

Cette optimisation porte exclusivement sur les builds déclenchés par la synchronisation des **fichiers de modules Svelte gérés**. Elle ne remplace pas les builds explicites du setup, d'une mise à jour des dépendances npm ou d'une modification manuelle du code Svelte hors registre. Le registre absent avant une première synchronisation est traité comme vide ; les fichiers nouvellement publiés déclenchent leur build. Les tests unitaires couvrent les créations, modifications, suppressions, composants inchangés et frontières de chemins. CI et crash-test XT requis avant validation.


## Canal dev et branches Git (12/11/2026)

Le lanceur transactionnel, lorsqu'il reçoit `--dev` sur un `require` sans contrainte explicite, demande désormais `dev-dev` (branche Git `dev`) plutôt que `dev-main`. La CLI utilise également `dev-dev` lors du bootstrap des modules natifs. Les dépôts VCS officiels sont préparés dans la transaction existante ; les contraintes explicites restent prioritaires. Les références historiques à `dev-main` ci-dessus documentent les anciennes fixtures et ne décrivent pas le nouveau canal. Vérification finale : CI puis crash-test XT avec contrôle des versions résolues dans `composer.lock`.

## Diagnostic d'un snapshot initial incomplet (13/11/2026)

Si la préparation du checkpoint échoue **avant toute commande Composer**, le lanceur conserve la transaction incomplète et affiche désormais la cause technique de l'exception initiale dans le message `BACK / Initial snapshot incomplete` (en conservant l'exception précédente). La transaction n'est ni exécutée ni restaurée partiellement. Le chemin du checkpoint reste indiqué pour diagnostic ; ne pas supprimer celui-ci avant analyse.

Un test de non-régression injecte un `vendor/` symbolique refusé par `RuntimeArtifactSnapshot`, vérifie que Composer n'est jamais lancé, que la cause est visible et que le checkpoint est conservé. **Validation restante :** CI verte puis nouvelle tentative contrôlée de `symsvel update symsvel-framework/module-settings` sur XT pour obtenir la cause réelle du défaut rencontré.

## Checkpoints MySQL et MariaDB (13/11/2026)

`WorkspaceDatabaseBackup` accepte les URL `mysql://` et `mariadb://`, en complément de PostgreSQL et SQLite. Le checkpoint global utilise `mysqldump` avec les bases, routines, événements, triggers et objets SQL ; `--add-drop-database` permet à la restauration de supprimer également les tables créées **après** le checkpoint. Le client `mysql` réimporte le dump via son entrée standard, sans interpréteur de commandes shell. Le mot de passe est transmis dans l'environnement `MYSQL_PWD` et non dans les arguments du processus. Les clients `mysqldump` et `mysql` doivent être disponibles sur la machine qui exécute Tooling.

**Sécurité :** les bases système (`mysql`, `sys`, `information_schema`, `performance_schema`) sont interdites ; la restauration refuse un checkpoint absent, vide, symbolique, d'un moteur différent ou ne déclarant pas la base cible attendue. Le compte SQL doit disposer des permissions nécessaires à l'export et à la recréation de la base ; si l'une des commandes échoue, le checkpoint reste conservé et l'échec est explicite. Cette restauration est **destructive** pour la base cible. Les effets externes et les connexions concurrentes ne sont pas couverts.

**Attention à la cohérence :** l'export `--single-transaction` garantit une vue cohérente pour les tables transactionnelles (notamment InnoDB), pas pour les tables non transactionnelles ni pour des modifications DDL concurrentes. Un crash-test dédié doit couvrir les moteurs de stockage réellement employés par le projet avant de considérer la garantie de rollback acquise.

**Tests :** les scénarios de refus des bases système et des archives incohérentes sont exécutables sans serveur SQL. Les tests d'intégration destructifs, uniquement sur une base nommée `symsvel_rollback_ci`, sont activés séparément par `SYMSVEL_TEST_MYSQL_URL` et `SYMSVEL_TEST_MARIADB_URL` ; ils vérifient la restauration des données et la suppression d'une table créée après capture. CI verte et crash-tests XT restent requis.

## Scripts Composer et compilation du conteneur (14/11/2026)

Pour les projets disposant de `bin/console`, Tooling exécute `composer require/update/remove` avec `--no-scripts`, republie directement l'inventaire Composer vérifié (`backend/.symsvel/modules.json`) et la carte des Bundles (`bundles.php`) sans démarrer Symfony, puis rejoue `composer run-script post-update-cmd`. Ce séquencement empêche `cache:clear` de charger des chemins de modules déjà supprimés lors d'un `remove` ; il fonctionne également sur les projets existants dont le `composer.json` racine ne contient pas encore le nouveau hook de précache de Back. Les scripts Symfony habituels restent exécutés et le rollback de la transaction couvre leur échec.

Un test de non-régression contrôle l'ordre et la publication avant exécution des scripts. La CI et le crash-test de suppression Mails sur XT restent à confirmer.

## Hook de synchronisation des interfaces

Le point d'entrée `scripts/symsvel-module-sync.php` délègue à `ComposerInterfaceSynchronizer` dans Tooling. Le service ignore la production et les clones Backend sans sources Svelte. En développement, il conserve la synchronisation, les builds sélectifs et le report des builds du bootstrap. Le publisher transactionnel remplace uniquement les anciennes versions natives reconnues par leur empreinte ; les personnalisations sont protégées.


## Métadonnées Finder pendant les transactions (26/11/2026)

Les fichiers ordinaires nommés exactement `.DS_Store` sont exclus des copies et empreintes de snapshot des sources et des artefacts runtime (dont `vendor`), ainsi que de la vérification finale des sources après rollback. Une modification de ces métadonnées par Finder ne doit pas interrompre le bootstrap ni le rollback. Les liens symboliques et répertoires du même nom restent soumis aux contrôles habituels ; aucun autre fichier masqué n'est exclu par cette règle. Les métadonnées existantes du workspace ne sont pas restaurées ni supprimées par le snapshot des sources ; celles présentes dans un répertoire créé par l'opération échouée peuvent être supprimées pour retirer ce répertoire. Les artefacts reconstruits à partir d'une copie ne conservent pas ces métadonnées ; un artefact déplacé peut les conserver. Les empreintes SHA-256, permissions et contrôles des liens des fichiers applicatifs restent inchangés. Les tests couvrent la copie de vendor, le déplacement avec copie de travail et le rollback Composer avec métadonnées modifiées. CI et CT macOS restent requis.

### Enregistrement de la commande de nettoyage

`symsvel:cleanup` est explicitement enregistrée dans `SymSvelToolingBundle`, comme les autres commandes de maintenance. Elle est disponible dans le conteneur local qui charge Tooling (`dev`), après mise à jour du package et recompilation du cache. Le test de régression charge les déclarations réelles du bundle, compile la définition de la commande et exécute le nettoyage d'un checkpoint jetable inscrit au registre. Le périmètre de suppression ne change pas.

## Technical diagnostics (ADR 0012)

Composer transaction, manifest snapshot, workspace source and runtime artifact snapshots, global database backup, deferred cleanup registry and migration execution diagnostics are emitted in English. Existing transaction manifests, fingerprints, backup validation, restoration steps, migration journals and exit statuses remain unchanged. When a verified global database checkpoint supersedes an interrupted migration warning, the transaction runner recognizes both the English warning and the historical French warning emitted by older Tooling versions. It does not suppress that warning without the existing verified restoration conditions. Regression tests continue to verify rollback, refusal of unsafe paths and incomplete recovery.

The runtime rollback, required-native-module removal refusal, symlinked transaction manifest and symlinked migration recovery directory tests assert the English diagnostics while retaining their existing behavioral and filesystem checks.

Module discovery and dependency planning now emit English technical diagnostics, including missing or invalid Composer metadata. The transaction runner regression tests assert these messages while retaining their rollback and filesystem checks; no Composer or module installation behavior is changed.

Migration execution and recovery service diagnostics are in English. The runner continues to recognize the historical French incomplete-rollback warning as well as its English equivalent, under the same verified restoration conditions. Recovery journal formats and compensation behavior are unchanged.

Remaining transaction runner and Composer hook publication diagnostics are in English, including native bootstrap refusals, database configuration and local hook edits. The historical French incomplete-rollback message remains accepted by the recovery compatibility branch; matching, journal cleanup and restoration conditions are unchanged.


## Origine API des interfaces locales / Local interface API origin

FR : le Setup publie `SYMSVEL_BACK_ORIGIN` dans `backend/.env.local`. Le service Tooling `InterfaceApiOrigin` transmet uniquement cette origine à `PUBLIC_API_URL` dans chaque interface présente et dans l’environnement du processus Vite. Les noms de domaines personnalisés (`manager`, `api`, etc.) ne sont jamais déduits du navigateur lorsque ce mapping est fourni. Le build initial, l’installation et la mise à jour native d’une interface et la synchronisation Composer utilisent le même service ; Composer reconstruit aussi une interface dont le mapping vient d’être corrigé, même si les sources module n’ont pas changé. Les autres variables locales sont préservées, les chemins symboliques et les origines invalides refusés. Une ancienne installation sans mapping est laissée intacte ; la CD de production continue de fournir sa propre variable. Les codes techniques `interfaces.api_origin.*` identifient un scope, une source, une origine, une cible, un conflit de configuration ou un échec d’écriture. Tests de publication pour trois scopes et de transmission à npm au Setup. La mise à jour globale reste un chantier distinct.

EN: Setup publishes `SYMSVEL_BACK_ORIGIN` in `backend/.env.local`. Tooling `InterfaceApiOrigin` passes only this origin to `PUBLIC_API_URL` in each installed interface and in the Vite process environment. Custom hostnames (`manager`, `api`, etc.) are never inferred from browser location when this mapping exists. Initial builds, native interface installation and update, and Composer synchronization use the same service; Composer also rebuilds an interface whose mapping was just corrected even if module sources are unchanged. Other local variables are preserved; symlinked paths and invalid origins are refused. Legacy workspaces without a mapping remain untouched; production CD still supplies its own variable. Technical codes `interfaces.api_origin.*` identify scope, source, origin, target, configuration conflict or write failure. Tests cover three scopes and propagation to npm during Setup. Global update remains a separate task.


## Reçus de migrations et rollback global / Migration receipts and global rollback

FR : le registre `workspace/.symsvel/migrations.json` est hors du snapshot des sources Back/Svelte. Le checkpoint Composer le sauvegarde désormais avant toute opération disposant d’une sauvegarde BDD. Après restauration réussie de la BDD, les octets et permissions du registre précédent sont rétablis (ou le registre nouvellement créé est supprimé). Un registre de sauvegarde altéré ou un chemin symbolique entraîne un échec de récupération, sans effacer le checkpoint ni le journal de reprise. Les tests couvrent présence, absence, corruption et rollback PostgreSQL avec mutation du reçu. Ce garde-fou est indispensable avant d’inclure les builds natifs dans la transaction globale.

EN: `workspace/.symsvel/migrations.json` is outside the Back/Svelte source snapshot. The Composer checkpoint now saves it before any operation with a database backup. After successful database restoration, original receipt bytes and permissions are restored (or a newly created receipt file is removed). Tampered backup or symlinked path causes recovery failure without discarding the checkpoint or recovery journal. Tests cover present, absent and corrupted receipts and PostgreSQL rollback after receipt mutation. This safeguard is required before including native builds in the global transaction.


## Intégration transactionnelle des interfaces natives / Native interface transaction integration

FR : `ComposerTransactionRunner` accepte des plans Svelte préparés par le moteur natif. Il utilise `WorkspaceNativeApply` sous le même checkpoint que Composer, Back et la BDD. Le hook Composer conserve la synchronisation mais diffère ses builds uniquement pour cette opération ; après migrations, Settings et traductions, le runner construit l’union des scopes modifiés par les sources natives, les modules et la configuration API, ainsi que les artefacts manquants. `npm ci` est nécessaire si le manifeste npm ou son lock a changé ou si les dépendances manquent. Un échec du second build restaure notamment les sources, les artefacts, les manifestes de provenance et Composer. Les tests simulent les processus npm/Composer mais exercent les vrais snapshots. Cette intégration interne ne change pas encore la sémantique de la commande CLI sans argument ; raccordement de la préparation Back et de l’entrée globale dans un lot distinct.

EN: `ComposerTransactionRunner` accepts Svelte plans prepared by the native engine. It uses `WorkspaceNativeApply` within the same checkpoint as Composer, Back and the database. The Composer hook retains synchronization but defers builds only for this operation. After migrations, Settings and translations, the runner builds the union of native, module and API configuration changes, including missing artifacts. `npm ci` is required when the npm manifest or lock changed or dependencies are missing. Failure in the second build restores sources, artifacts, provenance and Composer manifests. Tests simulate npm/Composer processes but exercise real snapshots. This internal integration does not yet change the argument-free CLI command; Back preparation and global entry point are a separate step.


## Mise à jour globale sans argument / Argument-free workspace update

FR : le lanceur Tooling route désormais `symsvel update` (sans argument) vers la préparation native Back et de toutes les interfaces installées sur le canal enregistré. Les plans sont vérifiés avant Composer et appliqués dans la transaction existante, qui résout toutes les dépendances Composer même lorsque Back est déjà à jour. Les composants absents ne sont pas installés. Les commandes ciblées restent inchangées ; les arguments explicites sont conservés comme arguments Composer. L'opération globale est refusée en production. Tests avec dépôts Git locaux réels, processus Composer/npm simulés, vérification des conflits avant mutation et rollback Back/Svelte conjoint. Le lanceur est livré avec Tooling : une installation antérieure doit d'abord actualiser Tooling pour utiliser la nouvelle orchestration. La commande Symfony historique `symsvel:update` nécessite encore son réalignement ; CT avec la CLI et les vrais builds requis.

EN: the Tooling launcher now routes argument-free `symsvel update` to native Back preparation and every installed interface on the recorded channel. Plans are checked before Composer and applied in the existing transaction, which resolves all Composer dependencies even when Back is current. Missing components are not installed. Targeted commands are unchanged; explicit arguments remain Composer arguments. Global updates are refused in production. Tests use real local Git repositories, simulated Composer/npm processes, conflict checks before mutation and combined Back/Svelte rollback. The launcher ships with Tooling: an older installation must update Tooling first to use the new orchestration. The historical Symfony `symsvel:update` command still needs alignment; real CLI and build CT are required.


## Point d’entrée Symfony unifié / Unified Symfony entry point

FR : `php bin/console symsvel:update` délègue maintenant à `BackendNativeUpdater::updateWorkspace()`, comme le lanceur CLI sans argument. Le service `WorkspaceUpdater` historique n'est plus enregistré dans le conteneur ; sa classe et ses tests restent provisoirement présents, sans point d'entrée natif actif. Les messages propres à la commande Symfony utilisent le catalogue natif FR/EN, fallback EN ; les diagnostics techniques historiques et les sorties des sous-processus sont conservés. La dépendance Symfony Translation est explicite dans Tooling. Tests du routage, du refus prod et des catalogues. Les tests de transaction et le CT réel restent nécessaires avant promotion.

EN: `php bin/console symsvel:update` now delegates to `BackendNativeUpdater::updateWorkspace()`, matching the argument-free CLI launcher. The historical `WorkspaceUpdater` service is no longer registered; its class and tests temporarily remain without an active native entry point. Symfony command messages use native FR/EN catalogues with English fallback; existing technical diagnostics and subprocess output are preserved. Tooling explicitly requires Symfony Translation. Tests cover routing, production refusal and catalogues. Transaction tests and real CT are still required before promotion.


## Qualification réelle Git / Composer / npm / SQLite (04/12/2026)

FR : `RealWorkspaceUpdateTest` utilise les vrais processus et des dépôts Git locaux indépendants, un package Composer miroir, des archives npm locales et une base SQLite isolée. Il provoque un échec npm dans App après le build BO et une mutation SQL effectuée par un script Composer, vérifie la restauration de Back, des interfaces, des dépendances, de la BDD et des reçus, puis relance avec succès et vérifie l'absence de build inutile (Front inchangé et second update). Aucun accès à un projet client ni package distant n'est nécessaire. Le build Node est une fixture minimale, pas un build SvelteKit complet ; le script SQL représente une mutation post-migration, pas le compilateur de migrations natif. La qualification des vrais composants assemblés et les CT restent nécessaires. La CI Linux provisionne Node 22 et sqlite3.

EN: `RealWorkspaceUpdateTest` uses real processes, independent local Git repositories, a mirrored Composer package, local npm tarballs and an isolated SQLite database. It causes a real App npm failure after the BO build and a SQL mutation through a Composer script, checks restoration of Back, interfaces, dependencies, database and receipts, then retries successfully and verifies no unnecessary build (unchanged Front and second update). No client workspace or remote package is needed. The Node build is a minimal fixture, not a full SvelteKit build; the SQL script represents a post-migration mutation, not the native migration compiler. Assembled host qualification and CT remain required. Linux CI provisions Node 22 and sqlite3.


FR : le helper de processus de `RealWorkspaceUpdateTest` se nomme `runProcess`, pour ne pas redéfinir la méthode finale `TestCase::run()` de PHPUnit 13. EN: the process helper is named `runProcess` to avoid overriding PHPUnit 13's final `TestCase::run()` method.


## Qualification des vrais hôtes SvelteKit / Real SvelteKit host qualification

FR : le job `real-svelte-update` utilise les révisions qualifiées BO `06956fd`, App `0b11b91`, Front `4b438a1` et Documents `48e9fe4` (SHA complets dans la CI). Il monte un workspace temporaire et un package Composer local limité aux vrais fichiers Svelte de Documents, appelle le synchroniseur natif, exécute les vrais `npm ci` et builds Vite via la transaction globale et vérifie les assets statiques, l’origine API compilée, les dictionnaires FR/EN et la conservation des fichiers locaux. Une seconde passe force une modification native BO puis un échec App et compare les trois builds octet par octet. Node 24 suit la CI des hôtes. Le backend fixture n’exécute pas Symfony ni les migrations réelles : CT Choralys reste indispensable pour les API et la maintenance.

EN: `real-svelte-update` uses qualified BO `06956fd`, App `0b11b91`, Front `4b438a1` and Documents `48e9fe4` revisions (full SHAs in CI). It assembles a temporary workspace with a local Composer package containing the actual Documents Svelte sources, invokes the native synchronizer, runs real `npm ci` and Vite builds through the global transaction and verifies static assets, compiled API origin, EN/FR dictionaries and preservation of local files. A second pass introduces a BO native change followed by an App build failure and compares all three builds byte for byte. Node 24 matches host CI. The fixture backend does not execute Symfony or actual migrations: Choralys CT is still required for APIs and maintenance.


## Bootstrap facultatif après le socle / Optional bootstrap after baseline

FR : `create-project` utilise deux transactions distinctes, d'abord `require ... --bootstrap` réservé aux natifs, puis `require ... --bootstrap-optional` pour les modules publics choisis, avant le Setup Wizard. Le second mode interne n'autorise que des noms de modules SymSvel avec contrainte correspondant au canal, hors natifs, sans options Composer ni source locale. Setup doit rester pending, sans .env.local, reçu de migration ni journal de récupération ; le socle doit être présent dans le require racine, le lock, les packages installés et l'inventaire publié. Après résolution, avant les scripts applicatifs, Tooling vérifie à nouveau le socle, le canal, la source Git officielle, les métadonnées publiques FR/EN et les prérequis de scopes des packages sélectionnés. Une divergence entraîne le rollback existant de cette seconde transaction, sans annuler le socle déjà installé. Les plugins Composer/Flex conservent leur rôle habituel ; ce contrôle n'est pas un sandbox de code tiers. Les migrations des deux passes restent différées jusqu'au Setup. Le bootstrap natif reste strictement inchangé. Aucune activation automatique des fonctionnalités.

EN: `create-project` uses distinct transactions, first native-only `require ... --bootstrap`, then `require ... --bootstrap-optional` for selected public modules before Setup Wizard. The second internal mode allows only official SymSvel module names with channel-specific constraints, excluding natives, Composer options and local sources. Setup must remain pending without .env.local, migration receipts or recovery journal; the baseline must be present in root require, lock, installed packages and the published inventory. After dependency resolution and before application scripts, Tooling rechecks the baseline, channel, official Git origin, bilingual public metadata and scope requirements. Mismatch rolls back the second transaction through the existing checkpoint, preserving the already installed baseline. Composer/Flex plugins retain their usual role; this guard is not a third-party code sandbox. Both stages defer migrations until Setup. Native-only bootstrap remains unchanged. No automatic feature activation.

## Adoption des nouveaux modules natifs / Adoption of new native modules (08/12/2026)

FR : lorsque le plan Back natif est appliqué (mise à jour Back ciblée ou globale), `NativeModuleUpdate` lit le manifeste natif résultant et détermine les packages obligatoires absents du require racine, en tenant compte uniquement des interfaces installées. Les contraintes existantes restent intactes ; une dépendance uniquement require-dev conflictuelle est refusée. Le runner réutilise la préparation des dépôts dev puis exécute un unique composer require --no-update --no-scripts --no-interaction avant son update habituel, avec dev-dev explicite sur le canal dev et sélection native Composer en stable. Aucune seconde transaction, aucun script applicatif anticipé. Les nouveaux packages doivent être résolus et installés sur le canal attendu, avec versions et références lock/vendor concordantes avant la synchronisation, les migrations et les builds. Un échec restaure le checkpoint existant (manifestes, sources, vendor, BDD et interfaces). Aucun module n'est supprimé si le manifeste cesse de le déclarer ; les packages optionnels et les contraintes déjà présentes ne sont pas modifiés par l'adoption. Un projet historique sans manifeste conserve son ancien comportement. Un dépôt local incompatible avec dev-dev bloque la résolution, sans bascule silencieuse de canal. Les tests utilisent le moteur de mise à jour et les snapshots réels avec processus Composer simulés ; qualification réelle avec packages natifs disponibles et CT restent nécessaires. Le Tooling qui pilote la transaction doit déjà contenir cette évolution avant promotion du nouveau Back.

EN: when the native Back plan is applied (targeted Back or full update), NativeModuleUpdate reads the resulting native manifest and identifies mandatory packages missing from root require, considering only installed interfaces. Existing constraints are preserved; conflicting require-dev-only dependencies are refused. Runner reuses dev repository preparation and executes one composer require --no-update --no-scripts --no-interaction before its usual update, with explicit dev-dev on the dev channel and Composer-native selection on stable. No second transaction or early application scripts. Newly adopted packages must be resolved and installed on the expected channel with matching lock/vendor versions and references before synchronization, migrations and builds. Failure restores the existing checkpoint (manifests, sources, vendor, database and interfaces). A module is never removed when its native declaration disappears; optional packages and existing constraints are not modified by adoption. Historical projects without a manifest retain their previous behavior. An incompatible local repository blocks dev-dev resolution without silently switching channels. Tests use actual update engine and snapshots with simulated Composer processes; real native package qualification and CT remain required. The executing Tooling must already include this change before promoting new Back.

FR : un test supplémentaire exécute les vrais processus Composer hors réseau avec deux packages path locaux (versions stable 1.0.0 et dev-dev), vérifie que require --no-update ne modifie ni lock ni vendor ni scripts, puis qualifie les métadonnées après update et l'idempotence. Il ne remplace pas le test du graphe officiel ni le CT. 

EN: an additional test executes real offline Composer processes with two local path packages (stable 1.0.0 and dev-dev), verifies require --no-update changes neither lock, vendor nor scripts, then checks post-update metadata and idempotence. It does not replace official graph qualification or CT.

FR : la fixture de l'adoption transactionnelle simule aussi l'installation physique du package (entrée vendor, manifeste v1, scopes back et docs/dev et install-path Composer). Le registre natif et la découverte des migrations restent réels : la seule présence dans installed.json ne vaut pas installation valide. Le test vérifie explicitement la découverte du module adopté. Aucun assouplissement du registre.

EN: the transactional adoption fixture also simulates physical package installation (vendor entry, v1 manifest, back and docs/dev scopes and Composer install-path). Native registry and migration discovery remain real: installed.json alone does not establish a valid installation. The test explicitly checks discovery of the adopted module. No registry guard is relaxed.

## Qualification des projections pendant une mise à jour / Projection qualification during updates

FR : Tooling appelle la vérification native en lecture seule `symsvel:documents:projections:verify` après les migrations et la synchronisation Settings/Languages, avant la fin de la transaction Composer et avant l'effacement du journal de migrations de production. La vérification finale du noyau de production la répète avant libération du verrou HTTP. Elle exige le service de la version Contents livrée et ne crée/supprime aucun fichier ; une incohérence (y compris une tentative interrompue) refuse la livraison. Le code de vérification Contents est la seule autorité sur les destinations. Un changement incompatible de catalogue ou d'éligibilité nécessite le retrait explicite des publications concernées AVANT livraison, puis leur republication après succès. La restauration SQL ne doit jamais être utilisée comme compensation d'une mutation physique. Une livraison prod refusée conserve son état de maintenance/journal selon le mécanisme existant ; pas de rollback automatique. Les URL statiques déjà connues et caches CDN ne sont pas bloqués par le verrou HTTP : la barrière n'est pas une révocation physique. La quiescence de tous les écrivains pendant toute la transaction reste obligatoire. La vérification ne certifie pas la présence physique ou le SHA des octets. L'opération de première adoption doit installer Tooling avant l'activation runtime (un ancien lanceur Composer déjà chargé ne reçoit pas les nouveaux hooks en cours d'exécution). Les anciens Contents stables, dépourvus de journal, ne déclenchent pas ce contrôle. Aucun changement dans Back/Core ni activation des écrivains dans cette passe. Qualification réelle des commandes et parité FR/EN, CT de mise à jour/rollback et de livraison encore requis.

EN: Tooling invokes native read-only `symsvel:documents:projections:verify` after migrations and Settings/Languages synchronization, before the Composer transaction completes and before clearing the production migration journal. Final production kernel verification repeats it before releasing the HTTP gate. It requires the delivered Contents service and creates/deletes no files; inconsistent or interrupted attempts refuse delivery. Contents verification is the sole authority on destinations. Incompatible catalogue/eligibility changes require explicit withdrawal of affected publications BEFORE delivery, then explicit republication after success. SQL restore must never compensate for physical mutations. Refused production delivery retains maintenance/journal state under existing mechanisms; no automatic rollback. Previously known static URLs and CDN caches are not blocked by the HTTP gate: this is not physical revocation. Full-transaction writer quiescence remains mandatory. Verification does not certify physical presence or byte digests. First adoption must install Tooling before runtime activation (a previously loaded Composer runner does not gain new hooks mid-execution). Older stable Contents versions without a journal do not trigger this check. No Back/Core changes or writer activation in this increment. Real command qualification and FR/EN parity, update/rollback and delivery CT still required.
