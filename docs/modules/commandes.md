# Commandes des modules SymSvel

La CLI `symsvel` est le point d'entrée utilisateur pour installer, mettre à jour ou retirer des packages. Les commandes Symfony du Tooling servent à la synchronisation, aux migrations, aux plans et à la récupération. **Composer/Flex est intégré au code**, mais la résolution réseau officielle et le parcours XT complet restent à valider.

## Parcours utilisateur

```bash
symsvel make:module documents --scopes=back,bo,app
symsvel require symsvel-framework/module-test-back
symsvel update symsvel-framework/module-test-back
symsvel remove symsvel-framework/module-test-back
```

Le canal `dev` ou `stable` vient de `backend/.symsvel/project.json`, pas de `APP_ENV`. La CLI délègue les opérations Composer au lanceur transactionnel du Tooling. Les contraintes explicites fournies à `require` restent prioritaires.

## Commandes Symfony internes

Depuis `backend/`, préfixer les commandes par `php bin/console` :

| Commande | Fonction |
| --- | --- |
| `symsvel:make:module <name>` | Génération avec ModuleMaker |
| `symsvel:module:plan` | Prévisualisation des modules |
| `symsvel:cleanup` | Reprendre le nettoyage des seuls checkpoints de transactions terminées |
| `symsvel:module:sync` | Inventaire et carte des Bundles |
| `symsvel:module:sync:svelte` | Synchronisation des ressources Svelte |
| `symsvel:module:migrations:compile` | Compilation des migrations |
| `symsvel:module:migrations:recovery:status` | Diagnostic d'une récupération |
| `symsvel:module:migrations:recover` | Récupération des migrations |
| `symsvel:module:remove:plan <module>` | Plan de suppression et dépendants |
| `symsvel:module:remove:migrations:plan <module>` | Préparation de la suppression SQL |
| `symsvel:module:remove:migrations:execute <module>` | Suppression SQL après confirmation |
| `symsvel:module:remove:recovery:status` | Diagnostic de récupération après retrait |

Les signatures exactes et options sont fournies par `php bin/console <commande> --help`. Un plan ou un statut ne doit pas être confondu avec une exécution. Les sources de migration sont collectées auprès des modules et triées globalement par nom de fichier avant compilation. Cette préparation ne modifie pas l'orchestration Doctrine. Les migrations sont actuellement ordonnées selon les dépendances lors de la planification des modules ; la suppression destructrice nécessite les confirmations et protections du Tooling. Après incident, consulter les états de récupération avant une nouvelle opération.

Le Maker produit un **modèle** de recette Flex ; sa publication dans `symsvel-recipes` et son référencement sont distincts. Ne pas développer directement dans `vendor/`.

Voir [le contrat des modules](contrat.md) et [les transactions Composer](../composer-transactions.md).

### Contrat des versions de migration (chantier en cours)

Chaque fichier source doit être nommé `VersionYYYYMMDDHHMMSS.php`. Le compilateur conserve cet identifiant dans `backend/migrations/` et refuse une version déjà présente au lieu de la renommer. Les fichiers historiques `001_*.php` des modules natifs doivent être normalisés avant utilisation de cette branche. Le compilateur génère une migration Doctrine qui compare le schéma réel de la connexion DBAL avec une copie modifiée par les opérations `Schema` du module, puis transmet les instructions SQL adaptées à la plateforme à `addSql()`. Les migrations de données conservent leurs appels `addSql()`. **Ce mécanisme doit encore être validé en intégration sur PostgreSQL et MySQL avant tout merge.** Les fichiers historiques `001_*.php` restent incompatibles tant que les modules natifs ne sont pas normalisés.

## Génération depuis le workspace Framework

Depuis une racine contenant les dépôts frères `symsvel-cli/` et `symsvel-tooling/`, `symsvel make:module mail --scopes=back,bo` crée `symsvel-module-mail/` directement à la racine. Le nom Composer reste `symsvel-framework/module-mail`. Le Maker accepte également `symsvel-module-mail` comme nom d'entrée. Depuis un projet utilisateur classique, le parcours historique de génération dans `modules/mail/` est conservé.

## Synchronisation des paramètres de modules (en cours)

Après les migrations d'une transaction Composer disposant d'une base configurée et du module Settings, `ComposerTransactionRunner` rafraîchit l'inventaire Composer via `symsvel:module:sync --source=composer`, puis appelle la commande interne `symsvel:settings:sync`. Cette dernière est fournie par Settings et gère les lignes de `symsvel_settings` et `backend/.symsvel/modules-params.json`. Ce branchement ne couvre pas encore la finalisation du Setup initial sans `DATABASE_URL` lors du bootstrap, ni tous les scénarios de récupération. La commande Symfony interne n'est pas une nouvelle interface utilisateur publique. Validation CI et CT XT requise.

### Exécutable PHP des sous-processus

Tooling utilise `SymSvel\Tooling\Process\PhpCliExecutableResolver`. Le réglage serveur facultatif `SYMSVEL_PHP_CLI` (chemin absolu recommandé, ou nom d'exécutable résolu via PATH) est prioritaire. Sans réglage explicite, `Symfony\Component\Process\PhpExecutableFinder::find(false)` fournit le binaire, notamment via PHP_BINDIR quand PHP_BINARY et PATH sont indisponibles. Le résultat doit être un fichier exécutable absolu et un CLI PHP >= 8.4 ; un réglage invalide est refusé sans repli silencieux. Les arguments sont transmis séparément, sans interprétation shell.

Ce contrat s'applique à la préparation et à la finalisation du Setup, aux migrations, aux transactions Composer, à la synchronisation des interfaces et aux mises à jour. La préparation résout le binaire avant toute transition ou opération sur la BDD. Un Setup déjà en `running` conserve cet état si la résolution échoue et peut être repris.

En cas d'échec, `symsvel:setup:database` indique l'étape, le SAPI, le binaire PHP et la classe et localisation de l'exception dans sa sortie de diagnostic. En production, consulter le journal privé du Setup, sans publier de secrets.

La préparation initiale de la base (`symsvel:setup:database`) synchronise les paramètres après les migrations Doctrine natives, avant `DATABASE_READY`. La finalisation historique (`symsvel:setup:finalize`) les synchronise après les migrations. Pour Composer, l'inventaire des modules est rafraîchi avant le chargement du conteneur Symfony, puis les paramètres après les migrations. La synchronisation reste conditionnelle à Settings et à une BDD configurée. Les CI et les crash-tests XT restent requis avant validation.

Les tests de transaction Composer vérifient maintenant l'appel explicite de rafraîchissement de l'inventaire après Composer, y compris lorsque la transaction ne comporte pas de migration. Les attentes historiques qui ne comptaient que l'appel Composer ont été ajustées. La commande de synchronisation des paramètres reste conditionnelle à la présence du module Settings et à une connexion BDD configurée.

### Visibilité des tests ignorés en CI

La CI du Tooling lance PHPUnit avec `--display-skipped` en plus de `--display-warnings --fail-on-warning`. Les motifs des tests ignorés apparaissent dans les logs du job PHPUnit pour distinguer les prérequis absents des exclusions à corriger. Ce réglage ne change ni l'exécution ni le statut des tests ignorés.

## Publication des métadonnées Composer et droits locaux (CT App du 17/11/2026)

La transaction Composer de Tooling publie `backend/.symsvel/modules.json` (inventaire) et `backend/.symsvel/bundles.php` (classes de bundles) via un fichier temporaire et renommage atomique. `tempnam()` crée ce fichier avec des permissions restrictives `0600` : après installation depuis le compte CLI, un processus PHP local exécuté sous un autre utilisateur ne pouvait pas lire le registre et générait `file_get_contents(.../backend/.symsvel/modules.json): Permission denied` lors du CT d'inscription App.

Les deux écrivains Composer publient maintenant les **seules métadonnées techniques non secrètes** en mode `0644`, avant le renommage atomique. Lors d'une publication identique, ils restaurent également ces permissions pour corriger un fichier antérieurement généré en `0600`. Les répertoires `.symsvel` doivent rester traversables par l'utilisateur PHP. Cela ne modifie pas les permissions des secrets (`.env.local`), des sauvegardes et des journaux de récupération, qui doivent rester protégés. La logique d'inscription Users/App n'est pas modifiée.

`ComposerModulePlannerTest::testComposerMetadataIsReadableAfterAtomicPublicationAndReuse` couvre la publication et le cas du fichier ancien en `0600`. L'origine exacte de l'appel HTTP au registre d'outillage reste à tracer indépendamment : l'interface publique ne doit pas exécuter une opération de maintenance pour gérer une inscription. CI et CT multi-utilisateurs requis avant clôture ; éviter un `chmod -R` du workspace.


## Publication locale des dictionnaires de traduction (17/11/2026)

\`SymSvel\Tooling\I18n\TranslationFilePublisher\` est l'unique écrivain des fichiers TypeScript générés. Le module Languages reste propriétaire des clés et des textes en BDD, de la génération du contenu et de l'export CSV. Tooling reçoit seulement le backend du projet, le scope \`bo|app|front\`, la langue et le contenu déterministe produit par Languages ; il ne contient aucune logique métier ni analyse de traductions.

L'API de publication BO est uniquement disponible en environnement Symfony \`dev\`, aux requêtes locales (loopback), derrière les ACL \`languages.manage\`. Aucun endpoint d'écriture de sources ne doit être publié en production. L'écrivain vérifie les composants installés, les répertoires réels et l'absence de liens symboliques dans le chemin cible avant d'écrire \`<workspace>/<scope>/src/lib/i18n/generated/<language>.ts\`. Un fichier existant doit contenir la signature de génération SymSvel, sinon l'écriture est refusée. L'écriture est atomique (temporaire + renommage), idempotente et ne lance pas de build. Les chemins hors composants connus et les codes langue non conformes sont refusés. Les secrets et autres fichiers de l'application ne sont jamais traités.

Le test \`TranslationFilePublisherTest\` contrôle publication, remplacement, absence de changement, refus de fichier personnalisé, symlinks et traversée de répertoires. La synchronisation des composants et la publication des traductions sont deux registres indépendants : le synchroniseur des sources de modules ne doit pas supprimer les traductions générées. Après validation du CT, la CD build SvelteKit à partir des fichiers versionnés ; une simple écriture n'actualise pas les bundles existants. Le mapping de dossiers renommés n'est pas encore pris en charge par ce premier écrivain, qui exige le répertoire \`backend\` et les composants nommés \`bo/app/front\` au même niveau.

## Technical output language

In accordance with ADR 0012, the native Tooling console commands use English for help, progress, warnings and errors, including installation, module synchronization, migration compilation and recovery, removal, cleanup and Setup finalization. Command names, options, exit codes, JSON keys, migration journal states and confirmation fingerprints are unchanged. External process output and application-facing translations are not rewritten. Lower-level service diagnostics are audited separately.

The regression assertions for missing database configuration and mandatory removal confirmation verify the English diagnostics while preserving the original refusal behavior.

The lower-level Svelte and Composer route synchronization services and Svelte ownership registry now emit English diagnostics as well. Generated application content, translation dictionaries, registry keys and conflict refusal behavior remain unchanged.

Schema generation services also emit English technical diagnostics (ADR 0012), without changing the generated migrations or supported schema operations.

Removal planning, confirmation and authorization, migration removal planning and table ownership diagnostics are emitted in English (ADR 0012). Confirmation fingerprints, cascade checks, retained module protections and refusal to proceed with pending recovery remain unchanged.

SQL removal execution, table backup and recovery transaction diagnostics are also emitted in English (ADR 0012). SQL rollback, journal states, receipt verification and manual cleanup requirements are unchanged.

ModuleMaker validation and filesystem errors are emitted in English (ADR 0012). Generated templates, scope selection, Composer licence selection and rollback behavior are unchanged. Regression tests also verify diagnostics for invalid names and scopes and duplicate module creation.

The standalone module launcher and remaining Composer publication services emit English help and technical diagnostics. Existing commands, options and behavior are unchanged.

## Récupération des projections publiques Contents / Contents public projection recovery

FR : conserver les commandes documentaires natives et les confirmations existantes. `symsvel:documents:recovery:status content-projection [ID]` liste les tentatives (100 au maximum par page, y compris les projections prêtes) ou inspecte une tentative avec état, destinations enregistrées, clé publique exacte et preuve native. Observation seule, sans mutation métier ; l'inspection prend brièvement le verrou local, ne qualifie pas l'absence. `symsvel:documents:recover ACTION ID --writers-stopped --volume-confirmed --http-gate-confirmed` utilise le service ContentExposure réel du projet, la connexion commune, le volume qualifié et les verrous de maintenance existants. ACTION : recover-content-projection (adoption d'une création vérifiée encore autorisée), stage-abandoned-content-projection (journaliser l'abandon sans destination), resume-content-projection-withdrawal (supprimer puis acquitter), acknowledge-missing-content-projection (acquitter après vérification indépendante, exige --absence-confirmed). ID est l'identifiant exact de tentative, jamais celui de l'original. Ne pas utiliser la reprise générique pour ces projections. Aucune duplication des décisions natives, aucun worker de génération, aucun traitement automatique ni activation HTTP. Les modules absents/anciens sont refusés. CI : véritable worker et base Contents, contrôles opérateur, retrait, abandon, preuves et parité FR/EN avec fallback EN. Les CT avec le vrai compte écrivain et le gate Back restent requis. Ce raccordement est distinct de la coordination des mises à jour Composer/production et de l'activation runtime.

EN: retain native document commands and existing confirmations. `symsvel:documents:recovery:status content-projection [ID]` lists attempts (at most 100 per page, including ready projections) or inspects an attempt with state, recorded destinations, exact public key and native evidence. Observation only, no business mutation; inspection briefly takes the local lock and does not qualify absence. `symsvel:documents:recover ACTION ID --writers-stopped --volume-confirmed --http-gate-confirmed` uses the project's actual ContentExposure service, shared connection, qualified volume and existing maintenance locks. ACTION: recover-content-projection (adopt verified creation still authorized), stage-abandoned-content-projection (journal abandonment with no destination), resume-content-projection-withdrawal (delete then acknowledge), acknowledge-missing-content-projection (acknowledge after independent verification, requires --absence-confirmed). ID is the exact attempt ID, never the original ID. Do not use generic recovery for projections. No duplication of native decisions, generation worker, automatic cleanup or HTTP activation. Missing/older modules refuse. CI uses actual worker and Contents database, operator gates, withdrawal, abandonment, evidence, FR/EN parity and English fallback. User CT with the actual writer and Back gate remain required. This wiring is distinct from Composer/production update coordination and runtime activation.

## Qualification des projections pendant une mise à jour / Projection qualification during updates

FR : Tooling appelle la vérification native en lecture seule `symsvel:documents:projections:verify` après les migrations et la synchronisation Settings/Languages, avant la fin de la transaction Composer et avant l'effacement du journal de migrations de production. La vérification finale du noyau de production la répète avant libération du verrou HTTP. Elle exige le service de la version Contents livrée et ne crée/supprime aucun fichier ; une incohérence (y compris une tentative interrompue) refuse la livraison. Le code de vérification Contents est la seule autorité sur les destinations. Un changement incompatible de catalogue ou d'éligibilité nécessite le retrait explicite des publications concernées AVANT livraison, puis leur republication après succès. La restauration SQL ne doit jamais être utilisée comme compensation d'une mutation physique. Une livraison prod refusée conserve son état de maintenance/journal selon le mécanisme existant ; pas de rollback automatique. Les URL statiques déjà connues et caches CDN ne sont pas bloqués par le verrou HTTP : la barrière n'est pas une révocation physique. La quiescence de tous les écrivains pendant toute la transaction reste obligatoire. La vérification ne certifie pas la présence physique ou le SHA des octets. L'opération de première adoption doit installer Tooling avant l'activation runtime (un ancien lanceur Composer déjà chargé ne reçoit pas les nouveaux hooks en cours d'exécution). Les anciens Contents stables, dépourvus de journal, ne déclenchent pas ce contrôle. Aucun changement dans Back/Core ni activation des écrivains dans cette passe. Qualification réelle des commandes et parité FR/EN, CT de mise à jour/rollback et de livraison encore requis.

EN: Tooling invokes native read-only `symsvel:documents:projections:verify` after migrations and Settings/Languages synchronization, before the Composer transaction completes and before clearing the production migration journal. Final production kernel verification repeats it before releasing the HTTP gate. It requires the delivered Contents service and creates/deletes no files; inconsistent or interrupted attempts refuse delivery. Contents verification is the sole authority on destinations. Incompatible catalogue/eligibility changes require explicit withdrawal of affected publications BEFORE delivery, then explicit republication after success. SQL restore must never compensate for physical mutations. Refused production delivery retains maintenance/journal state under existing mechanisms; no automatic rollback. Previously known static URLs and CDN caches are not blocked by the HTTP gate: this is not physical revocation. Full-transaction writer quiescence remains mandatory. Verification does not certify physical presence or byte digests. First adoption must install Tooling before runtime activation (a previously loaded Composer runner does not gain new hooks mid-execution). Older stable Contents versions without a journal do not trigger this check. No Back/Core changes or writer activation in this increment. Real command qualification and FR/EN parity, update/rollback and delivery CT still required.
