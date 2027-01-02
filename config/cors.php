<?php

declare(strict_types=1);

// Only what differs from the framework's own file, which Laravel merges under
// this one. The dashboard is served from another address than the API, and a
// browser hides this header from it unless it is named here: the files it saves
// take their Arabic names from it (API doc §8.12).
return [
    'exposed_headers' => ['Content-Disposition'],
];
