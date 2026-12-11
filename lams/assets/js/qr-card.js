/**
 * QR code renderer, PNG exporter, and print handler for student library passes.
 * Encodes only the opaque server-assigned qr_token (never personal data).
 */
(function () {
    'use strict';

    const container = document.getElementById('studentQrContainer');
    if (!container) return;

    const token = container.getAttribute('data-qr-token') || '';
    const studentNumber = container.getAttribute('data-student-number') || 'student';
    const studentName = container.getAttribute('data-student-name') || '';

    if (!token) return;

    if (typeof window.QRCode !== 'function') {
        const msg = document.createElement('div');
        msg.className = 'small text-muted px-2';
        msg.textContent = 'Connect to the internet (or host qrcode.min.js locally) to render the QR image. Token: ' + token;
        container.appendChild(msg);
    } else {
        container.innerHTML = '';
        new window.QRCode(container, {
            text: token,
            width: 184,
            height: 184,
            colorDark: '#0f172a',
            colorLight: '#ffffff',
            correctLevel: window.QRCode.CorrectLevel.M
        });
    }

    const downloadBtn = document.getElementById('downloadQrBtn');
    if (downloadBtn) {
        downloadBtn.addEventListener('click', function () {
            const qrCanvas = container.querySelector('canvas');
            const qrImg = container.querySelector('img');
            const source = qrCanvas || qrImg;
            if (!source) return;

            const out = document.createElement('canvas');
            out.width = 420;
            out.height = 490;
            const ctx = out.getContext('2d');
            if (!ctx) return;

            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, out.width, out.height);

            ctx.strokeStyle = '#cbd5e1';
            ctx.lineWidth = 2;
            ctx.strokeRect(10, 10, out.width - 20, out.height - 20);

            ctx.fillStyle = '#0f172a';
            ctx.font = '600 18px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('Library Access Pass', out.width / 2, 46);

            ctx.drawImage(source, 70, 68, 280, 280);

            ctx.fillStyle = '#0f172a';
            ctx.font = '600 16px sans-serif';
            ctx.fillText(studentName.slice(0, 34), out.width / 2, 392);

            ctx.fillStyle = '#475569';
            ctx.font = '500 15px monospace';
            ctx.fillText(studentNumber, out.width / 2, 420);

            ctx.fillStyle = '#64748b';
            ctx.font = '400 11px monospace';
            ctx.fillText(token, out.width / 2, 450);

            const link = document.createElement('a');
            const safeNum = studentNumber.replace(/[^A-Za-z0-9_-]+/g, '_');
            link.download = 'library_pass_' + safeNum + '.png';
            link.href = out.toDataURL('image/png');
            document.body.appendChild(link);
            link.click();
            link.remove();
        });
    }

    const printBtn = document.getElementById('printPassBtn');
    if (printBtn) {
        printBtn.addEventListener('click', function () {
            window.print();
        });
    }
})();
