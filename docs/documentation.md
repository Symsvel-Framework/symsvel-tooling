# Documentation SymSvel : assemblage hors Setup

Le contenu documentaire est fourni par chaque composant et module sous
`docs/`. Pour les modules Composer, seules les sources explicitement
déclarées dans `module.json.documentation` (`dev`, `admin`, `user`)
sont intégrées. Les sources des hôtes Back, BO, App et Front présentes
dans le workspace contribuent au scope `dev`. Les documents rédigés
spécifiquement pour le projet sont stockés sous `admin-doc/docs/` et
`user-doc/docs/`. Ils sont assemblés respectivement dans les scopes
privés `admin` et `user` par la même commande.

## Publication locale

Depuis un projet initialisé, exécuter :

```bash
symsvel documentation:sync
```

La CLI délègue à Tooling, qui publie un index **privé** dans
`backend/var/symsvel/documentation.json`. La publication ne nécessite
aucune base, aucune dépendance Python, aucun MkDocs ni build de frontend.
L'index ne doit pas être placé dans `public/`, `static/` ou `build/`.
Les changements de sources sont récupérés lors du prochain lancement de
cette commande, après l'installation, la mise à jour ou le retrait d'un module.

Chaque page a un identifiant stable `scope:source:owner:chemin.md`,
un titre, un propriétaire et son texte Markdown. Les documents de
développement doivent rester réservés au développeur ; les guides admin
ne sont accessibles qu'avec une identité BO valide via le module natif
responsable de l'exposition HTTP. Les rendus Svelte doivent traiter le
Markdown comme du **texte** et ne pas injecter de HTML non filtré.

## Espaces documentaires et déploiement

Le bootstrap du workspace crée `dev-doc/`, `admin-doc/` et
`user-doc/` avec un répertoire `docs/` et un `.gitignore` chacun.
Une installation locale de Python 3 est requise pour `create-project` :
Tooling crée un environnement isolé `dev-doc/.venv/`, installe MkDocs
depuis `dev-doc/requirements.txt` puis construit `dev-doc/site/`.
L'initialisation ne crée aucun site public pour `admin-doc` et `user-doc`.
Le build local produit immédiatement un `site/index.html` consultable.
Pour la prévisualisation HTTP (et les mises à jour automatiques), lancer :

```bash
cd dev-doc
.venv/bin/python -m mkdocs serve --dev-addr 127.0.0.1:8001
```

Cette adresse locale ne doit jamais être ouverte sur le VPS.
MkDocs reçoit automatiquement les **sources développeur réelles** :
`backend/docs/`, les `docs/` des hôtes BO/App/Front, celles de Core et
Tooling installés par Composer, puis les `docs/dev` des modules installés
et déclarés dans `module.json`. La commande de création de projet effectue
un second build après l'installation et la synchronisation des modules natifs.
Le répertoire `dev-doc/docs/symsvel/` est généré et réservé par Tooling ;
il ne doit pas être édité ou versionné. Les personnalisations sont rédigées
dans `dev-doc/docs/` en dehors de ce répertoire, ou dans les sources des
composants et modules. Le dossier généré est ignoré par Git.

## Rafraîchissement automatique en local

Après un `symsvel require`, `symsvel update` ou `symsvel remove`
réussi, le lanceur transactionnel de Tooling actualise automatiquement
`dev-doc/docs/symsvel/` puis relance MkDocs. Les pages d'un module supprimé
disparaissent de la publication, les pages nouvelles et modifiées sont
récupérées à partir des sources Composer réellement installées.
La mise à jour globale du workspace effectue la même opération **après**
sa transaction, jamais pendant la fenêtre de rollback.

Ces opérations sont réservées aux espaces de développement locaux qui
possèdent un `dev-doc/mkdocs.yml` valide ; elles sont ignorées si
`APP_ENV=prod`, en absence de `dev-doc`, ou pendant le bootstrap initial
(`SYMSVEL_DEFER_BUILDS=1`). Le site `dev-doc` n'est jamais déployé.
Un échec MkDocs est affiché en avertissement et se corrige avec
`symsvel documentation:build-dev`, sans faire passer une opération Composer
déjà validée pour un échec ni provoquer un rollback fictif.

Une édition directe de fichiers Markdown hors d'une opération CLI ne déclenche
pas une transaction : `mkdocs serve` peut surveiller les fichiers locaux
en développement, ou `symsvel documentation:build-dev` reconstruit
explicitement le site.

Le build local MkDocs est **distinct** de `symsvel documentation:sync` :
cette dernière commande maintient l'index privé pour l'interface BO et ne
publie jamais de site statique. Aucun guide `admin` ou `user` n'est copié
vers le site développeur.

- `dev-doc/` appartient au **développement uniquement**. Il ne doit
  jamais être synchronisé vers le VPS de production, ni être inclus dans
  ses artefacts.
- `admin-doc/docs/` contient les guides rédigés pour les administrateurs ;
  seul le BO authentifié peut les exposer.
- `user-doc/docs/` contient les guides destinés aux utilisateurs ;
  leur publication est contrôlée par les droits applicatifs.
- L'index assemblé `backend/var/symsvel/documentation.json` reste un
  **artefact privé**. Ne jamais le placer dans un répertoire servi statiquement.
  Les fichiers documentaires n'ont pas de vhost ou route Nginx publique
  dédiée ; BO et App restent les interfaces de lecture.
- Le packaging de production est une **liste positive** : runtime PHP,
  builds Svelte prévalidés et documentation admin/user strictement
  nécessaire. Il exclut `dev-doc`, sources Svelte, outillage de développement
  et registres de maintenance locaux.

Les répertoires documentaires à la racine du workspace ne sont pas
automatiquement couverts par les dépôts Git distincts `backend/`,
`bo/`, `app/`, `front/` et `dev-doc/`. Le projet doit définir leur
stratégie de versionnement avant d'y stocker des contenus métier.

## Protection et limites

La commande refuse les sources symboliques, les identifiants de chemin
dangereux, les documents dépassant 512 Kio et un corpus dépassant 12 Mio.
Elle publie atomiquement le fichier JSON en maintenant son checksum.
Une modification locale de l'artefact est refusée. Les personnalisations
documentaires se font dans les sources du projet ou du module, jamais
dans le fichier compilé. Un second passage sans changement est idempotent.

Les docs sont en français par défaut. Toute traduction multilingue de
la documentation elle-même reste différée.

## Validation requise

CI Tooling, tests d'accès HTTP BO, contrôle des droits sur les scopes et
CT utilisateur. Le Setup Wizard n'exécute aucune étape documentaire supplémentaire :
les builds sont réalisés à la création de projet, avant son ouverture.

## Séparation des guides et des notes mainteneur

Les composants contribuent uniquement leurs Markdown sous docs/guides/<rubrique>/. Les rubriques ordonnées sont 01-getting-started, 02-development, 03-modules, 04-updating, 05-deployment, 06-reference. Les fichiers historiques hors de ce périmètre restent consultables sur GitHub, sans être assemblés. Les modules utilisent le scope dev de leur manifeste ; un sous-dossier guides, lorsqu'il existe, devient leur source exclusive, les anciens modules personnalisés conservant leur comportement. Admin et user restent inchangés et privés. Le Publisher fusionne les guides des composants par rubrique, conserve les guides des modules sous 03-modules/<slug> et génère les index. Les collisions sont bloquantes. Les pages personnelles et la configuration MkDocs personnalisée sont préservées. Les composants anciens dépourvus de guides ne contribuent plus leurs historiques ; publier la refonte de Back et des modules de façon coordonnée avec Tooling.

Les captures locales sont placées dans un sous-répertoire images des guides dev. Le Publisher copie PNG, JPEG et WebP valides (2 Mio par fichier, limite totale 12 Mio), sans liens symboliques ni SVG/HTML. Les liens Markdown relatifs restent valides, par exemple ![Setup](images/local-config.png). Les images ne sont pas injectées dans le JSON privé. Les sources hors guides ne sont pas copiées. Aucun document de maintenance ni historique de CT ne doit être ajouté à docs/guides.

L’accueil développeur généré affiche directement les rubriques et leurs guides : il est l’unique entrée de catalogue du menu natif. L’ancien index `docs/symsvel/index.md` reste généré pour préserver les liens existants et les configurations personnalisées, mais le menu natif et l’accueil ne le proposent plus en doublon. Un checksum identifie le contenu généré : toute personnalisation de l’accueil est conservée lors des reconstructions suivantes.

## Identité graphique de la documentation développeur

Le layout par défaut reprend les couleurs de la vitrine officielle : violet profond `#21192b`, surface `#282033`, vert anis `#c6ee20`, violet `#c275ff`. Les variantes claires utilisent un violet plus foncé pour les liens et les états actifs afin de préserver la lisibilité ; le vert anis n'est pas utilisé comme texte sur fond blanc. Le thème Material conserve sa navigation, ses sommaires et son fonctionnement hors ligne. Le sélecteur natif permet de choisir le mode clair ou sombre. Les polices sont locales/système (Inter et JetBrains Mono si installées).

Les trois assets natifs sont conservés sous `resources/documentation/theme/` dans Tooling, puis copiés dans `dev-doc/docs/symsvel/assets/theme/` au cours de la publication staging existante. Le symbole et la tête de Zeko sont des exports réduits des visuels validés, sans nouvelle mascotte. La CSS ne modifie ni les guides source ni le BO. La mascotte accompagne l'accueil et les encarts pédagogiques explicites `!!! zeko "Astuce de Zeko"` (extension admonition de Material) ; conserver les icônes et la signification natives des avertissements de sécurité, erreurs et dangers. Aucun script ou service distant ajouté. Le layout et l'accueil suivent les protections de checksum existantes, y compris la migration des anciens defaults Material ; les fichiers personnalisés restent intacts.

La CI Chromium vérifie le vrai rendu file://, la navigation accordéon, le sommaire, le changement de palette, les encarts, les blocs code et la navigation mobile. Le contrôle du bouton de copie utilise son attribut fonctionnel `data-clipboard-target` et vérifie le texte du bloc ciblé, indépendamment des classes CSS internes de Material. Un CT local et la vérification visuelle clair/sombre sur desktop et mobile restent nécessaires avant promotion. Le dépôt de publication officielle peut versionner explicitement le corpus généré public et ses assets ; les projets clients conservent leur gitignore natif. Aucun contenu admin/user ni historique mainteneur ne doit être publié.

## Qualification Windows du build développeur

Sur Windows natif, Tooling crée le venv avec `python` et utilise `.venv/Scripts/python.exe` et `.venv/Scripts/mkdocs.exe`. Sur macOS/Linux les chemins `bin/` et la commande `python3` restent inchangés. Le job `windows-documentation` construit le véritable site dans un chemin contenant des espaces, vérifie la réutilisation du cache de dépendances et teste la navigation Chromium hors ligne. Cette qualification ciblée ne vaut pas validation des transactions Composer, des builds Svelte ou des permissions HTTP Windows.

Tooling résout également les commandes Composer et npm sur Windows avec leurs interpréteurs natifs (PHP + composer.phar ou composer.exe, Node + npm-cli.js) dans les opérations d'installation, de synchronisation, de build et de mise à jour. Les arguments restent un tableau ; aucune interpolation dans cmd.exe. Les inventaires de fichiers natifs utilisent les séparateurs `/` également sous Windows. Le job Windows vérifie les vrais processus Composer/npm et les clés de chemins imbriquées. Les snapshots, le nettoyage et les rollback Windows restent à qualifier dans le chantier complet.

La qualification Windows couvre aussi la suppression native des arbres temporaires appartenant à Tooling (checkout Git, composant neuf, checkpoint), sans dépendre de `rm`. Les cibles redirigées sont refusées et les liens ne sont pas parcourus. Les chemins relatifs des snapshots et les vérifications du registre de nettoyage sont normalisés sans changer le format des manifestes. Une fixture Windows provoque des modifications de sources, l'ajout d'une arborescence, la suppression d'un fichier et la mutation d'un runtime déplacé, puis vérifie le rollback et le nettoyage. Elle ne constitue pas une qualification de restauration des ACL NTFS ni de l'ensemble des transactions Composer/SQL.

Les dépôts BO, App et Front étant publics, les clonages natifs de Tooling utilisent HTTPS plutôt que SSH : aucun compte GitHub ni clé SSH n'est requis pour lire ces sources. Les remotes Git du projet ne sont pas modifiés. La qualification Windows installe une interface de fixture depuis un dépôt Git local, exécute réellement npm ci et build, vérifie les empreintes et l'absence du Git upstream, puis teste un échec de clonage sans toucher au composant existant. Ce test ne remplace pas le CT des vraies interfaces.

Le crash-test Windows a révélé que les objets Git en lecture seule peuvent bloquer la suppression du checkout upstream. Le nettoyage retente la suppression après retrait ciblé de l'attribut lecture seule uniquement pour un fichier ordinaire du répertoire temporaire vérifié ; aucun droit NTFS supplémentaire n'est accordé. Les clones de composants évitent les hardlinks locaux pour ne pas modifier les attributs des objets de leur source.

### Correction CT Windows : hooks Composer et rollback des copies

Les hooks natifs PHP peuvent être extraits d'un checkout Git Windows en CRLF et d'une archive Composer en LF. Le publieur compare exclusivement ces deux représentations équivalentes et conserve la protection contre toute autre édition locale, y compris pour les empreintes Git historiques. Les snapshots sources évitent de remplacer les fichiers déjà identiques. Sous Windows, la restauration d'un runtime copié (notamment `vendor`) réconcilie les fichiers au lieu de supprimer tout l'arbre ; elle préserve les lanceurs inchangés et vérifie l'empreinte complète finale. Tout échec de restauration conserve le checkpoint et reste signalé ; aucune garantie de remplacement d'un fichier verrouillé modifié n'est ajoutée. La CI reproduit CRLF, refus d'une modification locale, restauration de vendor et préservation des lanceurs inchangés.

Le 26/11/2026, la [CI Tooling 45876065831](https://github.com/Symsvel-Framework/symsvel-tooling/actions/runs/45876065831) et le [CT initial Back 45876116082](https://github.com/Symsvel-Framework/symsvel-back/actions/runs/45876116082) ont validé le build MkDocs natif Windows, les tests de régression du hook CRLF et des snapshots, ainsi que la génération de documentation durant une vraie installation SQLite dev. Le CT indépendant et la qualification stable restent nécessaires.

### Nettoyage différé des transactions terminées (macOS)

Le registre `WorkspaceCleanupRegistry` conserve la validation des seules cibles de transactions terminées et utilise désormais `NativeTreeRemoval` sur tous les systèmes : suppression native `rm -rf --` avec arguments séparés sur macOS/Linux, implémentation PHP dédiée sur Windows. Cela supprime le parcours récursif PHP concurrent de la suppression d'entrées dans les gros arbres `node_modules`. Les métadonnées locales présentes dans un checkpoint terminé sont supprimées comme les autres fichiers ; les liens descendants ne sont pas suivis et les checkpoints non enregistrés restent intacts. Le registre vérifie la disparition de la cible avant de la retirer ; un échec reste inscrit et diagnostiqué, sans invalider une opération Composer déjà réussie. Relancer depuis le backend `php bin/console symsvel:cleanup` ; ne jamais effacer manuellement tout le registre ou le dossier transactions, qui peut contenir un rollback incomplet. La cause exacte du résidu observé sur macOS n'est pas établie sans inspection du checkpoint local.

## Installation and documentation diagnostics (ADR 0012)

Component installation, Setup state and local developer documentation services emit English technical errors and progress messages. Setup transitions, runtime paths, rollback checks, generated documentation content, navigation labels, existing project documentation and configuration are unchanged. The regression tests assert English diagnostics without relaxing filesystem or Setup guards.

Composer documentation assembly and publication diagnostics are also emitted in English (ADR 0012), including invalid paths, symlink refusal, size and encoding limits, local edits and publication failures. Audience selection, generated documentation, image processing, checksums and publication safeguards remain unchanged.

The developer documentation publisher integration test asserts the English invalid-image diagnostic including the relative image path, while retaining the existing check that previously generated guides are preserved.

The final technical-output audit also harmonizes the unreadable MkDocs configuration and symlinked setup-token path diagnostics. Generated French documentation and legacy layout defaults are intentionally unchanged.
