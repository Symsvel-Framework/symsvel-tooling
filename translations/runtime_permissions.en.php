<?php

return [
    'runtime_permissions.cli_required' => 'Initial runtime permission preparation must run from the deployment terminal.',
    'runtime_permissions.host_acl_required' => 'Configure the split-account runtime ACLs using the hosting system before installation.',
    'runtime_permissions.invalid_account' => 'Use an existing, non-root deployment and PHP HTTP account.',
    'runtime_permissions.nonempty' => 'Automatic initial ACL preparation requires empty cache and log roots. Preserve existing logs and qualify or provision the existing ACLs using the hosting system.',
    'runtime_permissions.unsafe_path' => 'Unsafe runtime directory; symbolic links and non-directory paths are refused.',
    'runtime_permissions.create_failed' => 'Unable to create the cache or log directory.',
    'runtime_permissions.acl_failed' => 'Unable to prepare the runtime ACLs. Verify ownership and native setfacl support.',
    'runtime_permissions.probe_failed' => 'The current PHP account cannot create and publish files in the cache or log directory.',
    'runtime_permissions.cleanup_failed' => 'Unable to remove the runtime permission verification files.',
    'runtime_permissions.failed' => 'Runtime permission preparation or verification failed.',
    'runtime_permissions.choose_intro' => 'Choose the actual PHP account for this project. Detected workers are suggestions only; confirm the account configured for your virtual host.',
    'runtime_permissions.choice_deployment' => '%number% — %account% (UID %uid%, deployment account)',
    'runtime_permissions.choice_fpm' => '%number% — %account% (UID %uid%, detected PHP-FPM worker)',
    'runtime_permissions.choice_manual' => 'm — Enter another account',
    'runtime_permissions.choose_prompt' => 'Select the PHP account (number or m; no default): ',
    'runtime_permissions.manual_prompt' => 'PHP account name: ',
    'runtime_permissions.selection_cancelled' => 'No valid PHP account was selected. Installation stopped before cache compilation; run Composer again to choose explicitly.',
    'runtime_permissions.selected' => 'PHP account confirmed: %account%. Runtime permission roots prepared.',
];
