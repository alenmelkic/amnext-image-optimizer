/**
 * amNext Image Optimizer — Admin Dashboard JS
 *
 * Vanilla JS. Polls status endpoint, handles batch actions.
 * Expects window.AmnextIO = { restUrl, nonce } from wp_localize_script.
 */
(function () {
    'use strict';

    var config = window.AmnextIO || {};
    var restUrl = config.restUrl || '';
    var nonce = config.nonce || '';

    // DOM references.
    var els = {
        total:       document.getElementById('amnext-io-total'),
        done:        document.getElementById('amnext-io-done'),
        pending:     document.getElementById('amnext-io-pending'),
        processing:  document.getElementById('amnext-io-processing'),
        failed:      document.getElementById('amnext-io-failed'),
        skipped:     document.getElementById('amnext-io-skipped'),
        progressBar: document.getElementById('amnext-io-progress-bar'),
        progressText:document.getElementById('amnext-io-progress-text'),
        batchStatus: document.getElementById('amnext-io-batch-status'),
        btnStart:    document.getElementById('amnext-io-btn-start'),
        btnStop:     document.getElementById('amnext-io-btn-stop'),
        btnRetry:    document.getElementById('amnext-io-btn-retry'),
        btnClear:    document.getElementById('amnext-io-btn-clear'),
        btnCleanup:  document.getElementById('amnext-io-btn-cleanup-orphaned'),
        btnRepair:   document.getElementById('amnext-io-btn-repair'),
        actionMsg:   document.getElementById('amnext-io-action-msg'),
    };

    var pollTimer = null;
    var isPolling = false;
    var inFlight = false;

    // ─── Polling ────────────────────────────────────────────

    function startPolling() {
        if (isPolling) return;
        isPolling = true;
        poll(); // immediate first poll
        pollTimer = setInterval(poll, 5000);
    }

    function stopPolling() {
        isPolling = false;
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    function poll() {
        fetch(restUrl + 'status', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': nonce }
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            updateCounts(data.counts);
            updateBatchState(data.batch_running);
        })
        .catch(function () {
            // Silent fail — next poll will retry.
        });
    }

    function updateCounts(counts) {
        if (!counts) return;

        setText(els.total, counts.total);
        setText(els.done, counts.done);
        setText(els.pending, counts.pending);
        setText(els.processing, counts.processing);
        setText(els.failed, counts.failed);
        setText(els.skipped, counts.skipped);

        var percent = counts.total > 0
            ? Math.round((counts.done / counts.total) * 100)
            : 0;

        if (els.progressBar) {
            els.progressBar.style.width = percent + '%';
        }
        setText(els.progressText, percent + '%');
    }

    function updateBatchState(running) {
        if (els.btnStart) els.btnStart.disabled = running;
        if (els.btnStop) els.btnStop.disabled = !running;

        if (els.batchStatus) {
            if (running) {
                els.batchStatus.innerHTML =
                    '<span class="spinner is-active" style="float:none;margin:0 4px 0 0;"></span> Batch is running...';
            } else {
                els.batchStatus.textContent = '';
            }
        }

        // Stop polling when batch finishes.
        if (!running && isPolling) {
            // Keep polling for a few more seconds in case status is delayed.
            setTimeout(function () {
                poll(); // one final poll
                stopPolling();
            }, 3000);
        }
    }

    // ─── Batch Actions ──────────────────────────────────────

    function postAction(endpoint, confirmMsg) {
        if (inFlight) return;

        if (confirmMsg && !window.confirm(confirmMsg)) return;

        inFlight = true;
        disableButtons(true);
        showMsg('', '');

        fetch(restUrl + endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce
            }
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.message) {
                showMsg(data.message, 'success');
            } else if (data.code) {
                showMsg(data.message || 'An error occurred.', 'error');
            }

            // Start polling if batch was started.
            if (endpoint === 'batch/start') {
                startPolling();
            }

            // Refresh counts immediately.
            poll();
        })
        .catch(function (err) {
            showMsg('Request failed: ' + err.message, 'error');
        })
        .finally(function () {
            inFlight = false;
            disableButtons(false);
        });
    }

    function handleClearTable() {
        if (inFlight) return;
        if (!window.confirm('This will delete ALL status tracking data. Variant files on disk are NOT affected. Continue?')) return;

        inFlight = true;
        disableButtons(true);
        showMsg('', '');

        // Clear uses a direct REST call to a custom action.
        // Since we don't have a dedicated clear endpoint, we'll use the retry-failed
        // pattern but for clear_all. Let's add this via a query param on retry-failed.
        // Actually, clear_all needs its own approach. For now we'll use a small workaround:
        // POST to batch/stop first (if running), then the clear is a UI-only action
        // that requires a page reload.
        //
        // Better approach: we handle this with a dedicated AJAX action.
        var formData = new FormData();
        formData.append('action', 'amnext_io_clear_status');
        formData.append('_wpnonce', config.clearStatusNonce || nonce);

        fetch(window.ajaxurl || '/wp-admin/admin-ajax.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: formData
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.success) {
                showMsg(data.data || 'Status table cleared.', 'success');
                poll();
            } else {
                showMsg(data.data || 'Failed to clear status table.', 'error');
            }
        })
        .catch(function (err) {
            showMsg('Request failed: ' + err.message, 'error');
        })
        .finally(function () {
            inFlight = false;
            disableButtons(false);
        });
    }

    function handleRepair() {
        if (inFlight) return;
        if (!window.confirm('Scan the media library for attachments with missing image files and repair them (restore from originals archive + re-run conversion)?')) return;

        inFlight = true;
        disableButtons(true);
        showMsg('Scanning…', '');

        var totals = { scanned: 0, broken: 0, repaired: 0, unrecoverable: 0 };

        function finish(success, msg) {
            inFlight = false;
            disableButtons(false);
            showMsg(msg, success ? 'success' : 'error');
            poll();
        }

        function step(offset) {
            fetch(restUrl + 'repair', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce
                },
                body: JSON.stringify({ offset: offset, limit: 100 })
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.code) {
                    finish(false, data.message || 'Repair failed.');
                    return;
                }

                totals.scanned += data.scanned || 0;
                totals.broken += data.broken || 0;
                totals.repaired += data.repaired || 0;
                totals.unrecoverable += data.unrecoverable || 0;

                var summary = 'scanned ' + totals.scanned
                    + ', broken ' + totals.broken
                    + ', repaired ' + totals.repaired
                    + ', unrecoverable ' + totals.unrecoverable;

                if (data.next_offset !== null && data.next_offset !== undefined) {
                    showMsg('Repairing… ' + summary, '');
                    step(data.next_offset);
                } else {
                    finish(true, 'Repair complete: ' + summary + '. Repaired items are re-converting in the background.');
                }
            })
            .catch(function (err) {
                finish(false, 'Request failed: ' + err.message);
            });
        }

        step(0);
    }

    // ─── Helpers ─────────────────────────────────────────────

    function setText(el, value) {
        if (el) el.textContent = String(value);
    }

    function showMsg(msg, type) {
        if (!els.actionMsg) return;
        els.actionMsg.textContent = msg;
        els.actionMsg.className = 'amnext-io-action-msg' + (type ? ' ' + type : '');
    }

    function disableButtons(disabled) {
        [els.btnStart, els.btnStop, els.btnRetry, els.btnClear, els.btnCleanup, els.btnRepair].forEach(function (btn) {
            if (btn) btn.disabled = disabled;
        });
    }

    // ─── Init ────────────────────────────────────────────────

    function init() {
        if (!restUrl) return;

        // Bind button events.
        if (els.btnStart) {
            els.btnStart.addEventListener('click', function () {
                postAction('batch/start', null);
            });
        }
        if (els.btnStop) {
            els.btnStop.addEventListener('click', function () {
                postAction('batch/stop', 'Stop the running batch? Pending items will remain in queue.');
            });
        }
        if (els.btnRetry) {
            els.btnRetry.addEventListener('click', function () {
                postAction('batch/retry-failed', null);
            });
        }
        if (els.btnClear) {
            els.btnClear.addEventListener('click', handleClearTable);
        }
        if (els.btnCleanup) {
            els.btnCleanup.addEventListener('click', function () {
                postAction('cleanup-orphaned', 'Delete .avif/.webp files that don\'t match current amnext_* sizes? This cannot be undone.');
            });
        }
        if (els.btnRepair) {
            els.btnRepair.addEventListener('click', handleRepair);
        }

        // Start polling if batch is running (detected by stop button being enabled).
        if (els.btnStop && !els.btnStop.disabled) {
            startPolling();
        }

        // Always do one initial poll to sync UI.
        poll();
    }

    // Wait for DOM.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
