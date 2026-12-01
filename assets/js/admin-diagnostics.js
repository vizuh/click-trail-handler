(function () {
    'use strict';

    function getString(key, fallback) {
        if (window.clicutclDiagnostics && window.clicutclDiagnostics.strings && window.clicutclDiagnostics.strings[key]) {
            return window.clicutclDiagnostics.strings[key];
        }

        return fallback;
    }

    function post(url, data, signal) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams(data).toString(),
            signal: signal
        });
    }

    // Longer than common PHP and proxy limits, so a timeout here means nothing came back at all.
    const SCAN_TIMEOUT_MS = 90000;

    function format(template, value) {
        return String(template).replace('%s', value);
    }

    // Name the failure instead of the bare "Conflict scan failed.": admin-ajax.php answers a failed
    // nonce with -1 (403) and an unknown action with 0 (400), and a PHP fatal with an HTML page.
    function describeScanFailure(status, body, data) {
        const prefix = getString('scan_failed', 'Conflict scan failed.');
        const httpStatus = String(status || 0);
        const error = data && data.data && typeof data.data === 'object' ? data.data : null;
        if (error && error.message) {
            const code = error.code ? ' (' + error.code + ')' : '';
            return prefix + ' HTTP ' + httpStatus + code + ': ' + error.message;
        }

        const text = String(body || '').trim();
        if (text === '-1') {
            return prefix + ' ' + format(getString('scan_nonce', 'HTTP %s: the security check failed (expired page or logged out). Reload this page and run the scan again.'), httpStatus);
        }
        if (text === '0') {
            return prefix + ' ' + format(getString('scan_no_action', 'HTTP %s: WordPress did not run the scan (response 0). Log in again and reload this page.'), httpStatus);
        }
        if (data !== null) {
            return prefix + ' HTTP ' + httpStatus;
        }

        const excerpt = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
        return prefix + ' ' + format(getString('scan_unexpected', 'HTTP %s: the server sent an unexpected response, often a PHP error page or a security plugin block.'), httpStatus) +
            (excerpt ? ' ' + excerpt : '');
    }

    function init() {
        const btn = document.getElementById('clicutcl-test-endpoint');
        const status = document.getElementById('clicutcl-test-endpoint-status');
        if (!btn || !status || !window.clicutclDiagnostics) return;

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            status.textContent = getString('testing', 'Testing...');

            post(window.clicutclDiagnostics.ajaxUrl, {
                action: 'clicutcl_test_endpoint',
                nonce: window.clicutclDiagnostics.nonce
            })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (data && data.success) {
                        status.textContent = data.data && data.data.message ? data.data.message : 'OK';
                        return;
                    }
                    status.textContent = data && data.data && data.data.message ? data.data.message : getString('test_failed', 'Test failed');
                })
                .catch(function () {
                    status.textContent = getString('test_failed', 'Test failed');
                });
        });

        const copyBtn = document.getElementById('clicutcl-copy-payload');
        const copyStatus = document.getElementById('clicutcl-copy-payload-status');
        const payloadEl = document.getElementById('clicutcl-payload-sample');
        if (copyBtn && copyStatus && payloadEl) {
            copyBtn.addEventListener('click', function (e) {
                e.preventDefault();
                const text = payloadEl.textContent || '';
                if (!text) return;
                if (!navigator.clipboard) {
                    copyStatus.textContent = getString('clipboard_unavailable', 'Clipboard unavailable');
                    return;
                }
                navigator.clipboard.writeText(text).then(function () {
                    copyStatus.textContent = getString('copied', 'Copied');
                }).catch(function () {
                    copyStatus.textContent = getString('copy_failed', 'Copy failed');
                });
            });
        }

        const debugBtn = document.getElementById('clicutcl-debug-toggle');
        const debugStatus = document.getElementById('clicutcl-debug-status');
        if (debugBtn && debugStatus) {
            debugBtn.addEventListener('click', function (e) {
                e.preventDefault();
                debugStatus.textContent = getString('saving', 'Saving...');
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_toggle_debug',
                    nonce: window.clicutclDiagnostics.nonce,
                    mode: debugBtn.getAttribute('data-mode') || 'on'
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            debugStatus.textContent = data.data && data.data.message ? data.data.message : 'OK';
                            const mode = debugBtn.getAttribute('data-mode') || 'on';
                            if (mode === 'on') {
                                debugBtn.setAttribute('data-mode', 'off');
                                debugBtn.textContent = getString('disable_debug', 'Disable Debug');
                            } else {
                                debugBtn.setAttribute('data-mode', 'on');
                                debugBtn.textContent = getString('enable_debug_window', 'Enable 15 Minutes');
                            }
                            return;
                        }
                        debugStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('failed', 'Failed');
                    })
                    .catch(function () {
                        debugStatus.textContent = getString('failed', 'Failed');
                    });
            });
        }

        const purgeBtn = document.getElementById('clicutcl-purge-data');
        const purgeStatus = document.getElementById('clicutcl-purge-data-status');
        if (purgeBtn && purgeStatus) {
            purgeBtn.addEventListener('click', function (e) {
                e.preventDefault();

                const ok = window.confirm(getString('confirm_purge', 'Purge local tracking data now? This cannot be undone.'));
                if (!ok) return;

                purgeStatus.textContent = getString('purging', 'Purging...');
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_purge_tracking_data',
                    nonce: window.clicutclDiagnostics.nonce
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            purgeStatus.textContent = data.data && data.data.message ? data.data.message : getString('purged', 'Purged');
                            return;
                        }
                        purgeStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('purge_failed', 'Purge failed');
                    })
                    .catch(function () {
                        purgeStatus.textContent = getString('purge_failed', 'Purge failed');
                    });
            });
        }

        const requeueBtn = document.getElementById('clicutcl-requeue-failed');
        const requeueStatus = document.getElementById('clicutcl-requeue-failed-status');
        if (requeueBtn && requeueStatus) {
            requeueBtn.addEventListener('click', function (e) {
                e.preventDefault();
                requeueStatus.textContent = getString('requeueing', 'Requeueing...');
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_requeue_failed_deliveries',
                    nonce: window.clicutclDiagnostics.nonce
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            requeueStatus.textContent = data.data && data.data.message ? data.data.message : getString('requeued', 'Requeued');
                            return;
                        }
                        requeueStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('requeue_failed', 'Retry failed');
                    })
                    .catch(function () {
                        requeueStatus.textContent = getString('requeue_failed', 'Retry failed');
                    });
            });
        }

        const scanBtn = document.getElementById('clicutcl-run-conflict-scan');
        const scanStatus = document.getElementById('clicutcl-conflict-scan-status');
        const scanResults = document.getElementById('clicutcl-conflict-scan-results');
        if (scanBtn && scanStatus && scanResults) {
            scanBtn.addEventListener('click', function (e) {
                e.preventDefault();
                scanStatus.textContent = getString('running_scan', 'Scanning...');
                const controller = typeof AbortController === 'function' ? new AbortController() : null;
                const timer = controller ? setTimeout(function () { controller.abort(); }, SCAN_TIMEOUT_MS) : null;
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_conflict_scan',
                    nonce: window.clicutclDiagnostics.nonce
                }, controller ? controller.signal : undefined)
                    .then(function (res) {
                        return res.text().then(function (body) { return { status: res.status, body: body }; });
                    })
                    .then(function (response) {
                        if (timer) clearTimeout(timer);
                        let data = null;
                        try { data = JSON.parse(response.body); } catch (err) { data = null; }
                        if (data && data.success) {
                            scanStatus.textContent = data.data && data.data.message ? data.data.message : '';
                            scanResults.innerHTML = data.data && data.data.html ? data.data.html : '';
                            return;
                        }
                        scanStatus.textContent = describeScanFailure(response.status, response.body, data);
                    })
                    .catch(function (err) {
                        if (timer) clearTimeout(timer);
                        const aborted = err && err.name === 'AbortError';
                        scanStatus.textContent = getString('scan_failed', 'Conflict scan failed.') + ' ' + (aborted
                            ? format(getString('scan_timeout', 'No response after %s seconds. The server may still be running the scan, or a proxy dropped the request.'), String(SCAN_TIMEOUT_MS / 1000))
                            : getString('scan_network', 'admin-ajax.php could not be reached. A firewall, security plugin or browser extension may be blocking it.'));
                    });
            });
        }

        const exportBtn = document.getElementById('clicutcl-settings-export');
        const exportStatus = document.getElementById('clicutcl-settings-export-status');
        if (exportBtn && exportStatus) {
            exportBtn.addEventListener('click', function (e) {
                e.preventDefault();
                exportStatus.textContent = getString('exporting', 'Preparing backup...');
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_export_settings_backup',
                    nonce: window.clicutclDiagnostics.nonce
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (!data || !data.success) {
                            throw new Error(data && data.data && data.data.message ? data.data.message : getString('export_failed', 'Backup export failed.'));
                        }

                        const blob = new Blob([JSON.stringify(data.data.snapshot || {}, null, 2)], { type: 'application/json' });
                        const url = window.URL.createObjectURL(blob);
                        const link = document.createElement('a');
                        link.href = url;
                        link.download = data.data && data.data.filename ? data.data.filename : 'clicktrail-backup.json';
                        document.body.appendChild(link);
                        link.click();
                        document.body.removeChild(link);
                        window.URL.revokeObjectURL(url);
                        exportStatus.textContent = data.data && data.data.message ? data.data.message : '';
                    })
                    .catch(function (error) {
                        exportStatus.textContent = error && error.message ? error.message : getString('export_failed', 'Backup export failed.');
                    });
            });
        }

        const importInput = document.getElementById('clicutcl-settings-import-file');
        const importBtn = document.getElementById('clicutcl-settings-import');
        const importStatus = document.getElementById('clicutcl-settings-import-status');
        if (importInput && importBtn && importStatus) {
            importBtn.addEventListener('click', function (e) {
                e.preventDefault();
                const file = importInput.files && importInput.files[0];
                if (!file) {
                    importStatus.textContent = getString('choose_backup', 'Choose a ClickTrail backup file first.');
                    return;
                }

                const ok = window.confirm(getString('confirm_import', 'Restore this ClickTrail backup now? Current settings will be replaced.'));
                if (!ok) {
                    return;
                }

                const reader = new FileReader();
                reader.onload = function () {
                    importStatus.textContent = getString('importing', 'Importing backup...');
                    post(window.clicutclDiagnostics.ajaxUrl, {
                        action: 'clicutcl_import_settings_backup',
                        nonce: window.clicutclDiagnostics.nonce,
                        snapshot: String(reader.result || '')
                    })
                        .then(function (res) { return res.json(); })
                        .then(function (data) {
                            if (data && data.success) {
                                importStatus.textContent = data.data && data.data.message ? data.data.message : '';
                                return;
                            }
                            importStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('import_failed', 'Backup import failed.');
                        })
                        .catch(function () {
                            importStatus.textContent = getString('import_failed', 'Backup import failed.');
                        });
                };
                reader.readAsText(file);
            });
        }

        const lookupInput = document.getElementById('clicutcl-woo-order-id');
        const lookupBtn = document.getElementById('clicutcl-woo-order-lookup');
        const lookupStatus = document.getElementById('clicutcl-woo-order-lookup-status');
        const lookupResults = document.getElementById('clicutcl-woo-order-lookup-results');
        if (lookupInput && lookupBtn && lookupStatus && lookupResults) {
            lookupBtn.addEventListener('click', function (e) {
                e.preventDefault();
                lookupStatus.textContent = getString('looking_up', 'Looking up order...');
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_lookup_woo_order_trace',
                    nonce: window.clicutclDiagnostics.nonce,
                    order_id: lookupInput.value || ''
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            lookupStatus.textContent = data.data && data.data.message ? data.data.message : '';
                            lookupResults.innerHTML = data.data && data.data.html ? data.data.html : '';
                            return;
                        }
                        lookupStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('lookup_failed', 'Order lookup failed.');
                    })
                    .catch(function () {
                        lookupStatus.textContent = getString('lookup_failed', 'Order lookup failed.');
                    });
            });
        }

        const waRefInput = document.getElementById('clicutcl-wa-ref-code');
        const waRefBtn = document.getElementById('clicutcl-wa-ref-lookup');
        const waRefStatus = document.getElementById('clicutcl-wa-ref-status');
        const waRefResults = document.getElementById('clicutcl-wa-ref-results');
        if (waRefInput && waRefBtn && waRefStatus && waRefResults) {
            waRefBtn.addEventListener('click', function (e) {
                e.preventDefault();
                waRefStatus.textContent = getString('wa_ref_looking_up', 'Looking up reference code...');
                waRefResults.textContent = '';
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_lookup_whatsapp_ref',
                    nonce: window.clicutclDiagnostics.nonce,
                    code: waRefInput.value || ''
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            waRefStatus.textContent = data.data && data.data.message ? data.data.message : '';
                            waRefResults.textContent = JSON.stringify(data.data && data.data.lookup ? data.data.lookup : {}, null, 2);
                            return;
                        }
                        waRefStatus.textContent = data && data.data && data.data.message ? data.data.message : getString('wa_ref_failed', 'Reference lookup failed.');
                    })
                    .catch(function () {
                        waRefStatus.textContent = getString('wa_ref_failed', 'Reference lookup failed.');
                    });
            });
        }

        const readinessPayload = document.getElementById('clicutcl-attribution-readiness-payload');
        const readinessReferrer = document.getElementById('clicutcl-attribution-readiness-referrer');
        const readinessHost = document.getElementById('clicutcl-attribution-readiness-host');
        const readinessAliases = document.getElementById('clicutcl-attribution-readiness-aliases');
        const readinessBtn = document.getElementById('clicutcl-attribution-readiness-run');
        const readinessCopyBtn = document.getElementById('clicutcl-attribution-readiness-copy-url');
        const readinessTestUrl = document.getElementById('clicutcl-attribution-readiness-test-url');
        const readinessStatus = document.getElementById('clicutcl-attribution-readiness-status');
        const readinessOutput = document.getElementById('clicutcl-attribution-readiness-output');
        if (readinessPayload && readinessReferrer && readinessHost && readinessAliases && readinessBtn && readinessCopyBtn && readinessTestUrl && readinessStatus && readinessOutput) {
            readinessBtn.addEventListener('click', function (e) {
                e.preventDefault();
                readinessBtn.disabled = true;
                readinessCopyBtn.disabled = true;
                readinessTestUrl.value = '';
                readinessStatus.textContent = getString('checking_readiness', 'Analyzing test payload...');
                readinessOutput.textContent = '';
                post(window.clicutclDiagnostics.ajaxUrl, {
                    action: 'clicutcl_attribution_readiness',
                    nonce: window.clicutclDiagnostics.nonce,
                    payload: readinessPayload.value || '',
                    referrer: readinessReferrer.value || '',
                    current_host: readinessHost.value || '',
                    source_aliases: readinessAliases.value || ''
                })
                    .then(function (res) { return res.json(); })
                    .then(function (data) {
                        if (data && data.success) {
                            const testUrl = data.data && typeof data.data.test_url === 'string' ? data.data.test_url : '';
                            readinessStatus.textContent = '';
                            readinessTestUrl.value = testUrl;
                            readinessCopyBtn.disabled = !testUrl;
                            readinessOutput.textContent = JSON.stringify(data.data && data.data.analysis ? data.data.analysis : {}, null, 2);
                            return;
                        }
                        readinessStatus.textContent = data && data.data && data.data.code ? data.data.code : getString('readiness_failed', 'Attribution readiness check failed.');
                    })
                    .catch(function () {
                        readinessStatus.textContent = getString('readiness_failed', 'Attribution readiness check failed.');
                    })
                    .then(function () {
                        readinessBtn.disabled = false;
                    });
            });

            readinessCopyBtn.addEventListener('click', function (e) {
                e.preventDefault();
                const testUrl = readinessTestUrl.value || '';
                if (!testUrl || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
                    readinessStatus.textContent = getString('test_url_copy_failed', 'Test URL could not be copied.');
                    return;
                }
                readinessCopyBtn.disabled = true;
                navigator.clipboard.writeText(testUrl)
                    .then(function () {
                        readinessStatus.textContent = getString('test_url_copied', 'Test URL copied.');
                    })
                    .catch(function () {
                        readinessStatus.textContent = getString('test_url_copy_failed', 'Test URL could not be copied.');
                    })
                    .then(function () {
                        readinessCopyBtn.disabled = !readinessTestUrl.value;
                    });
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
