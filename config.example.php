<?php
// Copy to config.php. Written for you by bin/install.php or setup.php.
return [
    'dsn' => 'mysql:host=127.0.0.1;dbname=sanechat_dev;charset=utf8mb4',
    'user' => 'root',
    'password' => 'root',
    'pin_cost' => 10,
    // Put before every table name. Empty unless this database is shared with
    // another application or community.
    'table_prefix' => '',
    // Web pages allowed to call the API from a browser (CORS), as exact
    // origins. Empty: no CORS header at all, which is right for a real
    // community (the phone apps send no Origin). A web build of the app
    // served from another origin would be listed here, e.g. http://localhost:8099.
    'cors_origins' => [],
    // How the moderator signs in. 'either' (the default): a PIN or a
    // password, their choice in the app. 'password': a password only.
    'moderator_sign_in' => 'either',
    // null, or a function taking the typed password and returning true when
    // it is right, for a host that keeps the moderator's password itself.
    // When set, the moderator's sign-in asks it and ignores the stored one,
    // and the password cannot be changed in the app. Never asked about a
    // member's PIN. Wrong passwords count toward the usual locks.
    'moderator_password_check' => null,
    // false: the moderator cannot hand moderation over to someone else.
    'moderator_handover' => true,
];
