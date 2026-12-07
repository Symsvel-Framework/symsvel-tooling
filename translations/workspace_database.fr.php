<?php

return [
    'resolution_failed' => 'Impossible de résoudre la configuration effective de la base. Vérifiez la configuration privée ; aucune transaction n’a été démarrée.',
    'checkpoint_mismatch' => 'La configuration effective de la base ne correspond pas à une cible de sauvegarde autorisée. Transaction refusée avant mutation.',
    'environment_refused' => 'Le checkpoint de base n’est pas qualifié pour cet environnement applicatif. Transaction refusée avant mutation.',
    'unsupported_target' => 'Les options de connexion ne peuvent pas être reproduites de manière sûre par le client de sauvegarde. Transaction refusée avant mutation.',
    'sqlite_pending' => 'La qualification du checkpoint transactionnel SQLite est incomplète. Transaction refusée avant mutation.',
    'doctrine_probe_failed' => 'Impossible de qualifier la connexion Doctrine effective du projet. Transaction refusée ou annulée ; vérifiez la configuration privée.',
    'client_routing_unsupported' => 'La configuration de connexion du client BDD natif ne peut pas être qualifiée de manière sûre. Vérifiez son environnement et ses options privés.',
    'identity_unavailable' => 'Impossible de vérifier l’identité de l’instance SQL. Conservez tout checkpoint et vérifiez la configuration privée de connexion.',
    'identity_mismatch' => 'L’identité de l’instance SQL diffère de la cible qualifiée du checkpoint. Opération refusée ; conservez tout checkpoint.',
    'recovery_evidence_failed' => 'Impossible de conserver les preuves de récupération BDD. Conservez le checkpoint transactionnel pour vérification manuelle.',
    'recovery_archive_changed' => 'Le checkpoint BDD est absent, dangereux ou altéré. Restauration refusée ; conservez les preuves.',
    'recovery_cleanup_pending' => 'Les preuves de récupération BDD sont non résolues ou invalides. Nettoyage du checkpoint refusé.',
    'sqlite_integrity_failed' => 'Impossible de vérifier l’intégrité de la base SQLite. Conservez tout checkpoint transactionnel pour vérification manuelle.',
    'sqlite_integrity_mismatch' => 'Le contenu logique SQLite diffère du checkpoint qualifié. La restauration ne peut pas être certifiée ; conservez les preuves.',
    'network_integrity_failed' => 'Impossible de vérifier le catalogue, les nombres de lignes ou les empreintes de données de la base réseau. Conservez tout checkpoint pour vérification manuelle.',
    'network_integrity_mismatch' => 'Le catalogue, les nombres de lignes ou les empreintes de données diffèrent du checkpoint qualifié. La restauration ne peut pas être certifiée ; conservez les preuves.',
];
