/**
 * Antil Media Manager - Admin Settings, Cloud Explorer & Bulk Migrator
 * Version: 1.0.2.5
 */
(function ($, window, document) {
    'use strict';

    var cfg = window.antilmmAdmin || {};
    var i18n = cfg.i18n || {};
    var ajaxUrl = window.ajaxurl || '/wp-admin/admin-ajax.php';

    function copyText(text, btn, originalHtml) {
        if (!text) return;
        var done = function () {
            if (btn) {
                var $btn = $(btn);
                $btn.text(i18n.copied || 'Copied!');
                setTimeout(function () {
                    $btn.html(originalHtml);
                }, 1800);
            }
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(function () {
                fallbackCopy(text, done);
            });
        } else {
            fallbackCopy(text, done);
        }
    }

    function fallbackCopy(text, cb) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try {
            document.execCommand('copy');
        } catch (e) {}
        document.body.removeChild(ta);
        if (cb) cb();
    }

    function startGoogleDriveConnect($btn, onSuccess) {
        var clientId = (cfg.client_id || '').trim();
        if (!clientId) {
            alert(i18n.missing_client_id || 'Google Client ID is missing.');
            if (cfg.api_tab_url) {
                window.location.href = cfg.api_tab_url;
            }
            return;
        }

        if (typeof window.google === 'undefined' || !window.google.accounts || !window.google.accounts.oauth2) {
            alert(i18n.gsi_loading || 'Google Sign-In library is still loading. Please try again in a moment.');
            return;
        }

        var origHtml = $btn ? $btn.html() : '';
        if ($btn) {
            $btn.prop('disabled', true).text(i18n.connecting_drive || 'Connecting...');
        }

        try {
            var codeClient = window.google.accounts.oauth2.initCodeClient({
                client_id: clientId,
                scope: 'https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/userinfo.profile',
                ux_mode: 'popup',
                callback: function (resp) {
                    if (!resp || !resp.code) {
                        if ($btn) $btn.prop('disabled', false).html(origHtml);
                        alert(i18n.auth_failed || 'Google authorization did not complete.');
                        return;
                    }

                    $.post(ajaxUrl, {
                        action: 'antilmm_exchange_gdrive_code',
                        code: resp.code,
                        security: cfg.nonce || ''
                    }).done(function (res) {
                        if (res && res.success) {
                            if (typeof onSuccess === 'function') {
                                onSuccess(res.data || {});
                            } else {
                                window.location.reload();
                            }
                        } else {
                            if ($btn) $btn.prop('disabled', false).html(origHtml);
                            var msg = (res && res.data && res.data.message) ? res.data.message : (i18n.token_save_failed || 'Failed to save Drive token.');
                            alert(msg);
                        }
                    }).fail(function () {
                        if ($btn) $btn.prop('disabled', false).html(origHtml);
                        alert(i18n.server_auth_err || 'Server error while exchanging authorization code.');
                    });
                }
            });
            codeClient.requestCode();
        } catch (err) {
            if ($btn) $btn.prop('disabled', false).html(origHtml);
            alert(i18n.auth_failed || 'Google authorization failed.');
        }
    }

    function initSettingsTab() {
        $('#ammConnectDriveBtn').on('click', function (e) {
            e.preventDefault();
            startGoogleDriveConnect($(this));
        });

        $('#ammDisconnectDriveBtn').on('click', function (e) {
            e.preventDefault();
            if (!window.confirm(i18n.confirm_disconnect || 'Disconnect Google Drive from this site?')) {
                return;
            }
            var $btn = $(this);
            $btn.prop('disabled', true);
            $.post(ajaxUrl, {
                action: 'antilmm_disconnect_gdrive',
                security: cfg.nonce || ''
            }).done(function (res) {
                if (res && res.success) {
                    window.location.reload();
                } else {
                    $btn.prop('disabled', false);
                    alert((res && res.data && res.data.message) ? res.data.message : 'Disconnect failed.');
                }
            }).fail(function () {
                $btn.prop('disabled', false);
                alert(i18n.server_comm_err || 'Server communication error.');
            });
        });

        $('#antilmm_google_drive_folder_id').on('input', function () {
            var val = $(this).val() || '';
            var match = val.match(/\/folders\/([a-zA-Z0-9_-]+)/);
            if (match && match[1]) {
                $(this).val(match[1]);
            }
        });

        var $extInput = $('#antilmm_custom_image_ext');
        var $extPreview = $('#ammLiveExtPreview');

        function updateExtPreview(val) {
            var clean = String(val || '').trim().toLowerCase().replace(/[^a-z0-9]/g, '');
            if ($extPreview.length) {
                $extPreview.text(clean ? '.' + clean : '.webp');
            }
        }

        if ($extInput.length) {
            $extInput.on('input', function () {
                updateExtPreview($(this).val());
            });
            $('.amm-ext-pill').on('click', function () {
                var ext = $(this).data('ext');
                if (ext) {
                    $extInput.val(ext);
                    updateExtPreview(ext);
                }
            });
        }

        $('#ammCopyPreviewBtn').on('click', function () {
            var $full = $('#ammLiveFullPreview');
            if ($full.length) {
                copyText($full.text().trim(), this, $(this).html());
            }
        });

        $('.amm-copy-btn').on('click', function () {
            var targetId = $(this).data('target');
            var $target = targetId ? $('#' + targetId) : $();
            if ($target.length) {
                copyText($target.val(), this, $(this).html());
            }
        });

        $('#ammRepairMetaBtn').on('click', function () {
            var $btn = $(this);
            var origHtml = $btn.html();
            var $res = $('#ammRepairResult');
            $btn.prop('disabled', true).text(i18n.syncing_repairing || 'Syncing...');
            $res.hide().text('');

            $.post(ajaxUrl, {
                action: 'antilmm_repair_metadata',
                security: cfg.nonce || ''
            }).done(function (res) {
                $btn.prop('disabled', false).html(origHtml);
                if (res && res.success) {
                    var data = res.data || {};
                    if (typeof data.total !== 'undefined') {
                        $('#ammStatTotalOffload').text(data.total);
                    }
                    $res.css({ color: '#047857', display: 'block' }).text(data.message || (i18n.repair_done || 'Repair complete.'));
                } else {
                    var msg = (res && res.data && res.data.message) ? res.data.message : (i18n.repair_failed || 'Repair failed.');
                    $res.css({ color: '#b91c1c', display: 'block' }).text(msg);
                }
            }).fail(function () {
                $btn.prop('disabled', false).html(origHtml);
                $res.css({ color: '#b91c1c', display: 'block' }).text(i18n.server_comm_err || 'Server communication error.');
            });
        });
    }

    function initCloudExplorer() {
        var $wrap = $('#ammFrontendExplorerWrap');
        if (!$wrap.length) return;

        var pendingDeleteIds = [];

        $('#ammViewGridBtn').on('click', function () {
            $(this).addClass('current');
            $('#ammViewListBtn').removeClass('current');
            $('#ammMediaGrid').show();
            $('#ammMediaListTable').hide();
        });

        $('#ammViewListBtn').on('click', function () {
            $(this).addClass('current');
            $('#ammViewGridBtn').removeClass('current');
            $('#ammMediaGrid').hide();
            $('#ammMediaListTable').show();
        });

        function applyFilters() {
            var catFilter = $('#media-attachment-filters').val() || 'all';
            var dateFilter = $('#media-attachment-date-filters').val() || 'all';
            var userFilter = $('#amm-user-status-filters').val() || 'all';
            var search = ($('#ammExplorerSearch').val() || '').trim().toLowerCase();

            $('.amm-file-card, .amm-list-row').each(function () {
                var $el = $(this);
                var name = String($el.data('name') || '');
                var cat = String($el.data('category') || '');
                var unattached = String($el.data('unattached') || '0');
                var isMine = String($el.data('is-mine') || '0');
                var userId = parseInt($el.data('user-id') || '0', 10) || 0;
                var date = String($el.data('date') || '');

                var show = true;
                if (catFilter === 'unattached') {
                    show = (unattached === '1');
                } else if (catFilter === 'mine') {
                    show = (isMine === '1');
                } else if (catFilter === 'trash') {
                    show = false;
                } else if (catFilter !== 'all') {
                    show = (cat === catFilter);
                }
                if (show && dateFilter !== 'all') {
                    show = (date === dateFilter);
                }
                if (show && userFilter === 'registered') {
                    show = (userId > 0);
                } else if (show && userFilter === 'orphan') {
                    show = (userId <= 0 || unattached === '1');
                }
                if (show && search) {
                    show = name.indexOf(search) !== -1;
                }
                $el.toggle(show);
            });
        }

        $('#media-attachment-filters, #media-attachment-date-filters, #amm-user-status-filters').on('change', applyFilters);
        $('#ammExplorerSearch').on('input', applyFilters);

        function updateBulkState() {
            var ids = [];
            $('.amm-bulk-chk:checked').each(function () {
                var id = $(this).data('drive-id');
                if (id && ids.indexOf(id) === -1) {
                    ids.push(id);
                }
            });
            $('#ammBulkCount').text(ids.length + ' selected');
            $('#ammBulkControls').toggle(ids.length > 0 || $wrap.hasClass('amm-bulk-mode'));
            return ids;
        }

        $('#ammBtnBulkSelect').on('click', function () {
            $wrap.toggleClass('amm-bulk-mode');
            if (!$wrap.hasClass('amm-bulk-mode')) {
                $('.amm-bulk-chk, #cb-select-all').prop('checked', false);
            }
            updateBulkState();
        });

        $('#cb-select-all').on('change', function () {
            var checked = $(this).is(':checked');
            $('.amm-list-row:visible .amm-bulk-chk').prop('checked', checked);
            updateBulkState();
        });

        $(document).on('change', '.amm-bulk-chk', function () {
            var id = $(this).data('drive-id');
            var checked = $(this).is(':checked');
            $('.amm-bulk-chk[data-drive-id="' + id + '"]').prop('checked', checked);
            updateBulkState();
        });

        $(document).on('click', '.amm-btn-copy-url', function (e) {
            e.preventDefault();
            var url = $(this).data('url');
            copyText(url, this, $(this).html());
        });

        $('#ammBtnSyncExplorer').on('click', function () {
            var $btn = $(this);
            var origHtml = $btn.html();
            $btn.prop('disabled', true).html('<span class="spinner is-active" style="float:none;margin:0 6px 0 0;"></span>' + (i18n.syncing_repairing || 'Syncing...'));

            $.post(ajaxUrl, {
                action: 'antilmm_sync_cloud_explorer',
                security: cfg.nonce || ''
            }).done(function (res) {
                if (res && res.success) {
                    var msg = (res.data && res.data.message) ? res.data.message : 'Resync complete.';
                    $('#ammSyncResultNotice').remove();
                    var $notice = $('<div id="ammSyncResultNotice" class="notice notice-success is-dismissible" style="margin:12px 0;"><p></p></div>');
                    $notice.find('p').text(msg);
                    $wrap.prepend($notice);
                    $btn.html(origHtml);
                    setTimeout(function () {
                        window.location.reload();
                    }, 1200);
                } else {
                    $btn.prop('disabled', false).html(origHtml);
                    if (res && res.data && res.data.need_auth) {
                        $('#ammAuthModal').css('display', 'flex');
                    } else {
                        alert((res && res.data && res.data.message) ? res.data.message : 'Sync failed.');
                    }
                }
            }).fail(function () {
                $btn.prop('disabled', false).html(origHtml);
                alert(i18n.server_comm_err || 'Server communication error.');
            });
        });

        $(document).on('click', '.amm-btn-import-lib', function (e) {
            e.preventDefault();
            var $btn = $(this);
            var driveId = $btn.data('drive-id');
            if (!driveId) return;

            $btn.prop('disabled', true);
            $.post(ajaxUrl, {
                action: 'antilmm_import_to_library',
                drive_id: driveId,
                security: cfg.nonce || ''
            }).done(function (res) {
                if (res && res.success) {
                    window.location.reload();
                } else {
                    $btn.prop('disabled', false);
                    alert((res && res.data && res.data.message) ? res.data.message : 'Import failed.');
                }
            }).fail(function () {
                $btn.prop('disabled', false);
                alert(i18n.server_comm_err || 'Server communication error.');
            });
        });

        $(document).on('click', '.amm-btn-delete-drive', function (e) {
            e.preventDefault();
            var driveId = $(this).data('drive-id');
            var name = $(this).data('name') || driveId;
            if (!driveId) return;
            pendingDeleteIds = [driveId];
            $('#ammDeleteFileName').text(name);
            $('#ammDeleteModal').css('display', 'flex');
        });

        $('#ammBtnDeleteSelected').on('click', function () {
            var ids = updateBulkState();
            if (!ids.length) {
                alert(i18n.select_to_delete || 'Please select at least one file to delete.');
                return;
            }
            var confirmMsg = (i18n.confirm_bulk_delete || 'Delete %d selected files?').replace('%d', ids.length);
            if (!window.confirm(confirmMsg)) {
                return;
            }
            pendingDeleteIds = ids;
            $('#ammDeleteFileName').text(ids.length + ' selected files');
            $('#ammDeleteModal').css('display', 'flex');
        });

        $('#ammBtnCancelDelete').on('click', function () {
            pendingDeleteIds = [];
            $('#ammDeleteModal').hide();
        });

        $('#ammBtnConfirmDelete').on('click', function () {
            if (!pendingDeleteIds.length) {
                $('#ammDeleteModal').hide();
                return;
            }
            var $btn = $(this);
            var origHtml = $btn.html();
            $btn.prop('disabled', true).text('Deleting...');

            var queue = pendingDeleteIds.slice();
            function deleteNext() {
                if (!queue.length) {
                    $btn.prop('disabled', false).html(origHtml);
                    $('#ammDeleteModal').hide();
                    pendingDeleteIds = [];
                    updateBulkState();
                    return;
                }
                var id = queue.shift();
                $.post(ajaxUrl, {
                    action: 'antilmm_delete_cloud_file',
                    drive_id: id,
                    security: cfg.nonce || ''
                }).always(function (res) {
                    if (res && res.success) {
                        $('#amm-card-' + id + ', #amm-row-' + id).fadeOut(200, function () {
                            $(this).remove();
                        });
                    }
                    deleteNext();
                });
            }
            deleteNext();
        });

        $('#ammBtnModalAuthDrive').on('click', function () {
            startGoogleDriveConnect($(this), function () {
                $('#ammAuthModal').hide();
                window.location.reload();
            });
        });

        $('#ammBtnCloseAuthModal').on('click', function () {
            $('#ammAuthModal').hide();
        });
    }

    function initMigrator() {
        var $root = $('#antilmmMigrationRoot');
        if (!$root.length) return;

        var isRunning = false;
        var isPaused = false;
        var initialPending = parseInt($root.data('pending') || '0', 10) || 0;
        var processedCount = 0;

        function appendLog(msg, type) {
            var $console = $('#ammLogConsole');
            if (!$console.length) return;
            var color = '#e2e8f0';
            if (type === 'error') color = '#fca5a5';
            if (type === 'success') color = '#86efac';
            if (type === 'warn') color = '#fcd34d';

            var time = new Date().toLocaleTimeString();
            var $line = $('<div>').css({ color: color }).text('[' + time + '] ' + msg);
            $console.append($line);
            $console.scrollTop($console[0].scrollHeight);
        }

        $('#ammLogClearBtn').on('click', function () {
            $('#ammLogConsole').empty();
        });

        $('#ammBtnRecalculateStorage').on('click', function () {
            var $btn = $(this);
            $btn.prop('disabled', true).text(i18n.checking_disk || 'Checking disk...');
            $.post(ajaxUrl, {
                action: 'antilmm_recalculate_storage',
                security: cfg.nonce || ''
            }).done(function (res) {
                $btn.prop('disabled', false).text(i18n.check_live_space || 'Check Live Space');
                if (res && res.success && res.data) {
                    var d = res.data;
                    $('#ammStorageSavedVal').text(d.formatted_saved || '0 B');
                    $('#ammStorageSavedPercent').text((d.saved_percent || 0) + '%');
                    $('#ammStorageCurrentVal').text(d.formatted_current || '0 B');
                    $('#ammStorageInitialVal').text(d.formatted_initial || '0 B');
                    if (d.saved_bytes > 0) {
                        $('#ammStorageInitialWrap').show();
                    }
                }
            }).fail(function () {
                $btn.prop('disabled', false).text(i18n.check_live_space || 'Check Live Space');
            });
        });

        function refreshStats(cb) {
            $.post(ajaxUrl, {
                action: 'antilmm_get_migration_stats',
                security: cfg.nonce || ''
            }).done(function (res) {
                if (res && res.success && res.data) {
                    var d = res.data;
                    $('#ammStatTotal').text(d.total);
                    $('#ammStatOffloaded').text(d.offloaded);
                    $('#ammStatPending').text(d.pending);
                    if (parseInt(d.pending, 10) <= 0) {
                        $('#ammStartMigrateBtn').prop('disabled', true);
                        $('#ammCompleteBox').show();
                    } else {
                        $('#ammStartMigrateBtn').prop('disabled', false);
                        $('#ammCompleteBox').hide();
                    }
                    if (cb) cb(d);
                }
            });
        }

        $('#ammRefreshStatsBtn').on('click', function () {
            var $btn = $(this);
            $btn.prop('disabled', true).text(i18n.checking_counts || 'Checking...');
            refreshStats(function () {
                $btn.prop('disabled', false).text(i18n.refresh_counts || 'Refresh Counts');
            });
        });

        $('#ammResetSkippedBtn').on('click', function () {
            var $btn = $(this);
            $btn.prop('disabled', true);
            $.post(ajaxUrl, {
                action: 'antilmm_reset_migration_skipped',
                security: cfg.nonce || ''
            }).done(function (res) {
                $btn.prop('disabled', false);
                if (res && res.success) {
                    appendLog((res.data && res.data.message) || 'Reset skipped items.', 'warn');
                    refreshStats();
                }
            }).fail(function () {
                $btn.prop('disabled', false);
            });
        });

        function runNextBatch() {
            if (!isRunning || isPaused) return;

            var batchSize = parseInt($('#ammBatchSizeSelect').val() || '1', 10) || 1;
            var deleteLocal = $('#ammDeleteLocalCheckbox').is(':checked') ? 1 : 0;

            $('#ammProgressStatusText').text(i18n.uploading_batch || 'Uploading batch to Google Drive...');

            $.post(ajaxUrl, {
                action: 'antilmm_process_migration_batch',
                batch_size: batchSize,
                delete_local: deleteLocal,
                security: cfg.nonce || ''
            }).done(function (res) {
                if (!res || !res.success) {
                    isRunning = false;
                    $('#ammStartMigrateBtn').prop('disabled', false);
                    $('#ammPauseMigrateBtn').addClass('amm-btn-hidden');
                    appendLog((res && res.data && res.data.message) || 'Batch error.', 'error');
                    return;
                }

                var d = res.data || {};
                if (Array.isArray(d.logs)) {
                    d.logs.forEach(function (entry) {
                        appendLog(entry.message || entry, entry.type || 'info');
                    });
                }
                if (d.current_file) {
                    $('#ammCurrentFileLabel').text(d.current_file);
                }
                if (typeof d.processed === 'number') {
                    processedCount += d.processed;
                }
                if (d.stats) {
                    $('#ammStatTotal').text(d.stats.total);
                    $('#ammStatOffloaded').text(d.stats.offloaded);
                    $('#ammStatPending').text(d.stats.pending);
                }

                var totalGoal = initialPending > 0 ? initialPending : (processedCount + (d.remaining || 0));
                var pct = totalGoal > 0 ? Math.min(100, Math.round((processedCount / totalGoal) * 100)) : 100;
                $('#ammProgressPercent').text(pct + '%');
                $('#ammProgressCounter').text(processedCount + ' / ' + totalGoal);
                $('#ammProgressBarFill').css('width', pct + '%');

                if (d.done || (d.stats && parseInt(d.stats.pending, 10) <= 0)) {
                    isRunning = false;
                    $('#ammPauseMigrateBtn').addClass('amm-btn-hidden');
                    $('#ammStartMigrateBtn').prop('disabled', true);
                    $('#ammProgressStatusText').text(i18n.migration_complete || 'Migration complete!');
                    $('#ammCurrentFileLabel').text(i18n.all_securely_stored || 'All files stored in Google Drive.');
                    $('#ammCompleteBox').show();
                    appendLog(i18n.all_saved_cloud || 'All media files are now in Google Drive.', 'success');
                } else {
                    setTimeout(runNextBatch, 250);
                }
            }).fail(function () {
                isRunning = false;
                $('#ammStartMigrateBtn').prop('disabled', false);
                $('#ammPauseMigrateBtn').addClass('amm-btn-hidden');
                appendLog(i18n.server_comm_err || 'Server communication error.', 'error');
            });
        }

        $('#ammStartMigrateBtn').on('click', function () {
            isRunning = true;
            isPaused = false;
            $('#ammProgressBox').show();
            $('#ammStartMigrateBtn').prop('disabled', true);
            $('#ammPauseMigrateBtn').removeClass('amm-btn-hidden');
            runNextBatch();
        });

        $('#ammPauseMigrateBtn').on('click', function () {
            isPaused = true;
            isRunning = false;
            $(this).addClass('amm-btn-hidden');
            $('#ammStartMigrateBtn').prop('disabled', false).text(i18n.resume_migration || 'Resume Migration');
            appendLog(i18n.paused_by_user || 'Paused by user.', 'warn');
        });
    }

    $(function () {
        initSettingsTab();
        initCloudExplorer();
        initMigrator();
    });

})(jQuery, window, document);
