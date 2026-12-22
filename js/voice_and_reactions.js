/**
 * Modular Voice Commentary (Web Speech API) + Live Viewer Reactions & Poll Widget
 */
(function (global) {
  'use strict';

  const REACTION_MAP = {
    four: { label: 'FOUR!', bg: '#1d4ed8', color: '#eff6ff' },
    six: { label: 'SIX!', bg: '#15803d', color: '#f0fdf4' },
    wicket: { label: 'WICKET!', bg: '#dc2626', color: '#fef2f2' },
    fire: { label: 'FIRE!', bg: '#d97706', color: '#111827' },
    clap: { label: 'CLAP!', bg: '#334155', color: '#f8fafc' }
  };

  let voiceEnabled = false;
  let lastReactionId = 0;

  function toggleVoice(btn) {
    voiceEnabled = !voiceEnabled;
    if (btn) {
      btn.classList.toggle('btn-success', voiceEnabled);
      btn.classList.toggle('btn-outline-secondary', !voiceEnabled);
      btn.innerHTML = voiceEnabled
        ? '<i class="fas fa-microphone"></i>'
        : '<i class="fas fa-microphone-slash"></i>';
    }
    if (voiceEnabled) {
      speak('Live voice commentary enabled.');
    }
  }

  function speak(text) {
    if (!voiceEnabled || !('speechSynthesis' in window) || !text) return;
    try {
      window.speechSynthesis.cancel();
      const utter = new SpeechSynthesisUtterance(text);
      utter.rate = 1.05;
      utter.pitch = 1.0;
      utter.lang = 'en-IN';
      window.speechSynthesis.speak(utter);
    } catch (e) {}
  }

  function floatEmoji(type) {
    const meta = REACTION_MAP[type] || REACTION_MAP.fire;
    const el = document.createElement('div');
    el.textContent = meta.label;
    el.style.cssText = [
      'position:fixed',
      'bottom:84px',
      'right:' + (24 + Math.random() * 140) + 'px',
      'padding:6px 14px',
      'border-radius:999px',
      'background:' + meta.bg,
      'color:' + meta.color,
      'font-family:Outfit,system-ui,sans-serif',
      'font-size:15px',
      'font-weight:800',
      'letter-spacing:0.06em',
      'box-shadow:0 8px 24px rgba(0,0,0,0.45)',
      'z-index:9999',
      'pointer-events:none',
      'transition:transform 1.6s ease-out, opacity 1.6s ease-out',
      'transform:translateY(0) scale(1)',
      'opacity:1'
    ].join(';');
    document.body.appendChild(el);
    requestAnimationFrame(() => {
      el.style.transform = 'translateY(-190px) scale(1.4)';
      el.style.opacity = '0';
    });
    setTimeout(() => el.remove(), 1700);
  }

  function sendReaction(matchId, type) {
    floatEmoji(type);
    const fd = new FormData();
    fd.append('action', 'react');
    fd.append('match_id', String(matchId));
    fd.append('reaction', type);
    fetch('api/reactions.php', { method: 'POST', body: fd }).catch(() => {});
  }

  function votePoll(matchId, choice) {
    const fd = new FormData();
    fd.append('action', 'vote');
    fd.append('match_id', String(matchId));
    fd.append('choice', choice);
    fetch('api/reactions.php', { method: 'POST', body: fd })
      .then((r) => r.json())
      .then(renderPoll)
      .catch(() => {});
  }

  function renderPoll(data) {
    if (!data || !data.poll) return;
    const a = Number(data.poll.team_a || 0);
    const b = Number(data.poll.team_b || 0);
    const total = Math.max(1, a + b);
    const pctA = Math.round((a / total) * 100);
    const pctB = 100 - pctA;
    const barA = document.getElementById('cpPollBarA');
    const barB = document.getElementById('cpPollBarB');
    const lblA = document.getElementById('cpPollPctA');
    const lblB = document.getElementById('cpPollPctB');
    if (barA) barA.style.width = (a + b === 0 ? 50 : pctA) + '%';
    if (barB) barB.style.width = (a + b === 0 ? 50 : pctB) + '%';
    if (lblA) lblA.textContent = a + b === 0 ? '50%' : `${pctA}% (${a})`;
    if (lblB) lblB.textContent = a + b === 0 ? '50%' : `${pctB}% (${b})`;
  }

  function pollReactions(matchId) {
    if (!matchId || matchId <= 0) return;
    fetch(`api/reactions.php?match_id=${matchId}&since_id=${lastReactionId}`)
      .then((r) => r.json())
      .then((data) => {
        if (!data || !data.ok) return;
        const firstLoad = lastReactionId === 0;
        lastReactionId = Number(data.latest_id || lastReactionId);
        if (!firstLoad && Array.isArray(data.reactions)) {
          data.reactions.slice(-5).forEach((item) => floatEmoji(item.reaction));
        }
        renderPoll(data);
      })
      .catch(() => {});
  }

  global.CPFanBar = {
    toggleVoice,
    speak,
    react: sendReaction,
    vote: votePoll,
    startPolling: function (matchId) {
      pollReactions(matchId);
      setInterval(() => pollReactions(matchId), 4000);
    }
  };
})(window);
