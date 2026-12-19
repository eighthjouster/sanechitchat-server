<?php
// Copy to config.php. Written for you by bin/install.php or setup.php.
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=sanechat_dev;charset=utf8mb4',
    'user' => 'root',
    'password' => 'root',
    'pin_cost' => 10,
    // Web pages allowed to call the API from a browser (CORS), as exact
    // origins. Empty: no CORS header at all, which is right for a real
    // community (the phone apps send no Origin). A web build of the app
    // served from another origin would be listed here, e.g. http://localhost:8099.
    'cors_origins' => [],
];
