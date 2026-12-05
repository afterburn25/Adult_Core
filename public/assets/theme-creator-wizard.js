(function () {
    'use strict';

    var root = document.querySelector('[data-creator-wizard]');
    if (!root) return;

    function clamp(value, minimum, maximum) {
        return Math.max(minimum, Math.min(maximum, Number(value) || 0));
    }

    function position(image, x, y, scale, visible, opacity, brightness, contrast) {
        if (!image) return;
        image.style.left = clamp(50 + x / 2, 0, 100) + '%';
        image.style.top = clamp(50 + y / 2, 0, 100) + '%';
        image.style.transform = 'translate(-50%, -50%) scale(' + clamp(scale / 100, 0.1, 3) + ')';
        image.style.opacity = visible ? String(clamp(opacity / 100, 0, 1)) : '0';
        image.style.filter = 'brightness(' + clamp(brightness, 0, 200) + '%) contrast(' + clamp(contrast, 0, 200) + '%)';
    }

    root.querySelectorAll('[data-wizard-adjustment]').forEach(function (card) {
        var device = card.querySelector('[data-wizard-device]');
        var image = card.querySelector('[data-wizard-image]');
        function field(suffix) {
            return card.querySelector('[name$="[' + suffix + ']"]');
        }
        function refresh() {
            var breakpoint = device.value;
            position(image, field(breakpoint + '_x').value, field(breakpoint + '_y').value,
                field(breakpoint + '_scale').value, field(breakpoint + '_visible').value === '1',
                field('opacity').value, field('brightness').value, field('contrast').value);
            card.querySelectorAll('[data-wizard-breakpoint]').forEach(function (fieldset) {
                fieldset.classList.toggle('is-previewed', fieldset.getAttribute('data-wizard-breakpoint') === breakpoint);
            });
        }
        card.addEventListener('input', refresh);
        card.addEventListener('change', refresh);
        refresh();
    });

    root.querySelectorAll('[data-wizard-static-preview]').forEach(function (card) {
        position(card.querySelector('[data-wizard-image]'), Number(card.dataset.x), Number(card.dataset.y),
            Number(card.dataset.scale), card.dataset.visible === '1', Number(card.dataset.opacity),
            Number(card.dataset.brightness), Number(card.dataset.contrast));
    });
}());
