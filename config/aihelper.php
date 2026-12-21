<?php

return [
    // Where AIHelper lives. https only; http is accepted for this machine alone (local development).
    'url' => env('AIHELPER_URL', 'https://aihelper.anzob.com'),

    // The project's token (`aih_…`): it picks the project's prompt, model and limits.
    'token' => env('AIHELPER_TOKEN'),
];
