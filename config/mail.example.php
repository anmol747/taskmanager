<?php
// SMTP settings for the Task Manager's email notifications.
// Copy this file to mail.php on the live server (mail.php is gitignored,
// same as config/db.php, so real credentials never go into Git) and fill
// in real values below.
define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_SECURE', 'tls'); // 'tls' or 'ssl'
define('MAIL_USERNAME', 'your-mailbox@example.com');
define('MAIL_PASSWORD', 'your-app-password');
define('MAIL_FROM_ADDRESS', 'your-mailbox@example.com');
define('MAIL_FROM_NAME', 'Oddtusk Task Manager');
