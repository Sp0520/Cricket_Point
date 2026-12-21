<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
$cpCurrentPage = basename((string)($_SERVER['PHP_SELF'] ?? 'index.php'));
?>
    </main>

    <!-- PWA Install Prompt Toast -->
    <div id="cpInstallBanner" class="position-fixed d-none" style="bottom:74px;left:50%;transform:translateX(-50%);z-index:1040;max-width:340px;width:92%;">
      <div class="cp-card p-2 px-3 d-flex align-items-center justify-content-between gap-2 border border-success shadow-lg">
        <div class="small">
          <strong class="text-success">Install App</strong>
          <div class="cp-muted" style="font-size:11px;">Add CricketPoints to home screen</div>
        </div>
        <div class="d-flex gap-1">
          <button id="cpInstallBtn" type="button" class="btn btn-sm btn-cp py-1 px-2">Install</button>
          <button id="cpInstallDismiss" type="button" class="btn btn-sm btn-outline-secondary py-1 px-2">&times;</button>
        </div>
      </div>
    </div>

    <!-- Native-feel Mobile Bottom Navigation Bar -->
    <nav class="d-lg-none fixed-bottom border-top border-secondary" style="background:rgba(11,17,20,0.96);backdrop-filter:blur(12px);z-index:1030;">
      <div class="d-flex justify-content-around text-center py-2">
        <a href="<?= h(url_for('match_scoreboard.php')) ?>" class="text-decoration-none small <?= $cpCurrentPage === 'match_scoreboard.php' ? 'text-success fw-bold' : 'text-secondary' ?>">
          <i class="fas fa-vr-cardboard d-block fs-6"></i><span style="font-size:10px;">Live 3D</span>
        </a>
        <a href="<?= h(url_for('matches.php')) ?>" class="text-decoration-none small <?= $cpCurrentPage === 'matches.php' ? 'text-success fw-bold' : 'text-secondary' ?>">
          <i class="fas fa-calendar d-block fs-6"></i><span style="font-size:10px;">Matches</span>
        </a>
        <a href="<?= h(url_for('points_table.php')) ?>" class="text-decoration-none small <?= $cpCurrentPage === 'points_table.php' ? 'text-success fw-bold' : 'text-secondary' ?>">
          <i class="fas fa-table d-block fs-6"></i><span style="font-size:10px;">Points</span>
        </a>
        <a href="<?= h(url_for('leaderboard.php')) ?>" class="text-decoration-none small <?= $cpCurrentPage === 'leaderboard.php' ? 'text-success fw-bold' : 'text-secondary' ?>">
          <i class="fas fa-crown d-block fs-6"></i><span style="font-size:10px;">Caps</span>
        </a>
        <a href="<?= h(url_for('tournament.php')) ?>" class="text-decoration-none small <?= $cpCurrentPage === 'tournament.php' ? 'text-success fw-bold' : 'text-secondary' ?>">
          <i class="fas fa-trophy d-block fs-6"></i><span style="font-size:10px;">Hub</span>
        </a>
      </div>
    </nav>
    <div class="d-lg-none" style="height:64px;"></div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= h(url_for('app.js')) ?>"></script>
    <script>
      (function () {
        let deferredPrompt = null;
        const banner = document.getElementById('cpInstallBanner');
        const btn = document.getElementById('cpInstallBtn');
        const dismiss = document.getElementById('cpInstallDismiss');
        window.addEventListener('beforeinstallprompt', (e) => {
          e.preventDefault();
          deferredPrompt = e;
          if (banner && !sessionStorage.getItem('cp_install_dismissed')) {
            banner.classList.remove('d-none');
          }
        });
        if (btn) {
          btn.addEventListener('click', async () => {
            if (!deferredPrompt) return;
            deferredPrompt.prompt();
            await deferredPrompt.userChoice;
            deferredPrompt = null;
            banner.classList.add('d-none');
          });
        }
        if (dismiss) {
          dismiss.addEventListener('click', () => {
            sessionStorage.setItem('cp_install_dismissed', '1');
            banner.classList.add('d-none');
          });
        }
      })();
    </script>
  </body>
</html>
