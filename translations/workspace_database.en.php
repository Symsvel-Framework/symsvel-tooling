<?php

return [
    'resolution_failed' => 'Unable to resolve the effective database environment. Check the private configuration; no transaction was started.',
    'checkpoint_mismatch' => 'The effective database configuration does not match an authorized checkpoint target. Transaction refused before mutation.',
    'environment_refused' => 'The database checkpoint is not qualified for this application environment. Transaction refused before mutation.',
];
