<?php

return [
    'unsafe' => 'Unsafe workspace transaction lock or path.',
    'unavailable' => 'Unable to open or initialize the workspace transaction lock.',
    'busy' => 'Another SymSvel transaction is running in this workspace.',
    'interrupted' => 'An interrupted workspace transaction requires inspection and recovery before retrying. Preserve the lock file and checkpoints.',
    'release_failed' => 'Unable to clear the workspace transaction marker. Check the operation result and recover before retrying.',
    'not_held' => 'The required workspace transaction lock is not held.',
    'verification_required' => 'Specify the exact transaction identifier and explicitly confirm that all writers have stopped and the workspace and database were manually verified.',
    'identity_mismatch' => 'The interrupted transaction no longer matches the specified identifier.',
    'pending_recovery' => 'A maintenance or migration recovery journal is still present. Resolve it before acknowledging this transaction.',
    'invalid_marker' => 'The workspace transaction marker is invalid. Preserve it for manual diagnosis.',
    'recovery_status_usage' => 'Usage: php scripts/symsvel-composer-transaction.php recovery:status',
    'recovery_finalize_usage' => 'Usage: php scripts/symsvel-composer-transaction.php recovery:finalize --transaction=ID --writers-stopped --verified-workspace',
    'recovery_idle' => 'No interrupted development transaction marker.',
    'recovery_status' => 'Interrupted development transaction: %id%. Preserve checkpoints and verify the workspace and database before acknowledging it.',
    'recovery_finalized' => 'Interrupted transaction acknowledged after operator verification. Checkpoints were retained; no automatic restoration was performed.',
];
