/**
 * Library Entry/Exit Scanning Terminal controller.
 * Supports webcam QR scanning (html5-qrcode), USB handheld scanners,
 * manual student number input, live occupancy sync, and quick desk exits.
 */
(function () {
    'use strict';

    const root = document.getElementById('scannerTerminalApp');
    if (!root) return;

    const csrfToken = root.getAttribute('data-csrf') || '';
    const form = document.getElementById('manualScanForm');
    const input = document.getElementById('scanIdentifierInput');
    const submitBtn = document.getElementById('scanSubmitBtn');
    const modeButtons = document.querySelectorAll('[data-scan-mode]');
    const soundBtn = document.getElementById('toggleSoundBtn');
    const stage = document.getElementById('decisionStage');

    const cameraSelect = document.getElementById('cameraSelect');
    const startCameraBtn = document.getElementById('startCameraBtn');
    const stopCameraBtn = document.getElementById('stopCameraBtn');
    const cameraStatus = document.getElementById('cameraStatusText');
    const cameraPlaceholder = document.getElementById('cameraPlaceholder');

    const occInsideEl = document.getElementById('occStudentsInside');
    const occAvailEl = document.getElementById('occAvailableSpaces');
    const occCapEl = document.getElementById('occCapacity');
    const occPctEl = document.getElementById('occPercentage');
    const occLabelEl = document.getElementById('occLevelLabel');
    const occMeterEl = document.getElementById('occMeterFill');
    const occHoursEl = document.getElementById('occHoursSummary');

    const recentBody = document.getElementById('recentScansBody');
    const insideBody = document.getElementById('insideStudentsBody');
    const insideFilter = document.getElementById('insideFilterInput');
    const insideCountBadge = document.getElementById('insideCountText');

    let currentMode = 'AUTO';
    let soundEnabled = true;
    let isSubmitting = false;
    let html5Qr = null;
    let cameraRunning = false;
    let lastCameraText = '';
    let lastCameraAt = 0;
    let cachedInside = [];

    function playTone(severity) {
        if (!soundEnabled) return;
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        try {
            const ctx = new AudioCtx();
            const seq = severity === 'success'
                ? [{ f: 784, d: 0.09, t: 0 }, { f: 1046, d: 0.14, t: 0.1 }]
                : severity === 'warning'
                    ? [{ f: 440, d: 0.14, t: 0 }, { f: 392, d: 0.16, t: 0.16 }]
                    : [{ f: 240, d: 0.18, t: 0 }, { f: 190, d: 0.24, t: 0.2 }];

            seq.forEach(function (note) {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = severity === 'success' ? 'sine' : 'triangle';
                osc.frequency.value = note.f;
                gain.gain.value = 0.08;
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + note.t);
                osc.stop(ctx.currentTime + note.t + note.d);
            });
        } catch (err) {
            // Audio context blocked before gesture; ignore silently.
        }
    }

    function clearEl(el) {
        while (el && el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function formatTimeOnly(dtStr) {
        if (!dtStr) return '—';
        const parts = String(dtStr).split(' ');
        return parts.length > 1 ? parts[1] : dtStr;
    }

    function formatMinutes(mins) {
        const n = Math.max(0, parseInt(mins, 10) || 0);
        if (n < 60) return n + 'm';
        const h = Math.floor(n / 60);
        const r = n % 60;
        return r > 0 ? h + 'h ' + r + 'm' : h + 'h';
    }

    function updateOccupancy(occ) {
        if (!occ) return;
        if (occInsideEl) occInsideEl.textContent = String(occ.students_inside);
        if (occAvailEl) occAvailEl.textContent = String(occ.available_spaces);
        if (occCapEl) occCapEl.textContent = String(occ.capacity);
        if (occPctEl) occPctEl.textContent = occ.percentage + '%';
        if (occLabelEl) {
            occLabelEl.textContent = occ.level_label || 'Normal';
            occLabelEl.className = occ.level === 'danger'
                ? 'status-text-danger small'
                : occ.level === 'warning'
                    ? 'status-text-warning small'
                    : 'status-text-info small';
        }
        if (occMeterEl) {
            const pct = Math.max(0, Math.min(100, Number(occ.percentage) || 0));
            occMeterEl.style.width = pct + '%';
            occMeterEl.className = 'lams-meter-fill' + (occ.level === 'danger' ? ' level-danger' : occ.level === 'warning' ? ' level-warning' : '');
        }
        if (occHoursEl && occ.operating) {
            occHoursEl.textContent = occ.operating.summary || '';
        }
    }

    function renderDecision(data) {
        if (!stage) return;
        const severity = ['success', 'danger', 'warning', 'info'].indexOf(data.severity) !== -1
            ? data.severity
            : 'info';

        stage.className = 'lams-decision-stage state-' + severity;
        clearEl(stage);

        const iconName = severity === 'success'
            ? 'bi-check-circle-fill'
            : severity === 'danger'
                ? 'bi-x-octagon-fill'
                : severity === 'warning'
                    ? 'bi-exclamation-triangle-fill'
                    : 'bi-qr-code-scan';

        const headerRow = document.createElement('div');
        headerRow.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-3';

        const label = document.createElement('div');
        label.className = 'lams-decision-label';
        const icon = document.createElement('i');
        icon.className = 'bi ' + iconName;
        icon.setAttribute('aria-hidden', 'true');
        const headline = document.createElement('span');
        headline.textContent = data.headline || 'Status update';
        label.appendChild(icon);
        label.appendChild(headline);

        const stamp = document.createElement('span');
        stamp.className = 'font-mono small text-secondary tabular-nums';
        stamp.textContent = formatTimeOnly(data.timestamp);

        headerRow.appendChild(label);
        headerRow.appendChild(stamp);
        stage.appendChild(headerRow);

        const student = data.student;
        if (student) {
            const profile = document.createElement('div');
            profile.className = 'd-flex align-items-center gap-3 pt-2 border-top border-subtle';

            if (student.photo_path && /^(uploads\/students\/[A-Za-z0-9_.-]+)$/.test(student.photo_path)) {
                const img = document.createElement('img');
                img.src = student.photo_path;
                img.alt = student.full_name || 'Student photo';
                img.className = 'lams-avatar lams-avatar-lg';
                profile.appendChild(img);
            } else {
                const initials = document.createElement('div');
                initials.className = 'lams-avatar lams-avatar-lg';
                initials.textContent = student.initials || 'ST';
                profile.appendChild(initials);
            }

            const meta = document.createElement('div');
            meta.className = 'min-w-0';

            const nameEl = document.createElement('div');
            nameEl.className = 'font-display fw-bold fs-5 text-dark';
            nameEl.textContent = student.full_name || '';
            meta.appendChild(nameEl);

            const line1 = document.createElement('div');
            line1.className = 'font-mono small text-secondary mt-1';
            line1.textContent = (student.student_number || '') + '  ·  ' + (student.status || '');
            meta.appendChild(line1);

            const line2 = document.createElement('div');
            line2.className = 'small text-secondary mt-1';
            line2.textContent = (student.programme || '') + (student.academic_year ? '  ·  ' + student.academic_year : '');
            meta.appendChild(line2);

            if (data.session) {
                const timeInfo = document.createElement('div');
                timeInfo.className = 'small font-mono text-dark mt-2 tabular-nums';
                if (data.session.exit_time) {
                    timeInfo.textContent = 'Entry ' + formatTimeOnly(data.session.entry_time)
                        + '  ·  Exit ' + formatTimeOnly(data.session.exit_time)
                        + '  ·  Stay ' + formatMinutes(data.session.duration_minutes);
                } else if (data.session.entry_time) {
                    timeInfo.textContent = 'Entry time: ' + formatTimeOnly(data.session.entry_time);
                }
                meta.appendChild(timeInfo);
            }

            profile.appendChild(meta);
            stage.appendChild(profile);
        }

        const reasonEl = document.createElement('p');
        reasonEl.className = 'mb-0 mt-3 small text-dark';
        reasonEl.textContent = data.reason || '';
        stage.appendChild(reasonEl);
    }

    function renderRecentLogs(logs) {
        if (!recentBody || !Array.isArray(logs)) return;
        clearEl(recentBody);

        if (logs.length === 0) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 5;
            td.className = 'text-center text-muted py-4';
            td.textContent = 'No scans recorded yet today.';
            tr.appendChild(td);
            recentBody.appendChild(tr);
            return;
        }

        logs.forEach(function (row) {
            const tr = document.createElement('tr');

            const tdTime = document.createElement('td');
            tdTime.className = 'font-mono small tabular-nums text-nowrap';
            tdTime.textContent = formatTimeOnly(row.logged_at);
            tr.appendChild(tdTime);

            const tdStudent = document.createElement('td');
            const nameDiv = document.createElement('div');
            nameDiv.className = 'fw-medium';
            nameDiv.textContent = row.full_name || 'Unregistered ID';
            const numDiv = document.createElement('div');
            numDiv.className = 'font-mono text-muted small';
            numDiv.textContent = row.student_number || row.identifier_submitted || '';
            tdStudent.appendChild(nameDiv);
            tdStudent.appendChild(numDiv);
            tr.appendChild(tdStudent);

            const tdAction = document.createElement('td');
            tdAction.className = 'small text-nowrap';
            tdAction.textContent = (row.action_type === 'EXIT' ? 'Exit' : 'Entry') + ' · ' + (row.method || '');
            tr.appendChild(tdAction);

            const tdDecision = document.createElement('td');
            tdDecision.className = 'small text-nowrap ' + (row.decision === 'GRANTED' ? 'status-text-success' : 'status-text-danger');
            tdDecision.textContent = row.decision === 'GRANTED' ? 'Granted' : 'Denied';
            tr.appendChild(tdDecision);

            const tdReason = document.createElement('td');
            tdReason.className = 'small text-secondary';
            tdReason.textContent = row.reason || '';
            tr.appendChild(tdReason);

            recentBody.appendChild(tr);
        });
    }

    function renderInsideList(list) {
        if (Array.isArray(list)) {
            cachedInside = list;
        }
        if (!insideBody) return;

        const query = insideFilter ? insideFilter.value.trim().toLowerCase() : '';
        const filtered = cachedInside.filter(function (row) {
            if (!query) return true;
            return String(row.student_number || '').toLowerCase().indexOf(query) !== -1
                || String(row.full_name || '').toLowerCase().indexOf(query) !== -1
                || String(row.programme || '').toLowerCase().indexOf(query) !== -1;
        });

        if (insideCountBadge) {
            insideCountBadge.textContent = cachedInside.length + ' active';
        }

        clearEl(insideBody);
        if (filtered.length === 0) {
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 4;
            td.className = 'text-center text-muted py-4';
            td.textContent = query ? 'No matching student currently inside.' : 'No students are currently checked inside.';
            tr.appendChild(td);
            insideBody.appendChild(tr);
            return;
        }

        filtered.forEach(function (row) {
            const tr = document.createElement('tr');

            const tdStu = document.createElement('td');
            const nameDiv = document.createElement('div');
            nameDiv.className = 'fw-medium';
            nameDiv.textContent = row.full_name || '';
            const subDiv = document.createElement('div');
            subDiv.className = 'small text-muted';
            subDiv.textContent = (row.student_number || '') + ' · ' + (row.programme || '');
            tdStu.appendChild(nameDiv);
            tdStu.appendChild(subDiv);
            tr.appendChild(tdStu);

            const tdEntry = document.createElement('td');
            tdEntry.className = 'font-mono small tabular-nums text-nowrap';
            tdEntry.textContent = formatTimeOnly(row.entry_time);
            tr.appendChild(tdEntry);

            const tdDur = document.createElement('td');
            tdDur.className = 'small tabular-nums text-secondary text-nowrap';
            tdDur.textContent = formatMinutes(row.minutes_inside);
            tr.appendChild(tdDur);

            const tdAct = document.createElement('td');
            tdAct.className = 'text-end text-nowrap';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-outline-secondary';
            btn.textContent = 'Record exit';
            btn.addEventListener('click', function () {
                submitPayload({ action: 'force_exit', session_id: row.session_id });
            });
            tdAct.appendChild(btn);
            tr.appendChild(tdAct);

            insideBody.appendChild(tr);
        });
    }

    async function submitPayload(body) {
        if (isSubmitting) return;
        isSubmitting = true;
        if (submitBtn) submitBtn.disabled = true;

        try {
            const res = await fetch('api/scan.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                credentials: 'same-origin',
                body: JSON.stringify(body)
            });

            const data = await res.json();
            if (!res.ok && !data.headline) {
                renderDecision({
                    severity: 'danger',
                    headline: 'Request rejected',
                    reason: data.message || 'Unable to process scan.',
                    timestamp: ''
                });
                playTone('danger');
                return;
            }

            renderDecision(data);
            playTone(data.severity || (data.ok ? 'success' : 'danger'));
            if (data.occupancy) updateOccupancy(data.occupancy);
            if (data.recent_logs) renderRecentLogs(data.recent_logs);
            if (data.inside_list) renderInsideList(data.inside_list);
        } catch (err) {
            renderDecision({
                severity: 'danger',
                headline: 'Connection error',
                reason: 'Could not reach the library server. Verify WampServer Apache is running.',
                timestamp: ''
            });
            playTone('danger');
        } finally {
            isSubmitting = false;
            if (submitBtn) submitBtn.disabled = false;
            if (input) {
                input.value = '';
                input.focus();
            }
        }
    }

    async function refreshTerminal() {
        try {
            const res = await fetch('api/occupancy.php?lists=1', { credentials: 'same-origin' });
            if (!res.ok) return;
            const data = await res.json();
            if (data.occupancy) updateOccupancy(data.occupancy);
            if (data.recent_logs) renderRecentLogs(data.recent_logs);
            if (data.inside_list) renderInsideList(data.inside_list);
        } catch (err) {
            // Silent retry on next poll tick.
        }
    }

    // Mode switch
    modeButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            currentMode = btn.getAttribute('data-scan-mode') || 'AUTO';
            modeButtons.forEach(function (b) {
                b.classList.toggle('is-active', b === btn);
                b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
            });
            if (input) input.focus();
        });
    });

    // Sound toggle
    if (soundBtn) {
        soundBtn.addEventListener('click', function () {
            soundEnabled = !soundEnabled;
            soundBtn.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
            clearEl(soundBtn);
            const ic = document.createElement('i');
            ic.className = 'bi ' + (soundEnabled ? 'bi-volume-up' : 'bi-volume-mute');
            soundBtn.appendChild(ic);
            soundBtn.appendChild(document.createTextNode(soundEnabled ? ' Sound on' : ' Sound muted'));
        });
    }

    // Manual & USB keyboard-wedge scanner submit
    if (form && input) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const value = input.value.trim();
            if (!value) {
                input.focus();
                return;
            }
            const method = value.toUpperCase().indexOf('LAMS-') === 0 ? 'QR' : 'MANUAL';
            submitPayload({
                action: 'scan',
                identifier: value,
                mode: currentMode,
                method: method
            });
        });
        input.focus();
    }

    if (insideFilter) {
        insideFilter.addEventListener('input', function () {
            renderInsideList(null);
        });
    }

    // Browser webcam QR scanner via html5-qrcode
    function setCameraStatus(text) {
        if (cameraStatus) cameraStatus.textContent = text;
    }

    async function loadCameras() {
        if (typeof window.Html5Qrcode !== 'function') {
            setCameraStatus('QR camera library unavailable offline. Use manual entry or a USB scanner.');
            if (startCameraBtn) startCameraBtn.disabled = true;
            return;
        }
        try {
            const devices = await window.Html5Qrcode.getCameras();
            if (!cameraSelect) return;
            clearEl(cameraSelect);
            if (!devices || devices.length === 0) {
                const opt = document.createElement('option');
                opt.value = '';
                opt.textContent = 'No camera detected';
                cameraSelect.appendChild(opt);
                setCameraStatus('No webcam found. Enter student numbers manually or attach a USB scanner.');
                return;
            }
            devices.forEach(function (dev, idx) {
                const opt = document.createElement('option');
                opt.value = dev.id;
                opt.textContent = dev.label || ('Camera ' + (idx + 1));
                cameraSelect.appendChild(opt);
            });
            setCameraStatus('Camera ready. Select Start camera to scan student QR passes.');
        } catch (err) {
            setCameraStatus('Click Start camera to grant browser webcam permission.');
        }
    }

    async function startCamera() {
        if (cameraRunning || typeof window.Html5Qrcode !== 'function') return;
        try {
            if (!html5Qr) {
                html5Qr = new window.Html5Qrcode('qr-reader-region');
            }
            const chosenId = cameraSelect && cameraSelect.value ? cameraSelect.value : null;
            const cameraConfig = chosenId ? { deviceId: { exact: chosenId } } : { facingMode: 'environment' };

            if (cameraPlaceholder) cameraPlaceholder.classList.add('d-none');
            setCameraStatus('Starting camera...');

            await html5Qr.start(
                cameraConfig,
                { fps: 10, qrbox: { width: 210, height: 210 } },
                function (decodedText) {
                    const now = Date.now();
                    if (decodedText === lastCameraText && (now - lastCameraAt) < 2500) {
                        return;
                    }
                    lastCameraText = decodedText;
                    lastCameraAt = now;
                    submitPayload({
                        action: 'scan',
                        identifier: decodedText,
                        mode: currentMode,
                        method: 'QR'
                    });
                },
                function () {
                    // Per-frame decode miss is expected while aligning a QR pass.
                }
            );

            cameraRunning = true;
            if (startCameraBtn) startCameraBtn.classList.add('d-none');
            if (stopCameraBtn) stopCameraBtn.classList.remove('d-none');
            setCameraStatus('Camera active. Hold a student QR pass inside the frame.');
            loadCameras();
        } catch (err) {
            if (cameraPlaceholder) cameraPlaceholder.classList.remove('d-none');
            setCameraStatus('Could not start camera. Allow camera access on http://localhost or use manual entry.');
        }
    }

    async function stopCamera() {
        if (!cameraRunning || !html5Qr) return;
        try {
            await html5Qr.stop();
            html5Qr.clear();
        } catch (err) {
            // Ignore shutdown errors.
        }
        cameraRunning = false;
        if (startCameraBtn) startCameraBtn.classList.remove('d-none');
        if (stopCameraBtn) stopCameraBtn.classList.add('d-none');
        if (cameraPlaceholder) cameraPlaceholder.classList.remove('d-none');
        setCameraStatus('Camera stopped.');
    }

    if (startCameraBtn) startCameraBtn.addEventListener('click', startCamera);
    if (stopCameraBtn) stopCameraBtn.addEventListener('click', stopCamera);

    // Seed initial lists from embedded JSON island if present
    const initEl = document.getElementById('scannerInitPayload');
    if (initEl) {
        try {
            const init = JSON.parse(initEl.textContent || '{}');
            if (init.occupancy) updateOccupancy(init.occupancy);
            if (init.recent_logs) renderRecentLogs(init.recent_logs);
            if (init.inside_list) renderInsideList(init.inside_list);
        } catch (err) {
            refreshTerminal();
        }
    }

    loadCameras();
    setInterval(refreshTerminal, 20000);
})();
