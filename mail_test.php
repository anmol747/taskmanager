<?php
// Admin-only diagnostic page: send a one-off test email through the exact
// same send_app_email() path that task assignment / notifications use, and
// show the full SMTP conversation on screen (not just in error_log) so a
// mail-delivery problem can be diagnosed without SSH access.
require_once __DIR__ . '/includes/auth.php';
require_role(['founder', 'hr']);

$result = null;   // true / false / null (not sent yet)
$debugLog = '';
$toEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test'])) {
    $toEmail = trim($_POST['to_email'] ?? '');

    if (!defined('MAIL_HOST')) {
        $debugLog = 'config/mail.php does not exist on this server (or has no MAIL_HOST defined). '
            . 'Copy config/mail.example.php to config/mail.php and fill in real SMTP values first.';
        $result = false;
    } elseif (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        $debugLog = 'That is not a valid email address.';
        $result = false;
    } else {
        // Capture PHPMailer's own step-by-step SMTP debug output (same detail
        // level as the SMTPDebug=2 CLI test) directly into $debugLog, instead
        // of just logging pass/fail to error_log.
        require_once __DIR__ . '/includes/phpmailer/class.phpmailer.php';
        require_once __DIR__ . '/includes/phpmailer/class.smtp.php';

        $mail = new PHPMailer();
        $mail->IsSMTP();
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = MAIL_SECURE;
        $mail->Host       = MAIL_HOST;
        $mail->Port       = MAIL_PORT;
        $mail->IsHTML(true);
        $mail->CharSet    = 'UTF-8';
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SetFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
        $mail->Subject    = 'Task Manager: test email';
        $mail->Body       = render_notification_email(
            'Test Email',
            'This is a test email sent from the Mail Test page to confirm SMTP delivery is working.',
            null
        );
        $mail->AddAddress($toEmail);
        $mail->SMTPOptions = [
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => false],
        ];
        $mail->SMTPDebug = 2;
        $mail->Debugoutput = function ($str, $level) use (&$debugLog) {
            $debugLog .= $str . "\n";
        };

        $result = $mail->Send();
        if (!$result) {
            $debugLog .= "\nErrorInfo: " . $mail->ErrorInfo;
        }
    }
}

$page_title = 'Mail Test';
$active = 'mail_test';
require __DIR__ . '/includes/layout_top.php';
?>

<div class="card">
  <h3 style="margin-top:0;">Send a test email</h3>
  <p style="color:var(--charcoal);margin-top:0;">
    Sends through the same SMTP settings (<code>config/mail.php</code>) and the same code path
    used for task-assignment and notification emails. Shows the full SMTP conversation below so
    a delivery failure can be diagnosed directly from here.
  </p>
  <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
    <div>
      <label style="display:block;font-size:13px;margin-bottom:4px;">Send test email to</label>
      <input type="email" name="to_email" value="<?= h($toEmail) ?>" required placeholder="you@example.com" style="min-width:260px;">
    </div>
    <input type="hidden" name="send_test" value="1">
    <button class="btn" type="submit">Send test</button>
  </form>
</div>

<?php if ($result !== null): ?>
<div class="card">
  <h3 style="margin-top:0;color:<?= $result ? '#3FA05C' : '#C9473F' ?>;">
    <?= $result ? '✓ Sent successfully' : '✗ Failed to send' ?>
  </h3>
  <?php if ($debugLog): ?>
    <p style="font-size:13px;color:var(--charcoal);margin-bottom:6px;">SMTP conversation / error detail:</p>
    <pre style="background:#1e1e1e;color:#d4d4d4;padding:16px;border-radius:8px;overflow-x:auto;font-size:12px;line-height:1.6;white-space:pre-wrap;"><?= h($debugLog) ?></pre>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
