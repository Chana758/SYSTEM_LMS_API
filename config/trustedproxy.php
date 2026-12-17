<?php

// Proxies allowed to tell us the visitor's real IP.
// Empty on a local computer; set on Render (see render.yaml).
return [
    'proxies' => env('TRUSTED_PROXIES'),
];