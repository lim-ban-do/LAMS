/**
 * Global interactive behaviors for LAMS workspace shell.
 */
(function () {
    'use strict';

    // Responsive sidebar drawer
    const sidebar = document.getElementById('lamsSidebar');
    const backdrop = document.getElementById('lamsSidebarBackdrop');
    const openBtn = document.getElementById('lamsSidebarToggle');
    const closeBtn = document.getElementById('lamsSidebarClose');

    function setSidebar(open) {
        if (!sidebar || !backdrop) return;
        sidebar.classList.toggle('is-open', open);
        backdrop.classList.toggle('is-open', open);
        if (openBtn) {
            openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    if (openBtn) {
        openBtn.addEventListener('click', function () {
            setSidebar(!sidebar.classList.contains('is-open'));
        });
    }
    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            setSidebar(false);
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', function () {
            setSidebar(false);
        });
    }
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setSidebar(false);
        }
    });

    // Dismissible flash banner buttons
    document.querySelectorAll('[data-dismiss-alert]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const box = btn.closest('.lams-alert');
            if (box) {
                box.remove();
            }
        });
    });

    // Accessible confirmation modal for destructive or state-changing actions
    const confirmModalEl = document.getElementById('lamsConfirmModal');
    let pendingForm = null;
    let confirmModal = null;

    if (confirmModalEl && window.bootstrap && window.bootstrap.Modal) {
        confirmModal = new window.bootstrap.Modal(confirmModalEl);
        const titleEl = document.getElementById('lamsConfirmTitle');
        const msgEl = document.getElementById('lamsConfirmMessage');
        const okBtn = document.getElementById('lamsConfirmSubmit');

        document.addEventListener('submit', function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement)) return;
            const promptMsg = form.getAttribute('data-confirm');
            if (!promptMsg) return;
            if (form.dataset.confirmed === '1') {
                form.dataset.confirmed = '';
                return;
            }
            event.preventDefault();
            pendingForm = form;
            if (titleEl) {
                titleEl.textContent = form.getAttribute('data-confirm-title') || 'Confirm action';
            }
            if (msgEl) {
                msgEl.textContent = promptMsg;
            }
            if (okBtn) {
                okBtn.textContent = form.getAttribute('data-confirm-label') || 'Confirm';
                const variant = form.getAttribute('data-confirm-variant') || 'danger';
                okBtn.className = 'btn btn-sm btn-' + variant;
            }
            confirmModal.show();
        });

        if (okBtn) {
            okBtn.addEventListener('click', function () {
                if (pendingForm) {
                    const target = pendingForm;
                    pendingForm = null;
                    confirmModal.hide();
                    target.dataset.confirmed = '1';
                    target.submit();
                }
            });
        }
    }

    // Optional live digital clock synced with initial display
    const clockEl = document.getElementById('lamsLiveClock');
    if (clockEl) {
        setInterval(function () {
            const now = new Date();
            const hh = String(now.getHours()).padStart(2, '0');
            const mm = String(now.getMinutes()).padStart(2, '0');
            const ss = String(now.getSeconds()).padStart(2, '0');
            clockEl.textContent = hh + ':' + mm + ':' + ss;
        }, 1000);
    }

    // Student form: toggle linked portal account inputs
    const portalToggle = document.getElementById('createPortalAccount');
    const portalFields = document.getElementById('portalAccountFields');
    if (portalToggle && portalFields) {
        const syncPortalFields = function () {
            const enabled = portalToggle.checked;
            portalFields.classList.toggle('d-none', !enabled);
            portalFields.querySelectorAll('input[data-portal-required]').forEach(function (inp) {
                inp.required = enabled;
            });
        };
        portalToggle.addEventListener('change', syncPortalFields);
        syncPortalFields();
    }

    // Student form: live photograph preview before upload
    const photoInput = document.getElementById('studentPhotoInput');
    const photoPreview = document.getElementById('studentPhotoPreview');
    if (photoInput && photoPreview) {
        photoInput.addEventListener('change', function () {
            const file = photoInput.files && photoInput.files[0];
            if (!file) return;
            if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return;
            const reader = new FileReader();
            reader.onload = function (ev) {
                if (typeof ev.target.result === 'string') {
                    photoPreview.innerHTML = '';
                    const img = document.createElement('img');
                    img.src = ev.target.result;
                    img.alt = 'Selected student photograph preview';
                    img.className = 'lams-avatar lams-avatar-lg';
                    photoPreview.appendChild(img);
                }
            };
            reader.readAsDataURL(file);
        });
    }

    // Users page: show linked student select only when role === 'student'
    document.querySelectorAll('[data-role-select]').forEach(function (sel) {
        const targetId = sel.getAttribute('data-role-select');
        const group = targetId ? document.getElementById(targetId) : null;
        if (!group) return;
        const studentSelect = group.querySelector('select');
        const sync = function () {
            const isStudent = sel.value === 'student';
            group.classList.toggle('d-none', !isStudent);
            if (studentSelect) {
                studentSelect.required = isStudent;
            }
        };
        sel.addEventListener('change', sync);
        sync();
    });

    // Users page: populate edit user modal safely via dataset attributes
    const editModalEl = document.getElementById('editUserModal');
    if (editModalEl) {
        editModalEl.addEventListener('show.bs.modal', function (event) {
            const trigger = event.relatedTarget;
            if (!trigger) return;
            const setVal = function (id, val) {
                const el = document.getElementById(id);
                if (el) el.value = val || '';
            };
            setVal('editUserId', trigger.getAttribute('data-user-id'));
            setVal('editFullName', trigger.getAttribute('data-full-name'));
            setVal('editUsername', trigger.getAttribute('data-username'));
            setVal('editEmail', trigger.getAttribute('data-email'));
            setVal('editRoleName', trigger.getAttribute('data-role-name'));
            setVal('editPassword', '');

            const activeBox = document.getElementById('editIsActive');
            if (activeBox) {
                activeBox.checked = trigger.getAttribute('data-is-active') === '1';
            }

            const studentSel = document.getElementById('editStudentId');
            const currentSid = trigger.getAttribute('data-student-id') || '';
            const currentLabel = trigger.getAttribute('data-student-label') || '';
            if (studentSel) {
                // Remove any previously injected temporary current-student option
                studentSel.querySelectorAll('option[data-temp="1"]').forEach(function (opt) {
                    opt.remove();
                });
                if (currentSid !== '' && !studentSel.querySelector('option[value="' + currentSid + '"]')) {
                    const opt = document.createElement('option');
                    opt.value = currentSid;
                    opt.textContent = currentLabel || ('Student #' + currentSid);
                    opt.setAttribute('data-temp', '1');
                    studentSel.appendChild(opt);
                }
                studentSel.value = currentSid;
            }

            const roleSel = document.getElementById('editRoleName');
            if (roleSel) {
                roleSel.dispatchEvent(new Event('change'));
            }
        });
    }

    // Settings page: dim weekend hour pickers when weekends are closed
    const weekendToggle = document.getElementById('isOpenWeekends');
    const weekendWrap = document.getElementById('weekendHoursWrap');
    if (weekendToggle && weekendWrap) {
        const syncWeekend = function () {
            const open = weekendToggle.checked;
            weekendWrap.querySelectorAll('input').forEach(function (inp) {
                inp.disabled = !open;
            });
            weekendWrap.classList.toggle('opacity-50', !open);
        };
        weekendToggle.addEventListener('change', syncWeekend);
        syncWeekend();
    }

    // Reports page: toggle relevant date inputs when switching report type
    const reportTypeSelect = document.getElementById('reportTypeSelect');
    if (reportTypeSelect) {
        const syncReportFilters = function () {
            const type = reportTypeSelect.value;
            document.querySelectorAll('[data-report-field]').forEach(function (el) {
                const allowed = (el.getAttribute('data-report-field') || '').split(',');
                el.classList.toggle('d-none', allowed.indexOf(type) === -1);
            });
        };
        reportTypeSelect.addEventListener('change', syncReportFilters);
        syncReportFilters();
    }

    // Setup wizard: toggle sample student portal password row
    const seedCheck = document.getElementById('seedSampleData');
    const seedWrap = document.getElementById('seedSampleOptions');
    if (seedCheck && seedWrap) {
        const syncSeed = function () {
            seedWrap.classList.toggle('d-none', !seedCheck.checked);
        };
        seedCheck.addEventListener('change', syncSeed);
        syncSeed();
    }
})();
