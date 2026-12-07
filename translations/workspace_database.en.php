<?php

return [
    'resolution_failed' => 'Unable to resolve the effective database environment. Check the private configuration; no transaction was started.',
    'checkpoint_mismatch' => 'The effective database configuration does not match an authorized checkpoint target. Transaction refused before mutation.',
    'environment_refused' => 'The database checkpoint is not qualified for this application environment. Transaction refused before mutation.',
    'unsupported_target' => 'Database connection options cannot be represented safely by the checkpoint client. Transaction refused before mutation.',
    'sqlite_pending' => 'SQLite transaction checkpoint qualification is incomplete. Transaction refused before mutation.',
    'doctrine_probe_failed' => 'Unable to qualify the project’s effective Doctrine connection. Transaction refused or cancelled; check the private configuration.',
    'client_routing_unsupported' => 'The native database client routing configuration cannot be qualified safely. Check the private client environment and options.',
    'identity_unavailable' => 'Unable to verify the SQL instance identity. Preserve any checkpoint and check the private connection configuration.',
    'identity_mismatch' => 'The SQL instance identity differs from the qualified checkpoint target. Operation refused; preserve any checkpoint.',
    'recovery_evidence_failed' => 'Unable to persist database recovery evidence. Preserve the transaction checkpoint for manual verification.',
    'recovery_archive_changed' => 'The database checkpoint is missing, unsafe or altered. Restoration refused; preserve the evidence.',
    'recovery_cleanup_pending' => 'Database recovery evidence is unresolved or invalid. Checkpoint cleanup refused.',
    'sqlite_integrity_failed' => 'Unable to verify SQLite database integrity. Preserve any transaction checkpoint for manual verification.',
    'sqlite_integrity_mismatch' => 'SQLite logical contents differ from the qualified checkpoint. Restoration cannot be certified; preserve the evidence.',
    'network_integrity_failed' => 'Unable to verify network database catalog, row counts or data fingerprints. Preserve any checkpoint for manual verification.',
    'network_integrity_mismatch' => 'Database catalog, row counts or data fingerprints differ from the qualified checkpoint. Restoration cannot be certified; preserve the evidence.',
];
