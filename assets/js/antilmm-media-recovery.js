/**
 * Antil Media Manager - Media Library Thumbnail Recovery
 * Version: 1.0.2.4
 */
(function () {
    'use strict';

    function recoverThumbnails() {
        var imgs = document.querySelectorAll('.attachments-browser img, .attachment-preview img, .media-frame img');
        imgs.forEach(function (img) {
            if (img.dataset.antilmmChecked) return;
            if (!img.src || img.src.indexOf('/antilmm-media/') === -1) return;
            img.dataset.antilmmChecked = '1';

            if (img.complete && img.naturalWidth === 0) {
                var cleanSrc = img.src.split('?')[0];
                img.src = cleanSrc + '?v=' + Date.now();
            } else {
                img.addEventListener('error', function () {
                    if (!this.dataset.antilmmRetried) {
                        this.dataset.antilmmRetried = '1';
                        var self = this;
                        setTimeout(function () {
                            self.src = self.src.split('?')[0] + '?v=' + Date.now();
                        }, 1500);
                    }
                });
            }
        });
    }

    setInterval(recoverThumbnails, 2000);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', recoverThumbnails);
    } else {
        recoverThumbnails();
    }
})();
