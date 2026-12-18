<?php

return [
    // FBR IRIS Online Verification System (the same API fairtaxint.com/pk/tools/verification uses).
    'verify_endpoint' => env('FBR_VERIFY_ENDPOINT', 'https://api.fbr.gov.pk/iris2ovs/v1/getdata'),

    // Where the bearer key comes from. fairtaxint.com keeps it current.
    'token_url' => env('FBR_TOKEN_URL', 'https://fairtaxint.com/api/fbr-token'),

    // Pause between FBR calls in bulk jobs, in milliseconds.
    'throttle_ms' => (int) env('FBR_THROTTLE_MS', 300),
];
