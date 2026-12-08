<?php
// VAPID keys for Web Push (browser notifications).
// Copy this file to push.php on the live server (push.php is gitignored,
// same as db.php/mail.php) and fill in real values. Generate a keypair with:
//   php -r "require 'vendor/autoload.php'; print_r(Minishlink\WebPush\VAPID::createVapidKeys());"
// (after `composer require minishlink/web-push`).
define('VAPID_PUBLIC_KEY', 'your-public-key');
define('VAPID_PRIVATE_KEY', 'your-private-key');
define('VAPID_SUBJECT', 'mailto:notifications@oddtusk.com');
