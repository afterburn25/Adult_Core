(function () {
    'use strict';

    var root = document.querySelector('[data-theme-shell-preview]');
    if (!root) return;
    var frame = root.querySelector('[data-theme-page-canvas]');
    var viewport = root.querySelector('[data-theme-page-canvas-viewport]');
    var scaleBox = root.querySelector('[data-theme-page-canvas-scale]');
    var status = root.querySelector('[data-shell-preview-status]');
    var preview = root.querySelector('[data-studio-preview]');
    var devices = Array.from(root.querySelectorAll('[data-studio-device]'));
    var device = 'desktop';

    function fit() {
        if (!frame || !viewport || !scaleBox) return;
        var widths = { desktop: 1280, tablet: 820, mobile: 390 };
        var width = widths[device];
        frame.width = String(width);
        var available = Math.max(1, viewport.clientWidth - 24);
        var ratio = Math.min(1, available / width);
        scaleBox.style.width = width + 'px';
        scaleBox.style.height = Math.round(Number(frame.height) * ratio) + 'px';
        frame.style.transform = 'scale(' + ratio + ')';
        frame.style.transformOrigin = 'top left';
    }

    devices.forEach(function (button) {
        button.addEventListener('click', function () {
            var requested = button.getAttribute('data-studio-device');
            if (!['desktop', 'tablet', 'mobile'].includes(requested)) return;
            device = requested;
            root.setAttribute('data-canvas-device', device);
            devices.forEach(function (candidate) {
                var current = candidate === button;
                candidate.classList.toggle('is-current', current);
                candidate.setAttribute('aria-pressed', current ? 'true' : 'false');
            });
            fit();
            if (status) status.textContent = device.charAt(0).toUpperCase() + device.slice(1) + ' shell preview loaded.';
        });
    });

    var picker = root.querySelector('[data-studio-page-picker]');
    if (picker) picker.addEventListener('change', function () { picker.form.submit(); });
    if (preview) preview.addEventListener('click', function () {
        var open = root.classList.toggle('is-preview-mode');
        preview.setAttribute('aria-pressed', open ? 'true' : 'false');
        preview.textContent = open ? 'Return to studio' : 'Preview page';
        window.requestAnimationFrame(fit);
        if (status) status.textContent = open ? 'Private inert full-page shell preview opened.' : 'Returned to the shell workspace.';
    });
    if (frame) frame.addEventListener('load', fit);
    window.addEventListener('resize', fit);
    fit();
}());
