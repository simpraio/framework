<?php

declare(strict_types=1);

use extensions\security\Csp;

return [
    'extensions' => [
        'security' => [
            'enabled' => true,
            'headers' => [
                // Locks down everything to same-origin by default. Styles are loaded from
                // static assets only; do not add inline style attributes or <style> blocks.
                'Content-Security-Policy' => "default-src 'self'; "
                    . "script-src 'self' 'nonce-" . Csp::NONCE_PLACEHOLDER . "'; "
                    . "style-src 'self'; "
                    . "img-src 'self' data:; "
                    . "font-src 'self'; "
                    . "connect-src 'self'; "
                    . "frame-ancestors 'none'; "
                    . "base-uri 'self'; "
                    . "form-action 'self'; "
                    . "object-src 'none'",

                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'strict-origin-when-cross-origin',

                // Sent only on requests PHP sees as HTTPS (see docs/22-Extensions-Security.md). Add 'preload'
                // only after committing to HTTPS-only and submitting to https://hstspreload.org/.
                'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains',

                'Permissions-Policy' => 'accelerometer=(), '
                    . 'autoplay=(), '
                    . 'camera=(), '
                    . 'fullscreen=(self), '
                    . 'geolocation=(), '
                    . 'gyroscope=(), '
                    . 'magnetometer=(), '
                    . 'microphone=(), '
                    . 'midi=(), '
                    . 'payment=(), '
                    . 'usb=()',

                'Cross-Origin-Opener-Policy' => 'same-origin',
                'Cross-Origin-Resource-Policy' => 'same-origin',
            ],
        ],
    ],
];
