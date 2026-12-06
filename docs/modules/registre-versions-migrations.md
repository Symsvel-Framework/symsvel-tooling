# Registre des versions de migrations des modules natifs

Ce registre est un aide-mémoire maintenu avec les migrations des modules SymSvel. **Les fichiers `Migration/VersionYYYYMMDDHHMMSS.php` des dépôts modules sont la source de vérité** : vérifier leurs noms avant toute attribution, car ce document peut être en retard.

## Inventaire global, source unique (17/11/2026)

L'inventaire exhaustif versionné est désormais **[`migration-versions.json`](migration-versions.json)**, avec une entrée `version/repository/path` par migration source de Back ou des modules natifs. Au 17/11/2026, il recense **24 migrations**, en vérifiant les chemins Git sur `dev` ; il ne contient aucun doublon.

Ce document conserve les décisions et les historiques, mais **ne duplique plus la table de versions**. L'ancien relevé partiel du 16/11 ne doit plus être utilisé pour attribuer un numéro. Les sources `Migration/Version*.php` restent la vérité technique et doivent être comparées au JSON lors d'une création ou d'une revue.

La nouvelle migration `Version20261117000003` appartient à `symsvel-module-languages/Migration/Version20261117000003.php` et crée `symsvel_translations` par Schema DBAL sans modifier les migrations du catalogue de langues.

## Règle d'attribution

1. Examiner les migrations `Migration/Version*.php` **de tous les modules concernés**, pas seulement du module modifié.
2. Choisir une version libre, unique à l'échelle de l'installation, en tenant compte de l'ordre des dépendances et des opérations intra-module.
3. Mettre à jour `migration-versions.json` **dans le même chantier** que la nouvelle migration, ainsi que la documentation du module. Ce document décrit les règles, sans doublonner la liste.
4. Vérifier l'absence de doublons avant compilation ; le compilateur refuse déjà une collision de versions Doctrine. Ne jamais renommer une migration déjà livrée/appliquée sans procédure de migration explicite.

Ce registre ne réserve pas automatiquement les numéros et ne remplace pas le contrôle du compilateur. Les versions des modules tiers ou futurs ne sont pas couvertes par cette liste ; elles doivent être vérifiées à l'installation.


## Surcharges de libellés ACLs (16/11/2026)

La nouvelle migration de `symsvel-module-acls` est **additive** et crée
`symsvel_acl_labels`, avec clé primaire composite (`resource`, `action`).
Elle ne modifie pas la migration initiale des règles d'autorisation. Les
versions des autres modules restent à vérifier à partir de leurs sources,
particulièrement sur les projets XT ayant des migrations déjà enregistrées.
Les validations requises sont CI puis compilation/exécution et CT sur les
SGBD du projet.


## Versions Languages vérifiées (16/11/2026)

Les deux migrations du module **natif** Languages ont été ajoutées
après vérification des chemins de migrations `Version*.php` sur les
branches `dev` des modules Admins, Roles, ACLs, Users, Settings, Auth,
Mails et Languages. Les versions `20261116192000` et `20261116192100`
ne chevauchent aucune de ces sources. La première utilise
`Doctrine\DBAL\Schema\Schema`, la seconde contient exclusivement
les insertions DML du référentiel natif, exécutées **après** la
création de la table. L'exécution multibase via le compilateur
SymSvel reste à confirmer au crash-test XT.


## Blocage de désinstallation des modules natifs (16/11/2026)

La transaction Composer refuse **avant toute prise de snapshot ou appel
Composer** la suppression d'un paquet déclaré obligatoire par
`backend/config/symsvel-native-modules.json`. Cette protection comprend
`symsvel-framework/module-languages` et les autres modules natifs
obligatoires, ainsi que les modules natifs de composants effectivement
installés (ex. Users si App est présent). Elle ne maintient aucune
liste dupliquée dans le Tooling : le manifeste Back est source de vérité.
Les tests vérifient un refus sans déclencher Composer ni créer de
checkpoint. Les projets de test isolés dépourvus de manifeste conservent
leur fonctionnement historique. Le CT final vérifiera le refus depuis
la CLI sur un projet réellement installé.

Les diagnostics techniques du catalogue et du registre de migrations sont en anglais (ADR 0012). Les versions réservées, le format du registre et les contrôles de collision ne changent pas.

## Inventaire de qualification du 30/11/2026 / Qualification inventory

FR : le JSON recense désormais 45 versions (28 anciennes entrées conservées, 17 nouvelles réservations), sans doublon. Comparaison des chemins Git de Back et des modules natifs, y compris les branches isolées Auth `4470541`, Settings `dae55b1`, TwoFactor `21a53b0`, Users `1e680f6`, GDPR `da9cc76`, Tracking `341ab18`, Google Login `ad3b0ee` et Facebook Login `d0bc58b`. Brevo et Mails n'ont aucune migration source dans les références examinées. Une réservation ne signifie pas que la migration est publiée ou intégrée ; aucune source de migration n'est modifiée. Le registre reste un inventaire documentaire et le contrôle de collision du compilateur reste obligatoire. Recontrôler les chemins des branches en cours avant toute nouvelle attribution.

EN: the JSON now inventories 45 versions (28 existing entries retained and 17 new reservations), without duplicates. Git source paths were checked in Back and the native modules, including the isolated qualification revisions listed above. Brevo and Mails contain no source migrations at the reviewed revisions. A reservation does not imply integration or publication; no migration source is changed. The catalog remains documentary and the compiler collision check remains mandatory. Recheck active branch paths before allocating any new version.

## Complément Facebook Login / Facebook Login additions (30/11/2026)

FR : 48 versions réservées, dont sept Facebook. Les trois nouvelles versions (`Version20261130090004`, `Version20261130090005`, `Version20261130100002`) proviennent du commit Facebook `6bdb618`, CI 46430512352 verte (6/6). Vérification des chemins des branches natives dev et des références isolées OAuth/Settings/Users/TwoFactor/GDPR/Tracking, Brevo main ; aucune collision ni nouvelle source non répertoriée. Les trois ajouts couvrent les reçus, les barrières de révocation et la garde de retrait. Aucun fichier de migration n'est modifié et aucune publication n'est effectuée.

EN: 48 reserved versions including seven Facebook migrations. Three additions from the qualified Facebook commit above cover receipts, revocation fences and the removal guard. Native branch and isolated qualification source paths checked; no collisions or unexpected unlisted sources. No migration source changes or publication.
