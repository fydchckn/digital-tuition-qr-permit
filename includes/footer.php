    </main>

<?php if (empty($hideFooter)): ?>
    <footer class="app-footer">
        <div class="container app-footer-inner">
            <div class="app-footer-brand">
                <span class="app-brand-mark app-brand-mark-sm" aria-hidden="true">
                    <i class="bi bi-mortarboard-fill"></i>
                </span>
                <div>
                    <div class="app-footer-title"><?= e(APP_SHORT_NAME) ?></div>
                    <div class="app-footer-sub">Digital tuition payments, receipts, and QR-verified exam permits.</div>
                </div>
            </div>
            <div class="app-footer-meta">
                &copy; <span id="current-year">2026</span> Capstone Project Team.
                <span class="app-footer-dot" aria-hidden="true">&middot;</span>
                All rights reserved.
            </div>
        </div>
    </footer>
<?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= e(appUrl('assets/js/main.js')) ?>?v=2026ui1"></script>
</body>
</html>
