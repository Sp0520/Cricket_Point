/**
 * CricketPoints Browser Match Alerts (Notification API + Service Worker)
 * Allows fans to toggle real-time wicket, six, milestone, and result notifications.
 */
(function () {
  const STORAGE_KEY = 'cp_match_alerts_enabled';
  let lastSeenBallId = null;

  function isSupported() {
    return 'Notification' in window;
  }

  function isEnabled() {
    return isSupported() && Notification.permission === 'granted' && localStorage.getItem(STORAGE_KEY) === '1';
  }

  async function toggleAlerts(btn) {
    if (!isSupported()) {
      alert('Your browser does not support desktop/mobile match alerts.');
      return false;
    }
    if (isEnabled()) {
      localStorage.setItem(STORAGE_KEY, '0');
      updateButton(btn);
      return false;
    }
    const perm = Notification.permission === 'granted'
      ? 'granted'
      : await Notification.requestPermission();
    if (perm === 'granted') {
      localStorage.setItem(STORAGE_KEY, '1');
      sendAlert('Match Alerts Enabled', 'You will be notified on wickets, sixes & key moments!', window.location.href);
    } else {
      alert('Notification permission was blocked by the browser.');
    }
    updateButton(btn);
    return isEnabled();
  }

  function updateButton(btn) {
    if (!btn) return;
    if (isEnabled()) {
      btn.innerHTML = '<i class="fas fa-bell me-1"></i>Alerts On';
      btn.classList.add('active');
    } else {
      btn.innerHTML = '<i class="fas fa-bell-slash me-1"></i>Alerts';
      btn.classList.remove('active');
    }
  }

  function sendAlert(title, body, url) {
    if (!isEnabled()) return;
    const opts = {
      body: body || '',
      icon: 'uploads/logo_512.png',
      badge: 'uploads/logo_512.png',
      tag: 'cp-live-alert',
      renotify: true,
      data: { url: url || window.location.href }
    };
    if (navigator.serviceWorker && navigator.serviceWorker.ready) {
      navigator.serviceWorker.ready.then(reg => {
        if (reg && reg.showNotification) {
          reg.showNotification(title, opts);
        } else {
          new Notification(title, opts);
        }
      }).catch(() => {
        try { new Notification(title, opts); } catch (e) {}
      });
    } else {
      try { new Notification(title, opts); } catch (e) {}
    }
  }

  function checkBallEvent(lastBall, scoreText, matchName) {
    if (!lastBall || !lastBall.id) return;
    if (lastSeenBallId === null) {
      lastSeenBallId = lastBall.id;
      return;
    }
    if (lastBall.id === lastSeenBallId) return;
    lastSeenBallId = lastBall.id;

    if (!isEnabled()) return;
    const titlePrefix = matchName ? matchName + ': ' : '';
    const batRuns = Number(lastBall.runs_off_bat ?? lastBall.runs ?? 0);
    if (Number(lastBall.is_wicket) === 1 || lastBall.is_wicket === true) {
      sendAlert(
        titlePrefix + 'WICKET!',
        `Score is now ${scoreText} (${String(lastBall.wicket_type || 'out').replace(/_/g, ' ')})`,
        window.location.href
      );
    } else if (batRuns === 6) {
      sendAlert(titlePrefix + 'MASSIVE SIX!', `Score moves to ${scoreText}`, window.location.href);
    } else if (batRuns === 4) {
      sendAlert(titlePrefix + 'FOUR!', `Boundary hit! Score: ${scoreText}`, window.location.href);
    }
  }

  window.cpMatchAlerts = { isEnabled, toggleAlerts, updateButton, sendAlert, checkBallEvent };

  document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('cpAlertsToggleBtn');
    if (btn) updateButton(btn);
  });
})();
