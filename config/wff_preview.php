<?php

return [
    // Explicit opt-in. The dedicated worker must run on Linux with a private job directory.
    'renderer' => env('WFF_PREVIEW_CLI', is_file('/opt/watchapps-wff/enabled')
        ? '/opt/watchapps-wff/1.1.6/wff-render-v1' : null),
    'version' => '1.1.6',
];
