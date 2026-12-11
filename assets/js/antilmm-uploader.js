/**
 * Antil Media Manager - Universal Media Uploader & Confirm Preview Modal
 * Version: 1.0.2.5
 */
(function (window, document) {
    'use strict';

    var currentModalContext = null;

    function getData() {
        return window.antilmmUploaderData || {};
    }

    function ensureGoogleGsi(callback) {
        if (window.google && window.google.accounts && window.google.accounts.oauth2) {
            if (callback) callback();
            return;
        }

        var checkCount = 0;
        var checkInterval = setInterval(function () {
            checkCount++;
            if (window.google && window.google.accounts && window.google.accounts.oauth2) {
                clearInterval(checkInterval);
                if (callback) callback();
            } else if (checkCount > 60) {
                clearInterval(checkInterval);
                if (callback) callback();
            }
        }, 100);
    }

    function renderPreviewModal() {
        if (document.getElementById('antilmmUploadPreviewModal')) {
            return;
        }

        var modalHtml =
            '<div id="antilmmUploadPreviewModal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(15,23,42,0.75); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); z-index:99999999; align-items:center; justify-content:center; padding:16px; box-sizing:border-box;">' +
                '<div style="background:#ffffff; border-radius:18px; max-width:440px; width:100%; padding:26px; box-shadow:0 25px 50px -12px rgba(0,0,0,0.35); text-align:center; position:relative; font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif; box-sizing:border-box;">' +
                    '<button type="button" id="antilmmModalCloseX" style="position:absolute; top:16px; right:16px; background:none; border:none; color:#94a3b8; cursor:pointer; font-size:22px; line-height:1; padding:4px;" title="Close">&times;</button>' +
                    '<h3 id="antilmmModalTitle" style="margin:0 0 6px 0; font-size:19px; font-weight:700; color:#0f172a; line-height:1.3;">Confirm Upload</h3>' +
                    '<p id="antilmmModalSubtitle" style="margin:0 0 16px 0; font-size:13px; color:#64748b; line-height:1.4; word-break:break-all; max-height:40px; overflow:hidden;">File selected</p>' +
                    '<div id="antilmmModalPreviewBox" style="margin-bottom:20px; max-height:220px; min-height:140px; overflow:hidden; border-radius:12px; background:#f8fafc; border:1px solid #e2e8f0; display:flex; align-items:center; justify-content:center; padding:10px; box-sizing:border-box;">' +
                        '<img id="antilmmModalPreviewImg" src="" style="max-width:100%; max-height:200px; object-fit:contain; border-radius:8px; display:block;">' +
                    '</div>' +
                    '<div style="display:flex; gap:12px; justify-content:center;">' +
                        '<button type="button" id="antilmmModalCancelBtn" class="antilmm-theme-btn">' +
                            '<span>Cancel</span>' +
                        '</button>' +
                        '<button type="button" id="antilmmModalContinueBtn" class="antilmm-theme-btn">' +
                            '<svg id="antilmmBtnIcon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="stroke:#ffffff !important; fill:none !important; display:inline-block !important; vertical-align:middle !important;"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>' +
                            '<span id="antilmmModalContinueBtnText">Upload</span>' +
                        '</button>' +
                    '</div>' +
                '</div>' +
            '</div>';

        document.body.insertAdjacentHTML('beforeend', modalHtml);
    }

    function getCurrentUserId() {
        var d = getData();
        if (d.user_id) {
            return parseInt(d.user_id, 10) || 0;
        }
        return 0;
    }

    function getActiveSessionToken() {
        var uid = getCurrentUserId();
        if (uid > 0) {
            try {
                var token = sessionStorage.getItem('antilmm_drive_token_uid_' + uid) || localStorage.getItem('antilmm_drive_token_uid_' + uid);
                var exp = parseInt(sessionStorage.getItem('antilmm_drive_token_exp_uid_' + uid) || localStorage.getItem('antilmm_drive_token_exp_uid_' + uid) || '0', 10);
                if (token && exp > Date.now()) {
                    return token;
                }
            } catch (e) {}
        }
        var d = getData();
        return d.existing_token || null;
    }

    function setSessionToken(token, expiresInSec) {
        var duration = (expiresInSec && expiresInSec > 600) ? (expiresInSec - 300) : 3200;
        var expTime = Date.now() + (duration * 1000);
        var uid = getCurrentUserId();
        if (uid > 0) {
            try {
                sessionStorage.setItem('antilmm_drive_token_uid_' + uid, token);
                sessionStorage.setItem('antilmm_drive_token_exp_uid_' + uid, expTime);
                localStorage.setItem('antilmm_drive_token_uid_' + uid, token);
                localStorage.setItem('antilmm_drive_token_exp_uid_' + uid, expTime);
            } catch (e) {}
        }
        var d = getData();
        d.existing_token = token;
    }

    function clearSessionToken() {
        var uid = getCurrentUserId();
        if (uid > 0) {
            try {
                sessionStorage.removeItem('antilmm_drive_token_uid_' + uid);
                sessionStorage.removeItem('antilmm_drive_token_exp_uid_' + uid);
                localStorage.removeItem('antilmm_drive_token_uid_' + uid);
                localStorage.removeItem('antilmm_drive_token_exp_uid_' + uid);
            } catch (e) {}
        }
        var d = getData();
        d.existing_token = '';
    }

    function showPreviewModal(opts) {
        if (!opts) return;
        renderPreviewModal();

        var modal = document.getElementById('antilmmUploadPreviewModal');
        var titleEl = document.getElementById('antilmmModalTitle');
        var subtitleEl = document.getElementById('antilmmModalSubtitle');
        var previewBox = document.getElementById('antilmmModalPreviewBox');
        var continueBtn = document.getElementById('antilmmModalContinueBtn');
        var continueBtnText = document.getElementById('antilmmModalContinueBtnText') || continueBtn.querySelector('span');
        var cancelBtn = document.getElementById('antilmmModalCancelBtn');
        var closeX = document.getElementById('antilmmModalCloseX');

        continueBtn.classList.remove('antilmm-uploading');
        continueBtn.disabled = false;
        if (continueBtnText) continueBtnText.textContent = 'Upload';

        var file = null;
        var isPlupload = false;

        if (opts.uploader && opts.files && opts.files.length) {
            isPlupload = true;
            currentModalContext = {
                uploader: opts.uploader,
                files: opts.files
            };
            file = opts.files[0];
            titleEl.textContent = opts.title || 'Confirm Upload';
        } else if (opts.file) {
            isPlupload = false;
            currentModalContext = {
                file: opts.file,
                onConfirm: opts.onConfirm,
                onCancel: opts.onCancel
            };
            file = opts.file;
            titleEl.textContent = opts.title || 'Confirm Upload';
        }

        if (!file) return;

        var sizeBytes = file.size || 0;
        var sizeFormatted = sizeBytes < 1024 * 1024
            ? Math.round(sizeBytes / 1024) + ' KB'
            : (sizeBytes / (1024 * 1024)).toFixed(2) + ' MB';

        var fileName = file.name || 'File';
        if (isPlupload && opts.files.length > 1) {
            subtitleEl.textContent = opts.files.length + ' files selected (' + fileName + ' + others, ' + sizeFormatted + ')';
        } else {
            subtitleEl.textContent = fileName + ' (' + sizeFormatted + ')';
        }

        var nativeBlob = file;
        if (file.getNative && typeof file.getNative === 'function') {
            nativeBlob = file.getNative();
        } else if (file.getSource && typeof file.getSource === 'function') {
            var src = file.getSource();
            nativeBlob = (src && src.getSource && typeof src.getSource === 'function') ? src.getSource() : src;
        }

        var isImage = /\.(jpe?g|png|gif|webp|bmp|svg)$/i.test(fileName) || (nativeBlob.type && nativeBlob.type.indexOf('image/') === 0);

        if (isImage && (nativeBlob instanceof Blob || (typeof File !== 'undefined' && nativeBlob instanceof File))) {
            var reader = new FileReader();
            reader.onload = function (e) {
                if (previewBox) {
                    previewBox.innerHTML = '';
                    var img = document.createElement('img');
                    img.id = 'antilmmModalPreviewImg';
                    img.src = e.target.result;
                    img.style.cssText = 'max-width:100%; max-height:200px; object-fit:contain; border-radius:8px; display:block;';
                    previewBox.appendChild(img);
                }
                modal.style.display = 'flex';
            };
            reader.readAsDataURL(nativeBlob);
        } else {
            var ext = (fileName.split('.').pop() || 'DOC').toUpperCase();
            var isPdf = (ext === 'PDF');
            var iconColor = isPdf ? '#dc2626' : '#2563eb';
            var iconBg = isPdf ? '#fef2f2' : '#eff6ff';

            if (previewBox) {
                previewBox.innerHTML = '';
                var wrap = document.createElement('div');
                wrap.style.cssText = 'display:flex; flex-direction:column; align-items:center; justify-content:center; padding:20px 16px; width:100%;';

                var iconWrap = document.createElement('div');
                iconWrap.style.cssText = 'width:64px; height:64px; border-radius:18px; background:' + iconBg + '; color:' + iconColor + '; display:flex; align-items:center; justify-content:center; margin-bottom:12px; box-shadow:0 4px 14px rgba(0,0,0,0.06);';
                iconWrap.innerHTML = '<svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>';

                var nameEl = document.createElement('div');
                nameEl.style.cssText = 'font-size:15px; font-weight:700; color:#0f172a; max-width:320px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; margin-bottom:6px;';
                nameEl.textContent = fileName;

                var badges = document.createElement('div');
                badges.style.cssText = 'display:flex; gap:8px; align-items:center; flex-wrap:wrap; justify-content:center;';

                var extBadge = document.createElement('span');
                extBadge.style.cssText = 'background:' + iconColor + '; color:#ffffff; font-size:11px; font-weight:700; padding:3px 9px; border-radius:6px; letter-spacing:0.5px;';
                extBadge.textContent = ext;

                var sizeBadge = document.createElement('span');
                sizeBadge.style.cssText = 'font-size:13px; color:#64748b; font-weight:600;';
                sizeBadge.textContent = sizeFormatted;

                badges.appendChild(extBadge);
                badges.appendChild(sizeBadge);
                wrap.appendChild(iconWrap);
                wrap.appendChild(nameEl);
                wrap.appendChild(badges);
                previewBox.appendChild(wrap);
            }
            modal.style.display = 'flex';
        }

        function closeModal() {
            modal.style.display = 'none';
            if (isPlupload && currentModalContext && currentModalContext.uploader) {
                var up = currentModalContext.uploader;
                var files = currentModalContext.files;
                up.stop();
                if (files && files.length) {
                    for (var i = 0; i < files.length; i++) {
                        var f = files[i];
                        if (f.attachment) {
                            try { f.attachment.destroy(); } catch (e) {}
                        }
                        try { up.removeFile(f); } catch (e) {}
                    }
                }
                try { up.refresh(); } catch (e) {}
            } else if (opts.onCancel) {
                opts.onCancel();
            }
            currentModalContext = null;
        }

        cancelBtn.onclick = closeModal;
        closeX.onclick = closeModal;

        continueBtn.onclick = function (e) {
            e.preventDefault();
            continueBtn.classList.add('antilmm-uploading');
            continueBtn.disabled = true;
            if (continueBtnText) continueBtnText.textContent = 'Uploading...';

            var activeToken = getActiveSessionToken();

            function proceedUpload(token) {
                if (isPlupload) {
                    proceedPlupload(token);
                } else {
                    function doneCallback() {
                        modal.style.display = 'none';
                        continueBtn.classList.remove('antilmm-uploading');
                        continueBtn.disabled = false;
                        if (continueBtnText) continueBtnText.textContent = 'Upload';
                        currentModalContext = null;
                    }

                    if (opts.onConfirm) {
                        opts.onConfirm(token || '', doneCallback);
                    } else {
                        doneCallback();
                    }
                }
            }

            if (activeToken) {
                proceedUpload(activeToken);
                return;
            }

            ensureGoogleGsi(function () {
                var d = getData();
                var clientId = d.client_id ? String(d.client_id).trim() : '';

                if (!clientId || typeof google === 'undefined' || !google.accounts || !google.accounts.oauth2) {
                    proceedUpload('');
                    return;
                }

                try {
                    var tokenClient = google.accounts.oauth2.initTokenClient({
                        client_id: clientId,
                        scope: 'https://www.googleapis.com/auth/drive.file',
                        callback: function (tokenResp) {
                            if (tokenResp && tokenResp.access_token) {
                                var token = tokenResp.access_token;
                                var exp = tokenResp.expires_in ? parseInt(tokenResp.expires_in, 10) : 3600;
                                setSessionToken(token, exp);
                                proceedUpload(token);
                            } else {
                                continueBtn.classList.remove('antilmm-uploading');
                                continueBtn.disabled = false;
                                if (continueBtnText) continueBtnText.textContent = 'Upload';
                            }
                        }
                    });
                    tokenClient.requestAccessToken({ prompt: 'select_account' });
                } catch (err) {
                    proceedUpload('');
                }
            });
        };

        function proceedPlupload(token) {
            if (!currentModalContext || !currentModalContext.uploader) {
                modal.style.display = 'none';
                return;
            }
            var d = getData();
            var uploader = currentModalContext.uploader;
            uploader.settings = uploader.settings || {};
            uploader.settings.multipart_params = uploader.settings.multipart_params || {};
            if (d.nonce) {
                uploader.settings.multipart_params['antilmm_upload_nonce'] = d.nonce;
            }
            if (token) {
                uploader.settings.multipart_params['antilmm_provided_token'] = token;
            }
            uploader._antilmmAuthorized = true;

            setTimeout(function () {
                modal.style.display = 'none';
                uploader.start();
                currentModalContext = null;
            }, 150);
        }
    }

    function attachPluploadInterception(uploader) {
        if (!uploader || uploader._antilmmAttached) return;
        uploader._antilmmAttached = true;

        uploader.bind('FilesAdded', function (up, files) {
            if (up._antilmmAuthorized) {
                return;
            }
            up.stop();
            showPreviewModal({
                uploader: up,
                files: files,
                title: 'Confirm Media Upload'
            });
        });

        uploader.bind('BeforeUpload', function (up) {
            if (!up._antilmmAuthorized) {
                up.stop();
                return false;
            }
        });

        uploader.bind('UploadComplete', function (up) {
            up._antilmmAuthorized = false;
        });

        uploader.bind('Error', function (up, err) {
            up._antilmmAttached = true;
            up._antilmmAuthorized = false;
            if (err && (err.status === 401 || err.code === 401 || (err.message && String(err.message).toLowerCase().indexOf('token') !== -1))) {
                clearSessionToken();
            }
        });
    }

    function setupPluploadHooks() {
        if (typeof window.plupload !== 'undefined' && window.plupload.Uploader) {
            var origInit = window.plupload.Uploader.prototype.init;
            window.plupload.Uploader.prototype.init = function () {
                attachPluploadInterception(this);
                return origInit.apply(this, arguments);
            };
        }
    }

    function setupWpHooks() {
        if (typeof window.wp !== 'undefined' && window.wp.Uploader) {
            var OrigWp = window.wp.Uploader;
            window.wp.Uploader = function (options) {
                var inst = new OrigWp(options);
                if (inst && inst.uploader) {
                    attachPluploadInterception(inst.uploader);
                }
                return inst;
            };
            if (window.jQuery && window.jQuery.extend) {
                window.jQuery.extend(window.wp.Uploader, OrigWp);
            }
            window.wp.Uploader.prototype = OrigWp.prototype;
        }
    }

    window.ANTILMM_Uploader = {
        renderPreviewModal: renderPreviewModal,
        showPreviewModal: showPreviewModal,
        getActiveSessionToken: getActiveSessionToken,
        setSessionToken: setSessionToken,
        clearSessionToken: clearSessionToken,
        init: function (callback) {
            renderPreviewModal();
            if (callback) callback(true);
        }
    };

    setupPluploadHooks();
    setupWpHooks();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            setupPluploadHooks();
            setupWpHooks();
            renderPreviewModal();
        });
    } else {
        setupPluploadHooks();
        setupWpHooks();
        renderPreviewModal();
    }

})(window, document);
