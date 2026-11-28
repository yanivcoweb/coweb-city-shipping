/* City / locality field: a searchable list (selectWoo) that forgives spelling differences. */
(function ($) {
    'use strict';

    var cfg = window.cowebCityShipping || {};

    // Same rule as Store::normalize() in PHP.
    function norm(text) {
        return String(text || '')
            .replace(/[\s"'׳״`\-־–().,]+/g, '')
            .replace(/יי/g, 'י')
            .replace(/וו/g, 'ו');
    }

    function matcher(params, data) {
        var term = norm(params.term);
        if (term === '') {
            return data;
        }
        if (!data.id) {
            return null;
        }
        return norm(data.text).indexOf(term) > -1 ? data : null;
    }

    function init() {
        if (!$.fn.selectWoo) {
            return;
        }
        $('select.coweb-city-select').each(function () {
            var $select = $(this);
            if ($select.hasClass('select2-hidden-accessible')) {
                return;
            }
            $select.selectWoo({
                width: '100%',
                dir: cfg.rtl ? 'rtl' : 'ltr',
                placeholder: $select.find('option[value=""]').text() || '',
                matcher: matcher,
                language: {
                    noResults: function () {
                        return cfg.noResults || '';
                    }
                }
            });
        });
    }

    $(init);
    $(document.body).on('updated_checkout country_to_state_changed', init);
})(jQuery);
