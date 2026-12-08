<?php
// Browser push notifications (Web Push). Wraps minishlink/web-push so the
// rest of the app only ever calls send_push_notification() - this is the
// one place VAPID keys and the WebPush library API are touched.
//
// Needs `composer require minishlink/web-push` run once on the server
// (vendor/ is not in Git) and config/push.php with real VAPID keys. Until
// both exist, send_push_notification() just no-ops - it never breaks the
// page that triggered it.

$pushVendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($pushVendorAutoload)) {
    require_once $pushVendorAutoload;
}

$pushConfigFile = __DIR__ . '/../config/push.php';
if (file_exists($pushConfigFile)) {
    require_once $pushConfigFile;
}

// Sends a push notification to every browser/device the given user has
// subscribed on. Best-effort: any failure is logged and swallowed. Prunes
// subscriptions the push service reports as gone (uninstalled/expired).
function send_push_notification($userId, $message, $url = '/dashboard.php') {
    global $pdo;

    if (!class_exists('Minishlink\\WebPush\\WebPush') || !defined('VAPID_PUBLIC_KEY')) {
        return;
    }

    ensure_push_subscriptions_table();
    $stmt = $pdo->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
    $stmt->execute([$userId]);
    $subs = $stmt->fetchAll();
    if (!$subs) {
        return;
    }

    try {
        $webPush = new \Minishlink\WebPush\WebPush([
            'VAPID' => [
                'subject'    => VAPID_SUBJECT,
                'publicKey'  => VAPID_PUBLIC_KEY,
                'privateKey' => VAPID_PRIVATE_KEY,
            ],
        ]);

        $payload = json_encode([
            'title' => 'Oddtusk Task Manager',
            'body'  => $message,
            'url'   => $url,
        ]);

        $byId = [];
        foreach ($subs as $row) {
            $byId[$row['endpoint']] = $row['id'];
            $webPush->queueNotification(
                \Minishlink\WebPush\Subscription::create([
                    'endpoint' => $row['endpoint'],
                    'keys'     => ['p256dh' => $row['p256dh'], 'auth' => $row['auth']],
                ]),
                $payload
            );
        }

        foreach ($webPush->flush() as $report) {
            if (!$report->isSuccess()) {
                $endpoint = $report->getRequest()->getUri()->__toString();
                // 404/410 = the browser/service says this subscription is gone
                // for good (uninstalled, expired) - stop trying it.
                if (in_array($report->getResponse() ? $report->getResponse()->getStatusCode() : 0, [404, 410], true)) {
                    $del = $pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint = ?');
                    $del->execute([$endpoint]);
                } else {
                    error_log('Push send failed for ' . $endpoint . ': ' . $report->getReason());
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('Push send exception: ' . $e->getMessage());
    }
}
