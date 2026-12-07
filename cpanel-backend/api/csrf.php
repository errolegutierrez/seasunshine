<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(false);
sssi_require_method('GET');

$token = sssi_get_or_create_csrf_token();

sssi_json_response(200, [
    'ok' => true,
    'csrf_token' => $token,
]);
