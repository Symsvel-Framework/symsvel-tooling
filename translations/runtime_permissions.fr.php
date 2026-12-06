<?php

return [
    'runtime_permissions.cli_required' => 'La préparation initiale des permissions runtime doit être lancée depuis le terminal de déploiement.',
    'runtime_permissions.host_acl_required' => 'Configurez les ACL runtime des comptes distincts avec le système d’hébergement avant l’installation.',
    'runtime_permissions.invalid_account' => 'Utilisez des comptes de déploiement et PHP HTTP existants et non privilégiés.',
    'runtime_permissions.nonempty' => 'La préparation automatique initiale des ACL exige des racines cache et log vides. Conservez les journaux existants et qualifiez ou préparez les ACL avec le système d’hébergement.',
    'runtime_permissions.unsafe_path' => 'Répertoire runtime non sûr ; les liens symboliques et chemins qui ne sont pas des répertoires sont refusés.',
    'runtime_permissions.create_failed' => 'Impossible de créer le répertoire de cache ou de journaux.',
    'runtime_permissions.acl_failed' => 'Impossible de préparer les ACL runtime. Vérifiez le propriétaire et la disponibilité native de setfacl.',
    'runtime_permissions.probe_failed' => 'Le compte PHP courant ne peut pas créer et publier des fichiers dans le cache ou les journaux.',
    'runtime_permissions.cleanup_failed' => 'Impossible de supprimer les fichiers de vérification des permissions runtime.',
    'runtime_permissions.failed' => 'Échec de préparation ou de vérification des permissions runtime.',
];
