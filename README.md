# SymSvel Tooling

<!-- symsvel-brand:start -->
<p align="center">
  <a href="https://symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/mark.png" alt="SymSvel Framework" width="48"></a>
  &nbsp;&nbsp;
  <a href="https://doc.symsvel.com/"><img src="https://raw.githubusercontent.com/Symsvel-Framework/symsvel-tooling/07264829c404bcaecf1d8ce25c6a71e5beab2ae9/resources/documentation/theme/zeko.webp" alt="Zeko, le gecko SymSvel" width="88"></a>
</p>
<p align="center"><a href="https://symsvel.com/">Site officiel</a> · <a href="https://doc.symsvel.com/">Documentation développeur</a></p>
<!-- symsvel-brand:end -->

> Les guides destinés au développeur sont sous `docs/guides/`. Le reste de `docs/` conserve les contrats internes et les notes de maintenance consultables sur GitHub.

> [!IMPORTANT]
> **Vous souhaitez utiliser SymSvel ? Rendez-vous sur [SymSvel CLI](https://github.com/Symsvel-Framework/symsvel-cli).** Ce dépôt est un **composant du framework**, pas un point d'installation autonome. Création de projets, installation des modules et mises à jour passent par la CLI. Les éventuelles commandes Composer, npm ou Symfony décrites ci-dessous concernent le travail des mainteneurs, sauf indication explicite contraire.

> [!WARNING]
> **SymSvel est en cours de développement.** Les fonctionnalités et procédures peuvent évoluer ou présenter des anomalies. **Utilisation à vos risques et périls.**

Bundle Symfony `symsvel-framework/tooling` : opérations de développement et de maintenance d'un workspace SymSvel. **La CLI autonome `symsvel` est l'unique point d'entrée des développeurs utilisateurs** ; les commandes `php bin/console symsvel:*` sont des interfaces Symfony internes réservées aux mainteneurs et au diagnostic.

> Référence de travail : branche `feat/60-update-init-simplification` (PR #62), coordonnée avec la CLI PR #10. Les parcours GitHub/Satis et les crash-tests XT ne sont pas encore validés de bout en bout. Ne pas confondre CI verte et validation terrain.

## Bilan CT XT multi-SGBD du 11 novembre 2026

Les crash-tests d'installation sur le workspace XT vierge ont abouti avec **PostgreSQL, MySQL, SQLite et MariaDB**. Le parcours validé comprend la création/configuration de la base, l'exécution des migrations natives Doctrine Schema (Admins, Roles, ACLs, Users), la création du premier administrateur, les builds Svelte et le routing. Pour MariaDB, le contrôle SQL a confirmé les tables `doctrine_migration_versions`, `symsvel_acl_rules`, `symsvel_admins`, `symsvel_roles` et `symsvel_users`, ainsi qu'un administrateur activé avec le rôle `ROLE_DEV`. Ne pas publier d'identifiants ni de hashes issus des CT.

**Incident de CT distinct du fonctionnement multi-SGBD :** une tentative a été perturbée par un terminal de Setup précédent resté ouvert pendant la recréation du workspace. Les états `running` et `recovering` observés dans le nouveau workspace et le refus du bootstrap ne constituent pas une preuve de défaut Doctrine ou MariaDB. L'interaction exacte entre processus n'a pas été tracée ; la protection contre deux installations concurrentes reste à auditer, sans modification architecturale décidée à ce stade. Pour les prochains CT, arrêter tous les processus de Setup avant de supprimer/recréer XT.

**Périmètre de validation :** ces résultats valident l'installation initiale et les contrôles fonctionnels mentionnés, pas les parcours `require/update/remove`, les rollbacks, le canal stable via Satis, la 2FA ou l'i18n. Avant publication : vérifier les CI sur les commits de release, les versions et dépendances inter-dépôts, les documents et les parcours de maintenance encore requis. Le suivi npm temporaire doit être traité explicitement avant release.

## Architecture et responsabilités

- **CLI** : création de projets, sélection du canal `stable` ou `dev`, opérations utilisateur sur les packages et composants.
- **Tooling** : installation, synchronisation des modules, migrations, transactions, mises à jour natives et récupération.
- **Core / Back** : exécution Symfony et socle applicatif léger ; la logique métier appartient aux modules.
- **BO / App / Front** : composants SvelteKit dont les fichiers installés appartiennent au projet.

Le canal de distribution est enregistré dans `backend/.symsvel/project.json` et **ne dépend pas de `APP_ENV`**. L'ancien environnement `core` n'est plus utilisé. Voir [le contrat de provenance de la CLI](https://github.com/Symsvel-Framework/symsvel-cli/blob/feat/persist-project-channel/docs/reference/provenance.md).

## Création d'un projet (parcours utilisateur)

```bash
symsvel doctor
symsvel create-project --components=all
# Projet de développement / crash-test :
symsvel create-project --components=all --dev
```

`--components=bo|app|front|all` sélectionne les interfaces, le BO étant inclus. Symfony réside dans `backend/`, les interfaces dans les dossiers frères `bo/`, `app/`, `front/`. La CLI pilote le Setup Wizard. Pour reprendre un setup interrompu : `symsvel setup`.

La commande Symfony `php bin/console symsvel:install --components=all` existe toujours dans le Tooling pour l'installation des interfaces ; **elle ne remplace pas** le parcours de création de projet de la CLI. Elle refuse une arborescence où Symfony n'est pas dans `backend/`, refuse les installations partielles ambiguës et ne doit pas écraser des composants préexistants.

### Initialisation documentaire

`WorkspaceInitializer` prépare `dev-doc/docs/`, `admin-doc/docs/`, `user-doc/docs/`, les `.gitignore` documentaires, `dev-doc/mkdocs.yml`, des pages d'accueil minimales et `secrets/.env.example` sans écraser les fichiers existants. `dev-doc` reste strictement hors du déploiement de production ; les documentations administrateur/utilisateur sont intégrées aux interfaces BO/App, sans vhost public dédié. Il crée ensuite un environnement Python isolé sous `dev-doc/.venv/`, installe MkDocs depuis `dev-doc/requirements.txt` et construit le site local dans `dev-doc/site/`. Python 3 est requis sur la machine de développement ; aucune opération MkDocs n'est réalisée sur le VPS. Le mécanisme de setup prépare aussi un jeton local dans `.symsvel/setup-token` : ne pas le versionner ni le divulguer. La génération documentaire est un chantier distinct.

## Maintenance : deux parcours différents

```bash
# Mise à jour sélective d'un package Composer :
symsvel update symsvel-framework/module-test-back
# Installation ou mise à jour native d'une interface :
symsvel update bo
```

`symsvel update bo|app|front` délègue à `symsvel:component:update`. Si le composant est absent, le Tooling utilise son installateur de cycle de vie ; sinon, `ComponentUpdater` compare la référence native, la nouvelle version officielle et les fichiers locaux. Il conserve les modifications locales non conflictuelles et refuse les collisions. Les sources officielles sont récupérées hors des dépôts Git applicatifs. **Il n'effectue pas de `git merge --ff-only`, de checkout ou de reset des interfaces du projet.**

`symsvel update <package>` passe par le lanceur transactionnel Composer. `symsvel update` sans cible et `php bin/console symsvel:update` ne doivent pas être assimilés à la mise à jour sélective d'une interface : le second point d'entrée utilise `WorkspaceUpdater` et possède son propre périmètre de snapshots.

Détails : [contrat des mises à jour natives](docs/component-updates-v1.md) et [transactions Composer](docs/composer-transactions.md).

## Modules Composer et Symfony Flex

Les modules `symsvel-framework/module-*` sont des packages Composer. Les recettes Symfony Flex déclarent les Bundles et imports de routes ; le Tooling prend en charge synchronisation Svelte, migrations, installation et retrait des ressources gérées. Le développement s'effectue dans le dépôt du module ou un workspace, jamais directement dans `vendor/`.

```bash
symsvel make:module documents --scopes=back,bo,app
symsvel require symsvel-framework/module-test-back
symsvel update symsvel-framework/module-test-back
symsvel remove symsvel-framework/module-test-back
```

Le ModuleMaker est implémenté dans Tooling et partagé avec la CLI. Il produit un modèle de recette Flex ; **la publication dans le catalogue de recettes est une étape distincte**. L'intégration Composer/Flex existe dans le code et les tests, mais son parcours réseau complet sur XT reste à valider. Les modules requis par le socle ne doivent pas être désinstallés.

Références : [contrat des modules](docs/modules/contrat.md), [commandes et migrations](docs/modules/commandes.md), [contrat de manifeste](docs/module-contract-v1.md).

## Transactions, rollback et nettoyage

Le lanceur Composer de Tooling est utilisé par `symsvel require/update/remove`. Il encadre les manifests, les sources et dépendances, les artefacts des interfaces, et la sauvegarde BDD **dans les conditions documentées**. PostgreSQL et SQLite sont les moteurs couverts par le checkpoint global ; l'absence de configuration BDD ou une restauration impossible limite les garanties. Composer natif n'est pas intercepté. Les effets externes ne sont pas annulés par les checkpoints locaux.

Après succès, les checkpoints éligibles sont nettoyés ou inscrits dans `backend/.symsvel/cleanup-pending.json` pour reprise :

```bash
php bin/console symsvel:cleanup
```

En cas de rollback incomplet, les checkpoints sont conservés pour diagnostic et **ne doivent pas être nettoyés automatiquement**. Voir [transactions et limites](docs/qualite/transactions.md).

## Qualité et validation

```bash
composer install
composer qa
```

Les tests automatisés et la CI ne remplacent pas les crash-tests XT sur Mac. Avant merge des PR CLI #10 et Tooling #62 : vérifier les parcours réels GitHub/Satis, le Setup Wizard, les modules, migrations, mises à jour, désinstallations et rollbacks. Toute modification de code doit actualiser sa documentation. Ne pas exécuter les opérations de maintenance sur un serveur de production.


### Chantier setup en deux phases (en cours)

L'installation initiale doit préparer les sources et modules sans déclencher de build Svelte. La première phase du Setup configure le projet, la base choisie parmi PostgreSQL, MySQL, MariaDB et SQLite, puis exécute les migrations. La deuxième phase crée directement le premier administrateur sans fichier temporaire de secrets. La finalisation lance les builds après les migrations, puis clôt le setup. Les tests doivent vérifier les reprises après erreur, les permissions du fichier `.env.local` et l'absence de build prématuré. Cette section décrit la cible et non l'état implémenté.

La machine d'état introduit `database_ready` entre `running` et `completed`, afin de matérialiser la fin des migrations avant la création de l'administrateur. Le parcours du Wizard et le découpage des commandes restent à adapter avant validation du chantier.

**Compatibilité transitoire :** le module natif `symsvel-module-admins` impose encore `running` et le fichier `pending-admin.json` pour `symsvel:admins:bootstrap`. La commande actuelle conserve donc cette séquence jusqu'à la migration coordonnée du module Admins. L'état `database_ready` est défini mais son exploitation complète dans le parcours à deux écrans reste à implémenter.

La commande `symsvel:setup:database` (en cours de raccordement au Wizard) réalise exclusivement la création de la base et la compilation/exécution des migrations, puis passe de `running` à `database_ready`. Elle ne crée aucun administrateur, ne lance aucun build et ne marque jamais le setup comme terminé. Un état `database_ready` permet une reprise sans réexécuter les migrations. La commande historique `symsvel:setup:finalize` reste temporairement disponible pour les installations non migrées. Les erreurs de sous-processus ne doivent pas exposer les secrets de connexion.

Les tests de `SymSvelSetupDatabaseCommand` couvrent la réussite de la phase BDD seule, l'absence de réexécution après `database_ready`, la reprise depuis `running` après échec des migrations et le blocage en présence d'un journal de récupération. Ils simulent les sous-processus Symfony ; les tests réels multibase restent requis.

Correctif de fixture : dans le test de reprise, `\$argv` doit rester littéral lors de la génération du faux `bin/console` et n'être évalué que par le sous-processus. Cela évite les warnings PHPUnit liés à l'interpolation prématurée.

Le chemin `ComponentLifecycleInstaller` respecte également `SYMSVEL_DEFER_BUILDS=1` : après synchronisation des modules Svelte, le build npm est différé pendant l'installation initiale. Hors de cette variable, le build reste obligatoire et son échec conserve le comportement transactionnel précédent. La commande de finalisation des builds et sa validation de bout en bout restent à réaliser.

La nouvelle commande `symsvel:setup:complete` finalise le parcours à deux phases uniquement depuis `database_ready`. Elle appelle `symsvel:admins:bootstrap:verify`, puis `npm run build` pour chaque composant présent (`bo`, `app`, `front`), et ne passe à `completed` qu'après réussite de toutes les étapes. Une erreur conserve `database_ready` et permet une reprise ; une exécution en état `completed` ne rejoue rien. Les sorties des sous-processus ne sont pas réémises afin d'éviter la divulgation de secrets. La commande historique `symsvel:setup:finalize` est conservée. Les tests unitaires couvrent le refus si la vérification échoue, l'idempotence sans interface et le rejet d'un composant invalide. Les vrais builds seront éprouvés en crash-test.

### Stabilisation Setup PostgreSQL

La commande interne `symsvel:setup:database` accepte `DATABASE_URL` dans `backend/.env.local`, avec ou sans guillemets, puis crée la base PostgreSQL et exécute les migrations des modules Composer. L'absence de cette variable bloque la phase sans modifier l'état initial. Les tests couvrent les deux formes et la configuration manquante. Le support MySQL/MariaDB/SQLite, i18n et 2FA reste hors périmètre de cette stabilisation ; la validation distribuée nécessite un merge suivi des crash-tests XT.

### Diagnostic temporaire npm du Setup (09/11/2026)

Pendant le crash-test local, le parcours Setup ajoute des traces dans `.symsvel/npm-trace.log` à la racine du workspace. Les étapes CLI, contrôleur et Tooling journalisent l'horodatage, le PID, le chemin npm et le PATH utiles au diagnostic ; Tooling journalise également la commande de build choisie et son code de sortie. Aucun secret ni environnement complet n'est journalisé. Ces traces sont temporaires, réservées au diagnostic local et doivent être retirées après identification de la cause. Ne pas publier ce journal.

## Intégration continue GitHub-hosted (22/11/2026)

Les workflows de ce dépôt public s'exécutent sur **GitHub-hosted Ubuntu 24.04**, avec les dépendances installées dans chaque job (plus de runner Docker local). Le workflow actif est `.github/workflows/ci.yml`. La CI conserve les tests de rollback sur PostgreSQL 17, MySQL 8.4 et MariaDB 11.8, démarrés en services éphémères. La configuration de `mysqldump` évite les statistiques de colonnes incompatibles avec MariaDB. Les publications GitHub Release par tag exécutent aussi leurs workflows sur GitHub-hosted.

Les runners auto-hébergés du mainteneur restent réservés à `symsvel-packages` et `symsvel-recipes` (privés). Les CI et les crash-tests locaux sont des validations distinctes.


### Correctif SQLite au Setup (11/11/2026)

Le Setup détecte une `DATABASE_URL` SQLite de la forme `sqlite:///%kernel.project_dir%/chemin/relatif.db`, crée son répertoire parent si nécessaire et **n'exécute pas** `doctrine:database:create --if-not-exists` : DBAL ne prend pas en charge `listDatabases()` sur SQLite. La première connexion aux migrations ouvre/crée le fichier SQLite. PostgreSQL, MySQL et MariaDB conservent la commande Doctrine existante. Un test automatisé vérifie la sélection du parcours SQLite et la préparation du dossier (fixture `.env.local` avec guillemets et retour à la ligne réels, corrigée après un échec CI) ; le CT XT SQLite reste à confirmer avant release. Ne jamais considérer la CI seule comme validation du CT.

## Licence MIT et contributions

Ce dépôt est distribué sous [licence MIT](LICENSE). Le code peut être utilisé, modifié et redistribué, y compris dans des projets commerciaux ou propriétaires, dans les conditions de cette licence (notamment la conservation de la notice de copyright et de licence).

**Contribuer :** créer un fork, puis proposer une pull request vers `dev` lorsque cette branche existe, sinon vers la branche par défaut. Expliquer la modification et fournir les tests et la documentation concernés. Les mainteneurs conservent la maîtrise des revues, des validations (CI et crash-tests), de l'intégration et des releases officielles. Une PR ne garantit pas son acceptation.

**Versions officielles :** seules les versions diffusées par l'organisation [Symsvel-Framework](https://github.com/Symsvel-Framework) sont officielles. Les forks sont libres sous MIT, mais ne doivent pas être présentés comme officiellement approuvés par les mainteneurs. Cette distinction n'ajoute aucune restriction aux droits accordés par la licence MIT sur le code.

### Setup initial : migrations de modules déjà versionnées

Lors de `symsvel:setup:database`, Tooling lance la découverte Composer avec `--setup-initial` (réservé à l'état `running` du Setup et à `--execute`). Pour chaque source de module non encore enregistrée, un fichier `backend/migrations/Version*.php` déjà présent et reconnu comme compilation SymSvel est **réutilisé** sans être écrasé ; un fichier absent est compilé. Une collision avec un fichier de provenance non reconnue est refusée. Doctrine exécute les migrations et le registre `.symsvel/migrations.json` est écrit seulement après succès. En cas d'échec, les fichiers versionnés réutilisés ne sont jamais supprimés par le rollback ; seuls les nouveaux fichiers générés peuvent être nettoyés. Les migrations propres au projet sont préservées.

Le Setup reste en `APP_ENV=prod` en production. La commande ordinaire `symsvel:module:migrations:compile --execute` demeure interdite en production hors Setup initial. Les migrations Schema compilées utilisent la plateforme DBAL de la connexion au moment de leur exécution et ne nécessitent pas de recompilation spécifique pour PostgreSQL ou MySQL. Ce mécanisme concerne **uniquement la première installation**, pas la mise à jour d'une base existante. Validation CI et crash-tests sur les SGBD cibles requis avant promotion stable.

Tests de non-régression ajoutés à `ModuleMigrationExecutorTest` : échec avec migration en cours (journal conservé et fichiers intacts), puis échec d'écriture du registre après exécution (compensation Doctrine, conservation d'un fichier versionné réutilisé et suppression du seul fichier nouvellement compilé). Ces tests restent à exécuter et à confirmer en CI ; la couverture de la découverte/réutilisation par la commande elle-même doit encore être complétée.

La résolution des migrations du Setup initial est isolée dans `InitialSetupMigrationResolver` et couverte par cinq tests : compilation si absente, réutilisation sans réécriture, collision avec une migration étrangère, collision entre modules, refus d'un dossier `migrations/` symbolique. Les tests de compensation du rollback sont dans `ModuleMigrationExecutorTest`. Le script Composer `qa` inclut le lint des nouveaux fichiers et PHPUnit. L'exécution CI et le CT PostgreSQL restent des validations distinctes.

Correctif de maintenance : après extraction du résolveur de migrations, suppression d'un bloc conditionnel résiduel et d'une accolade supplémentaire dans `SymSvelModuleMigrationsCompileCommand` qui provoquaient une erreur de syntaxe PHP. Validation attendue : lint PHP, suite PHPUnit et CI verte avant CT de production.

Correctif de syntaxe des tests de rollback : les deux clauses `catch` utilisent désormais le nom PHP `\\RuntimeException` avec un seul antislash dans le code source (ancien échappement doublé invalide). Validation CI à confirmer.

## Participer et soutenir le projet

SymSvel est un projet en cours de développement. Pour contribuer, proposer une amélioration ou échanger avec le mainteneur : **[xavier@xavier-tezza.fr](mailto:xavier@xavier-tezza.fr)**.

SymSvel vous est utile et vous souhaitez me remercier ? **Offrez-moi une bière ! 🍺** (lien PayPal à compléter avant l'ouverture publique).

### Vérification interne de livraison / Internal delivery verification

FR : la commande de vérification prod `symsvel:production:verify --revision=<SHA> --env=prod --no-interaction` est réservée à la CLI. Elle contrôle la connexion BDD et la liveness interne du kernel sous le marqueur de maintenance de la révision. Elle ne rouvre jamais le service. Voir docs/ci.md pour les prérequis, tests et limites ; raccordement CD en cours.

EN: the production verification command `symsvel:production:verify --revision=<SHA> --env=prod --no-interaction` is CLI-only. It checks database connectivity and internal kernel liveness under the revision's maintenance marker. It never reopens the service. See docs/ci.md for prerequisites, tests and limitations; CD wiring is in progress.

FR : l'adaptateur interne CLI `bin/symsvel-production-deliver.php` conserve le verrou natif durant la mutation du transport Git et la vérification fixe du kernel/BDD dans un nouveau processus PHP. Il ne dépend pas de Composer pendant la mutation ; voir docs/ci.md pour les responsabilités du transport et les qualifications encore requises.

EN: internal CLI adapter `bin/symsvel-production-deliver.php` holds native maintenance throughout Git transport mutation and fixed kernel/database verification in a fresh PHP process. No Composer autoload during mutation; see docs/ci.md for transport responsibilities and remaining qualification.

## Provisionnement du stockage documentaire / Document storage provisioning

Le contrat interne et les limites de la première brique sont documentés dans [Document storage provisioning](docs/document-storage-provisioning.md). / The internal contract and initial limitations are documented in [Document storage provisioning](docs/document-storage-provisioning.md).

## First production install: HTTP account / Premier déploiement : compte HTTP

FR : sur un clone Linux neuf, le hook Composer interactif du Back délègue à `ProductionHttpAccountSelection` avant la compilation Symfony. Le compte de déploiement, les comptes PHP-FPM visibles (si disponibles) et la saisie manuelle sont proposés sans choix par défaut. La liste de processus ne prouve pas l'identité du vhost ; l'opérateur la confirme explicitement. Les noms et UID non privilégiés sont vérifiés par POSIX, puis `ProductionRuntimePermissions` applique le contrat existant sur les deux racines neuves/vides uniquement. Annulation ou choix invalide : arrêt avant compilation, sans suppression des données. Aucune préférence ni nouveau droit n'est enregistré ailleurs. La variable explicite `SYMSVEL_PRODUCTION_HTTP_USER`, l'installation non interactive, les racines déjà présentes et le Setup déjà initialisé conservent leur comportement. Les permissions préprovisionnées, les racines non vides et les autres plateformes restent du ressort de l'hébergement ; le Setup valide toujours les écritures HTTP réelles.

EN: on a fresh Linux clone, the interactive Back Composer hook delegates to `ProductionHttpAccountSelection` before Symfony cache compilation. The deployment account, visible PHP-FPM accounts (if available) and manual entry are offered without a default. Process visibility does not prove a virtual host's identity; the operator explicitly confirms it. POSIX validates non-root names and UIDs, then `ProductionRuntimePermissions` applies the existing contract to the two new/empty roots only. Cancellation or an invalid choice stops before compilation, without deleting data. No preference or additional grant is stored elsewhere. The explicit `SYMSVEL_PRODUCTION_HTTP_USER` override, noninteractive installation, existing roots and initialized Setup retain their previous behavior. Host-provisioned permissions, nonempty roots and other platforms remain the host's responsibility; Setup still checks actual HTTP writes.
