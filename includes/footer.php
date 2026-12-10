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

    <div class="modal fade" id="appConfirmModal" tabindex="-1" aria-labelledby="appConfirmModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="appConfirmModalTitle">Confirm Action</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-0" id="appConfirmModalMessage"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" id="appConfirmModalCancel">Cancel</button>
                    <button type="button" class="btn btn-primary" id="appConfirmModalOk">Confirm</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= e(appUrl('assets/js/main.js')) ?>?v=2026ui2"></script>
</body>
</html>
