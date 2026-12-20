# Intégration continue

Depuis le 22/11/2026, la CI active `.github/workflows/ci.yml` est exécutée sur **GitHub-hosted Ubuntu 24.04**, avec PHP 8.4 installé par `shivammathur/setup-php@v2`, Composer et les tests existants. Les `push` vers `dev` et `main`, ainsi que les PR vers `dev` et `main`, déclenchent la CI. `ci.yml.stub` reste une archive inactive.

Les runners du mainteneur ne servent plus ces dépôts publics : ils restent réservés à `symsvel-packages` et `symsvel-recipes` (privés). CI et crash-tests restent des validations distinctes.

## Fixtures Git de tests

Les tests d'intégration de mise à jour native utilisent des dépôts Git temporaires avec une branche `dev`, conformément au canal de provenance `ProjectChannel::DEV` : le clone de `ComponentNativeSource` sélectionne explicitement `dev`. Les fixtures ne doivent pas créer uniquement `main`, faute de quoi les tests échouent avant d'atteindre leurs assertions métier. Les tests d'installation de composants déclarent explicitement le canal de leur backend temporaire avant d'exécuter le cycle de vie.

Dans les tests de cycle de vie, le fichier `.symsvel/project.json` est une donnée initiale de fixture. Les scénarios de refus vérifient qu'il reste intact et qu'aucun autre fichier n'apparaît dans `.symsvel`, plutôt que d'exiger l'absence du répertoire. Les dépôts locaux utilisés pour installer les composants sont initialisés sur `dev`.

## Couverture Doctrine et bases d'intégration

Les dépendances `doctrine/dbal` et `doctrine/orm` servent aux tests du compilateur Schema. La CI exécute PHPUnit avec `--display-skipped`.

Le workflow GitHub-hosted démarre des services **jetables et isolés par exécution** : PostgreSQL 17, MySQL 8.4 et MariaDB 11.8. Les bases de test se nomment `symsvel_rollback_ci` et utilisent un mot de passe fixe réservé à la CI (`symsvel_ci_only`), jamais une base projet. PostgreSQL écoute en local sur 5432, MySQL sur 3306 et MariaDB sur 3307. Les clients SQL sont installés dans le job, dont `pg_dump` 17. `mysqldump` désactive les statistiques de colonnes non disponibles dans MariaDB via un fichier de configuration temporaire.

Les tests de sauvegarde/restauration, destructifs par nature, n'utilisent que ces bases jetables et sont exécutés par le workflow. Les exécutions de branches différentes disposent chacune de leurs propres services, sans verrou global sur les runners du mainteneur. Les crash-tests locaux restent obligatoires avant une release.

## Releases sur GitHub-hosted (22/11/2026)

`.github/workflows/release.yml` publie les tags `vX.Y.Z` via GitHub-hosted Ubuntu 24.04 (PHP 8.4 / Composer installés dans le workflow). Les contrôles existants, la vérification du tag et la création de la GitHub Release restent inchangés. Une publication réelle doit encore être vérifiée.

## Contrôles des tests de refus I18n (19/11/2026)

Les tests de rejet du catalogue de sources de traduction et du
publisher vérifient désormais explicitement qu'une exception attendue
a bien été levée pour **chaque** entrée invalide. Auparavant, leurs
blocs `try/catch` pouvaient aboutir sans assertion enregistrée par
PHPUnit 13, entraînant trois tests `risky` malgré un comportement de
production correct. Le contrat I18n n'est pas modifié. Les validations
restent : CI verte, exécution PHPUnit sans ces risques, puis CT XT.

## Audit des dépendances

Après résolution et installation Composer, `composer audit --locked` doit réussir sans exception dans la CI et dans la validation des releases qui installent les dépendances. PHPUnit doit être au minimum en 13.4.4. Un audit vert ne remplace ni les tests ni le CT.

## Notices PHPUnit

La configuration PHPUnit commune affiche le détail des notices (`displayDetailsOnPhpunitNotices`) et rend leur présence bloquante (`failOnPhpunitNotice`). Ce contrôle s'applique aussi aux exécutions locales et à `composer qa`, sans masquer ni exclure de notice. La suite doit être propre avant validation du CT et publication.

Les doubles de test qui fournissent uniquement une valeur de retour utilisent `createStub()` ; les mocks sont réservés aux tests qui vérifient explicitement les interactions (`expects()`). Le scénario de résolution PHP CLI sans exécutable utilise ainsi un stub, sans modifier ses assertions ni le résolveur.

Le job `windows-documentation` est vert sur [le run 45876065831](https://github.com/Symsvel-Framework/symsvel-tooling/actions/runs/45876065831) : Composer/npm, clonage Git, snapshots et rollback, hooks CRLF, build MkDocs et navigation Chromium. Le CT initial Back Windows/SQLite est également vert sur dev ; la qualification indépendante et stable reste ouverte.

Le job `macos-cleanup` exécute le test du registre sur macOS natif : arbre dense de dépendances, `.DS_Store`, liens descendants, préservation des checkpoints non enregistrés, refus des racines symboliques et nouvelle tentative après échec. Les mêmes assertions sont conservées dans la QA Linux ; le scénario Windows reste couvert par sa fixture transactionnelle.

## CI and dependency maintenance (2026-11-29)

Pushes to `dev` and `main`, pull requests targeting either branch (opened, synchronize, reopened), and manual dispatch run the existing QA. Feature-branch pushes no longer duplicate PR checks; superseded executions of the same ref are cancelled. A dev-to-main promotion may intentionally validate both the dev commit and the PR merge ref. Release, deployment and runner responsibilities are unchanged.

Dependabot targets `dev` for weekly grouped version updates. Major upgrades require an explicit compatibility review; SymSvel's own package versions are maintained by the coordinated release process, not Dependabot. No automatic merge. The config becomes active on the default branch; confirm group acceptance and first run after promotion. Security updates use the default branch and are not constrained by the version-update PR limit. Coordinate bot PRs with the one-open-PR-per-repository rule; never close a security update merely to satisfy that rule. CI and local CT remain distinct gates.

FR : la QA du lundi utilise le workflow et le code du même événement GitHub, donc `main` pour la planification. Le mélange du workflow stable avec des fixtures dev a provoqué l’échec du 14 décembre (run 49400030606 : le job stable transmettait deux chemins à une fixture dev qui en attendait trois). Chaque événement qualifie désormais son propre checkout ; les audits de dépendances Composer fraîches et les tests SQLite/PostgreSQL/MySQL/MariaDB restent inchangés. Pour qualifier dev hors des pushes et PR, lancer manuellement CI sur dev. Les autres jobs (OS et documentation) restent disponibles sur push, PR et déclenchement manuel. Ce n’est pas un CT applicatif complet.

EN: Monday QA uses the workflow and source from the same GitHub event, hence `main` for schedules. Mixing the stable workflow with dev fixtures broke the December 14 run (49400030606: the stable job supplied two paths to a dev fixture expecting three). Each event now qualifies its own checkout; fresh Composer audits and SQLite/PostgreSQL/MySQL/MariaDB fixtures are unchanged. To qualify dev outside pushes and PRs, manually dispatch CI on dev. Other platform and documentation jobs remain available on pushes, PRs and manual dispatch. This is not a full application CT.

## Native dictionary qualification and English diagnostics (2026-11-29)

The native dictionary parity job reuses the existing JSON-compatible TypeScript source collector. It clones official dev hosts and native modules read-only, checks the expected 18 dictionary owners, requires nonblank EN and FR values for every native key and verifies named placeholders. The check runs on Tooling QA (including the weekly schedule); it is not executed during project require/update, so partial third-party or project translations remain valid. The normal collector and customization behavior are unchanged. The module inventory synchronization command emits English technical diagnostics, preserving all output counts and exit codes.

## Maintenance technique native / Native technical maintenance (ADR 0013)

FR : `TechnicalMaintenanceState` gère uniquement la publication atomique du marqueur privé workspace/.symsvel/maintenance.json (schema 1, revision SHA exacte) après Setup terminé. La reprise du même SHA est idempotente ; une autre révision, un marqueur invalide ou un journal de récupération empêche la réouverture. Le verrou de transition maintenance-state.lock est conservé sur disque. La méthode interne complete exige une vérification positive et l'absence de journal avant et après ; un échec conserve le marqueur. Ce lot ne draine pas les requêtes HTTP ni les workers, ne lance aucune migration et n'expose aucune commande publique de désactivation. Le writer n'est pas encore raccordé à la CD. Le verrouillage des transitions est testé sur les environnements CI disponibles ; la concurrence SAPI et la coordination avec Back restent à qualifier. Les Settings fonctionnels ne sont jamais modifiés.

EN: TechnicalMaintenanceState only atomically publishes the private workspace/.symsvel/maintenance.json marker (schema 1, exact revision SHA) after completed Setup. Same-SHA recovery is idempotent; another revision, invalid marker or recovery journal prevents reopening. The transition lock file is retained. The internal complete method requires positive delivery verification and no recovery journal before or after it; failure retains the marker. This lot does not drain requests/workers, execute migrations or expose a public release command. It is not wired to CD yet. Transition locking is covered by available CI; SAPI concurrency and Back coordination still need qualification. Functional Settings are never changed.

FR : les tests du writer sont aussi exécutés explicitement sous Windows et macOS, dont le refus d'une transition concurrente depuis un second processus CLI. Les chemins temporaires sont comparés sous forme canonique (séparateurs natifs Windows). Cela ne valide pas le drainage HTTP multithread.

EN: writer tests also run explicitly on Windows and macOS, including refusal of a competing transition from a separate CLI process. Temporary paths are compared canonically (native Windows separators). This does not qualify multithreaded HTTP draining.

### Drainage natif / Native request draining

FR : le lot suivant remplace la méthode interne complete par deliver, qui publie le marqueur puis tient le verrou de transition et le verrou exclusif maintenance-requests.lock durant tout le callback de livraison/vérification. Le fichier permanent doit avoir été créé par le Back installé, jamais par ce writer. Délai borné (120 s par défaut), absence de verrou, exception, échec de vérification ou journal non résolu : aucune réouverture. Seul le journal de migrations de production peut être traité pendant une reprise par le moteur existant ; tout journal doit être absent à la fin. Les tests vérifient la concurrence entre processus, le timeout, la reprise et la non-admission durant la livraison. Le verrou exclusif est ouvert en lecture seule pour éviter d'imposer un droit d'écriture sur un fichier déjà créé ; la compatibilité des systèmes de fichiers et des SAPI doit être qualifiée. Pas de raccordement CD, ni de preuve de drainage des workers dans ce lot.

EN: this lot replaces the internal complete method with deliver, which publishes the marker and holds the transition and exclusive maintenance-requests.lock locks throughout the delivery/verification callback. The permanent file must already exist from the installed Back; this writer never creates it. Bounded timeout (120 s default), missing lock, exception, failed verification or unresolved journal keep maintenance active. Only the production migration journal may be handled by the existing engine during recovery; all journals must be absent at completion. Tests cover interprocess concurrency, timeout, retry and refusal during delivery. The exclusive lock is opened read-only to avoid requiring write access to an existing lock file; filesystem and HTTP SAPI compatibility still need qualification. CD and worker draining are not qualified in this lot.

## Sonde de livraison interne / Internal delivery readiness

FR : `symsvel:production:verify --env=prod --no-interaction --revision=<SHA>` vérifie en CLI le marqueur exact, SELECT 1 sur la connexion Doctrine et une requête interne GET /api/health au kernel prod. Elle exige le contrat Core/Settings (HTTP 200, no-store, état fonctionnel cohérent avec les en-têtes) et accepte un mode fonctionnel actif. Aucun endpoint public supplémentaire, aucune modification du booléen ni retrait de marqueur. L'orchestrateur doit l'exécuter dans un processus PHP neuf sous le verrou exclusif après migrations et cache. Tests CommandTester et SQLite avec kernel simulé ; qualification du kernel réel, HTTP SAPI, workers et raccordement CD restent requis. Un succès ne prouve pas la disponibilité de Nginx/Apache/IIS ni des services externes.

EN: `symsvel:production:verify --env=prod --no-interaction --revision=<SHA>` verifies the exact marker, SELECT 1 through Doctrine and an internal GET /api/health request to the production kernel. It requires the Core/Settings contract (HTTP 200, no-store, consistent functional state and headers) and accepts active functional maintenance. No public endpoint, boolean write or marker removal. The orchestrator must run it in a fresh PHP process under its exclusive lock after migrations and cache. CommandTester and SQLite with a mocked kernel; real kernel, HTTP SAPI, workers and CD integration remain to be qualified. Success does not establish Nginx/Apache/IIS or external service readiness.

## Adaptateur de livraison Git natif / Native Git delivery adapter

FR : `bin/symsvel-production-deliver.php` est un point d'entrée interne CLI de Tooling. Il charge uniquement les classes PHP de coordination avant de remplacer vendor, sans l'autoload Composer. Il entoure la commande locale de mutation du transport existant avec le marqueur et le verrou exclusif, vérifie le SHA Git effectivement livré, puis exécute la commande fixe `symsvel:production:verify` dans un PHP neuf ; une sortie non nulle ou une révision différente conserve la maintenance. Le transport reste responsable de son verrou de livraison externe, de ses préflights, du drainage des workers, de la preuve HTTP 503 du Back installé avant mutation, des opérations et de la reprise sûre après interruption, notamment en cas de processus orphelin. Pas de nouveau moteur SQL. Le compte unique n'exige ni sudo ni Bash ; un compte runtime distinct peut utiliser le préfixe sudo existant, facultatif. Le lanceur refuse une installation dépourvue du verrou HTTP initialisé ; cela ne suffit pas à prouver la qualification SAPI. Les tests utilisent Git et des processus PHP réels, avec une commande de vérification simulée. La CD et la qualification avec le kernel réel restent à raccorder. Cet adaptateur n'est pas une procédure FTP ni un point d'accès Web.

EN: `bin/symsvel-production-deliver.php` is an internal Tooling CLI adapter. It loads only coordination classes before vendor replacement, without Composer autoload. It wraps the existing transport's trusted local mutation command with the marker and exclusive request lock, checks the actual delivered Git SHA, then runs the fixed `symsvel:production:verify` command in a fresh PHP process. A failure or mismatched revision retains maintenance. The transport still owns its outer deployment lock, preflight, worker draining, real installed HTTP 503 gate verification before mutation, operations and safe interrupted/orphan process recovery. No new SQL engine. A single account requires neither sudo nor Bash; a separate runtime account can use the existing optional sudo prefix. The adapter rejects installations without an initialized HTTP lock; that alone does not establish SAPI qualification. Tests use real Git and PHP subprocesses with a simulated readiness command. CD wiring and real kernel qualification remain pending. This is neither an FTP procedure nor a Web endpoint.
