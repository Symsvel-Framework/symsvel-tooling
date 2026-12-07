<?php

return [
    'unsafe' => 'Verrou transactionnel ou chemin du workspace non sûr.',
    'unavailable' => 'Impossible d’ouvrir ou d’initialiser le verrou transactionnel du workspace.',
    'busy' => 'Une autre transaction SymSvel est en cours dans ce workspace.',
    'interrupted' => 'Une transaction interrompue nécessite une inspection et une récupération avant toute nouvelle tentative. Conservez le verrou et les checkpoints.',
    'release_failed' => 'Impossible d’effacer le marqueur transactionnel. Vérifiez le résultat de l’opération et effectuez la récupération avant de réessayer.',
    'not_held' => 'Le verrou transactionnel requis pour ce workspace n’est pas détenu.',
];
