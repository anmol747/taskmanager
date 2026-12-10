<?php
// Lightweight SMTP email sender for the Task Manager's email notifications.
// Wraps the vendored PHPMailer library (includes/phpmailer/) so the rest of
// the app only ever calls send_app_email() / render_notification_email() -
// this is the one place SMTP credentials and the PHPMailer API are touched.

require_once __DIR__ . '/phpmailer/class.phpmailer.php';
require_once __DIR__ . '/phpmailer/class.smtp.php';

$mailConfigFile = __DIR__ . '/../config/mail.php';
if (file_exists($mailConfigFile)) {
    require_once $mailConfigFile;
}

// Sends a branded HTML notification email. Never throws - any SMTP/config
// failure is logged (error_log) and swallowed, so a mail outage never breaks
// a task assignment, leave decision, etc. Returns true/false for callers
// that want to know whether it actually went out.
function send_app_email($toEmail, $toName, $subject, $bodyHtml, $cc = []) {
    if (!defined('MAIL_HOST') || !$toEmail || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    // The sending mailbox (MAIL_USERNAME) is a shared/support inbox used only
    // to authenticate and send - it must never itself receive these
    // notification emails, even if a user's registered address happened to
    // match it. Block it as a recipient entirely.
    if (defined('MAIL_USERNAME') && strcasecmp($toEmail, MAIL_USERNAME) === 0) {
        return false;
    }
    try {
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
        $mail->Subject    = $subject;
        $mail->Body       = $bodyHtml;
        $mail->AddAddress($toEmail, $toName ?: '');

        foreach ((array) $cc as $ccEmail) {
            $isDuplicateOfTo = strcasecmp($ccEmail, $toEmail) === 0;
            $isSendingMailbox = defined('MAIL_USERNAME') && strcasecmp($ccEmail, MAIL_USERNAME) === 0;
            if ($ccEmail && filter_var($ccEmail, FILTER_VALIDATE_EMAIL) && !$isDuplicateOfTo && !$isSendingMailbox) {
                $mail->AddCC($ccEmail);
            }
        }

        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => false,
            ],
        ];

        if (!$mail->Send()) {
            error_log('Task Manager mail send failed: ' . $mail->ErrorInfo);
            return false;
        }
        return true;
    } catch (\Throwable $e) {
        error_log('Task Manager mail send exception: ' . $e->getMessage());
        return false;
    }
}

// Wraps a plain notification message in the app's branded HTML email shell.
function render_notification_email($heading, $message, $actionUrl = null, $actionLabel = 'Open Task Manager') {
    $safeMessage = nl2br(htmlspecialchars($message));
    $button = '';
    if ($actionUrl) {
        $button = '<p style="margin:24px 0 0;"><a href="' . htmlspecialchars($actionUrl) . '" style="background:#7B1315;color:#fff;text-decoration:none;padding:10px 20px;border-radius:6px;display:inline-block;font-weight:bold;">' . htmlspecialchars($actionLabel) . '</a></p>';
    }
    return '
    <div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; overflow: hidden;">
        <div style="background-color: #7B1315; padding: 24px 32px;">
            <h2 style="color: #ffffff; margin: 0; font-size: 20px;">' . htmlspecialchars($heading) . '</h2>
            <p style="color: #f0c0c0; margin: 6px 0 0; font-size: 13px;">Oddtusk Task Manager</p>
        </div>
        <div style="padding: 32px;">
            <p style="color: #333; font-size: 15px; line-height: 1.7;">' . $safeMessage . '</p>
            ' . $button . '
        </div>
        <div style="background-color: #f9f9f9; padding: 16px 32px; text-align: center;">
            <p style="color: #999; font-size: 12px; margin: 0;">Oddtusk Private Limited &bull; Bhubaneswar, Odisha</p>
        </div>
    </div>';
}

// Branded email for a task assignment/reassignment, with the task's details
// laid out as labeled rows (To, Project, Title, Department, Priority,
// Deadline, Description) instead of a single sentence. $task is an assoc
// array with keys: actor_name (who assigned it), assignee_name (who it's
// assigned to), project_name, title, department_name, priority, deadline
// (pre-formatted string or null), description (sanitized HTML or null).
function render_task_assignment_email($task, $actionUrl = null) {
    $priorityLabels = ['urgent' => 'Urgent', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];
    $priority = $priorityLabels[$task['priority'] ?? ''] ?? ucfirst((string)($task['priority'] ?? '—'));
    $actorName = $task['actor_name'] ?? 'Someone';

    $row = function ($label, $valueHtml) {
        return '<tr>
            <td style="padding:6px 0;color:#999;font-size:13px;width:110px;vertical-align:top;white-space:nowrap;">' . htmlspecialchars($label) . '</td>
            <td style="padding:6px 0;color:#333;font-size:14px;line-height:1.6;">' . $valueHtml . '</td>
        </tr>';
    };

    $rows = $row('To', htmlspecialchars($task['assignee_name'] ?? '—'))
        . $row('Project', htmlspecialchars($task['project_name'] ?? '—'))
        . $row('Title', htmlspecialchars($task['title'] ?? '—'))
        . $row('Department', htmlspecialchars($task['department_name'] ?? '—'))
        . $row('Priority', htmlspecialchars($priority))
        . $row('Deadline', htmlspecialchars($task['deadline'] ?? 'No deadline set'))
        . $row('Description', $task['description'] !== null && trim($task['description']) !== '' ? $task['description'] : '<span style="color:#999;">—</span>');

    $button = '';
    if ($actionUrl) {
        $button = '<p style="margin:24px 0 0;"><a href="' . htmlspecialchars($actionUrl) . '" style="background:#7B1315;color:#fff;text-decoration:none;padding:10px 20px;border-radius:6px;display:inline-block;font-weight:bold;">Open Task Manager</a></p>';
    }

    return '
    <div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e0e0e0; border-radius: 8px; overflow: hidden;">
        <div style="background-color: #7B1315; padding: 24px 32px;">
            <h2 style="color: #ffffff; margin: 0; font-size: 20px;">' . htmlspecialchars($actorName) . ' has assigned you a task</h2>
        </div>
        <div style="padding: 32px;">
            <table style="width:100%;border-collapse:collapse;">' . $rows . '</table>
            ' . $button . '
        </div>
        <div style="background-color: #f9f9f9; padding: 16px 32px; text-align: center;">
            <p style="color: #999; font-size: 12px; margin: 0;">Oddtusk Private Limited &bull; Bhubaneswar, Odisha</p>
        </div>
    </div>';
}
