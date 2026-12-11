        </main>
    </div>
</div>

<!-- Shared confirmation dialog for destructive or sensitive actions -->
<div class="modal fade no-print" id="lamsConfirmModal" tabindex="-1" aria-labelledby="lamsConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border">
            <div class="modal-header border-bottom">
                <h2 class="modal-title h6 mb-0" id="lamsConfirmTitle">Confirm action</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small text-secondary" id="lamsConfirmMessage"></div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-danger" id="lamsConfirmSubmit">Confirm</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/app.js"></script>
<?php if (!empty($loadCharts)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script src="assets/js/charts.js"></script>
<?php endif; ?>
<?php if (!empty($loadQrGenerator)): ?>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script src="assets/js/qr-card.js"></script>
<?php endif; ?>
<?php if (!empty($loadScanner)): ?>
<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script src="assets/js/scanner.js"></script>
<?php endif; ?>
</body>
</html>
