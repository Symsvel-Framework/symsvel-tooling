<?php

return [
    'unsafe' => 'Verrou transactionnel ou chemin du workspace non sûr.',
    'unavailable' => 'Impossible d’ouvrir ou d’initialiser le verrou transactionnel du workspace.',
    'busy' => 'Une autre transaction SymSvel est en cours dans ce workspace.',
    'interrupted' => 'Une transaction interrompue nécessite une inspection et une récupération avant toute nouvelle tentative. Conservez le verrou et les checkpoints.',
    'release_failed' => 'Impossible d’effacer le marqueur transactionnel. Vérifiez le résultat de l’opération et effectuez la récupération avant de réessayer.',
    'not_held' => 'Le verrou transactionnel requis pour ce workspace n’est pas détenu.',
    'verification_required' => 'Indiquez l’identifiant exact de la transaction et confirmez explicitement l’arrêt de tous les processus d’écriture ainsi que la vérification manuelle du workspace et de la base.',
    'identity_mismatch' => 'La transaction interrompue ne correspond plus à l’identifiant indiqué.',
    'pending_recovery' => 'Un journal de maintenance ou de récupération de migration est encore présent. Résolvez-le avant d’acquitter cette transaction.',
    'invalid_marker' => 'Le marqueur transactionnel du workspace est invalide. Conservez-le pour le diagnostic manuel.',
    'recovery_status_usage' => 'Utilisation : php scripts/symsvel-composer-transaction.php recovery:status',
    'recovery_finalize_usage' => 'Utilisation : php scripts/symsvel-composer-transaction.php recovery:finalize --transaction=ID --writers-stopped --verified-workspace',
    'recovery_idle' => 'Aucun marqueur de transaction de développement interrompue.',
    'recovery_status' => 'Transaction de développement interrompue : %id%. Conservez les checkpoints et vérifiez le workspace et la base avant de l’acquitter.',
    'recovery_finalized' => 'Transaction interrompue acquittée après vérification par l’opérateur. Les checkpoints sont conservés ; aucune restauration automatique n’a été effectuée.',
];
