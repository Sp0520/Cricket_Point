/**
 * Offline Ball-Entry Queue for CricketPoints Live Scoring
 * Queues failed POST scoring requests in localStorage (with IndexedDB fallback ready)
 * and automatically replays them in order when connectivity returns.
 */
(function (global) {
  'use strict';

  const STORAGE_KEY = 'cp_offline_ball_queue_v1';
  let flushing = false;

  function loadQueue() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed : [];
    } catch (e) {
      return [];
    }
  }

  function saveQueue(queue) {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(queue));
    } catch (e) {
      console.warn('Unable to persist offline queue:', e);
    }
    dispatchStatus(queue.length);
  }

  function dispatchStatus(pendingCount) {
    try {
      window.dispatchEvent(new CustomEvent('cp-queue-change', {
        detail: { pending: pendingCount, online: navigator.onLine }
      }));
    } catch (e) {}
  }

  function formDataToObject(formData) {
    const obj = {};
    for (const [k, v] of formData.entries()) {
      obj[k] = String(v);
    }
    return obj;
  }

  function objectToFormData(obj) {
    const fd = new FormData();
    Object.keys(obj || {}).forEach((k) => fd.append(k, obj[k]));
    return fd;
  }

  function enqueue(url, formData) {
    const queue = loadQueue();
    queue.push({
      id: Date.now() + '-' + Math.random().toString(36).slice(2, 8),
      url,
      payload: formDataToObject(formData),
      createdAt: new Date().toISOString()
    });
    saveQueue(queue);
    return queue.length;
  }

  async function postWithQueue(url, formData, csrfToken) {
    const headers = {};
    if (csrfToken) {
      headers['X-CSRF-Token'] = csrfToken;
    }

    if (!navigator.onLine) {
      const count = enqueue(url, formData);
      return { success: true, queued: true, pending: count, message: `Saved offline (${count} pending sync)` };
    }

    try {
      const resp = await fetch(url, { method: 'POST', body: formData, headers });
      const data = await resp.json();
      if (data && data.success) {
        flush(csrfToken);
      }
      return data;
    } catch (err) {
      const count = enqueue(url, formData);
      return { success: true, queued: true, pending: count, message: `Network lost — queued offline (${count} pending)` };
    }
  }

  async function flush(csrfToken) {
    if (flushing || !navigator.onLine) return 0;
    const queue = loadQueue();
    if (!queue.length) {
      dispatchStatus(0);
      return 0;
    }

    flushing = true;
    const headers = {};
    if (csrfToken) {
      headers['X-CSRF-Token'] = csrfToken;
    }

    let synced = 0;
    const remaining = [];
    for (let i = 0; i < queue.length; i++) {
      const item = queue[i];
      try {
        const resp = await fetch(item.url, {
          method: 'POST',
          body: objectToFormData(item.payload),
          headers
        });
        const data = await resp.json();
        if (resp.ok && data && data.success) {
          synced++;
        } else {
          remaining.push(item);
        }
      } catch (err) {
        remaining.push(...queue.slice(i));
        break;
      }
    }

    saveQueue(remaining);
    flushing = false;
    if (synced > 0) {
      window.dispatchEvent(new CustomEvent('cp-queue-synced', { detail: { synced, remaining: remaining.length } }));
    }
    return synced;
  }

  window.addEventListener('online', () => {
    flush(global.CP_CSRF_TOKEN || '');
  });
  window.addEventListener('offline', () => {
    dispatchStatus(loadQueue().length);
  });

  global.CPOfflineQueue = {
    post: postWithQueue,
    flush,
    pendingCount: () => loadQueue().length,
    clear: () => saveQueue([])
  };
})(window);
