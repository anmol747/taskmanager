// Service worker for Task Manager browser push notifications. Lives at the
// site root so its scope covers the whole app. It does nothing but listen
// for push events and show the OS-level notification - no offline caching.

self.addEventListener('push', function (event) {
  var data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch (e) {
    data = { title: 'Oddtusk Task Manager', body: event.data ? event.data.text() : '' };
  }

  var title = data.title || 'Oddtusk Task Manager';
  var options = {
    body: data.body || '',
    icon: '/assets/images/logo.png',
    data: { url: data.url || '/dashboard.php' },
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '/dashboard.php';

  event.waitUntil(
    clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        if ('focus' in client) {
          client.navigate(url);
          return client.focus();
        }
      }
      if (clients.openWindow) {
        return clients.openWindow(url);
      }
    })
  );
});
