define(['mage/translate'], function ($t) {
    'use strict';
    return function (config, element) {
        var choices = element.querySelectorAll('input[name="searches[]"]'),
            prepare = element.querySelector('[data-prepare]'),
            counter = element.querySelector('[data-selection-count]'),
            form = element.querySelector('[data-review-form]'),
            dirty = false,
            submitting = false;

        function updateSelection() {
            var count = Array.prototype.filter.call(choices, function (choice) { return choice.checked; }).length;
            if (counter) { counter.textContent = $t('%1 of 5 searches selected').replace('%1', count); }
            if (prepare) { prepare.disabled = count !== 5; }
        }
        Array.prototype.forEach.call(choices, function (choice) { choice.addEventListener('change', updateSelection); });
        updateSelection();
        if (form) {
            form.addEventListener('change', function () { dirty = true; });
            form.addEventListener('submit', function (event) {
                var button = event.submitter, processing = form.querySelector('[data-processing]');
                if (submitting) { event.preventDefault(); return; }
                if (button && ['apply', 'restore'].indexOf(button.value) !== -1 && !form.querySelector('input[name="confirm"]:checked')) {
                    event.preventDefault();
                    form.querySelector('input[name="confirm"]').focus();
                    return;
                }
                dirty = false;
                submitting = true;
                if (processing) { processing.hidden = false; }
                form.setAttribute('aria-busy', 'true');
            });
            window.addEventListener('beforeunload', function (event) {
                if (dirty) { event.preventDefault(); event.returnValue = ''; }
            });
            window.addEventListener('pageshow', function () {
                submitting = false;
                form.removeAttribute('aria-busy');
                var processing = form.querySelector('[data-processing]');
                if (processing) { processing.hidden = true; }
            });
        }
    };
});
