<?php

return [
    'unsafe' => 'Unsafe workspace transaction lock or path.',
    'unavailable' => 'Unable to open or initialize the workspace transaction lock.',
    'busy' => 'Another SymSvel transaction is running in this workspace.',
    'interrupted' => 'An interrupted workspace transaction requires inspection and recovery before retrying. Preserve the lock file and checkpoints.',
    'release_failed' => 'Unable to clear the workspace transaction marker. Check the operation result and recover before retrying.',
    'not_held' => 'The required workspace transaction lock is not held.',
];
