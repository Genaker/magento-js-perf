/**
 * Drop-in replacement for mage/apply/main — idle-scheduled component initialization.
 *
 * Stock Magento queues every component init with setTimeout(fn, 0). On pages with
 * 30–60 components this creates 30–60 consecutive main-thread tasks that block
 * user interaction and inflate Total Blocking Time (TBT) in Lighthouse.
 *
 * This module replaces that scheduling with requestIdleCallback(fn, { timeout: 2000 }),
 * which tells the browser to run each init during idle periods rather than all at once.
 * The browser interleaves component init with rendering frames and input handling,
 * keeping individual long tasks under the 50 ms TBT threshold.
 *
 * Falls back to setTimeout(fn, 0) on browsers without requestIdleCallback (Safari < 16).
 *
 * Escape hatch: set window.gphpDeferMageApply = false in an inline <head> script
 * to bypass this module and use the original mage/apply/main instead.
 *
 * @see https://github.com/Genaker/magento-js-perf
 * @see vendor/magento/module-theme/view/frontend/web/js/apply/main.js (original)
 */
define([
    'underscore',
    'jquery',
    'mage/apply/scripts'
], function (_, $, processScripts) {
    'use strict';

    if (typeof window !== 'undefined' && window.gphpDeferMageApply === false) {
        return null;
    }

    var dataAttr    = 'data-mage-init',
        nodeSelector = '[' + dataAttr + ']';

    var schedule = typeof requestIdleCallback !== 'undefined'
        ? function (fn) { requestIdleCallback(fn, { timeout: 2000 }); }
        : function (fn) { setTimeout(fn, 0); };

    function init(el, config, component) {
        require([component], function (fn) {
            var $el;

            if (typeof fn === 'object') {
                fn = fn[component].bind(fn);
            }

            if (_.isFunction(fn)) {
                fn = fn.bind(null, config, el);
            } else {
                $el = $(el);

                if ($el[component]) {
                    fn = $el[component].bind($el, config); // eslint-disable-line jquery-no-bind-unbind
                }
            }

            schedule(fn);
        }, function (error) {
            if ('console' in window && typeof window.console.error === 'function') {
                console.error(error);
            }

            return true;
        });
    }

    function getData(el) {
        var data = el.getAttribute(dataAttr);

        el.removeAttribute(dataAttr);

        return {
            el: el,
            data: JSON.parse(data)
        };
    }

    return {
        apply: function (context) {
            var virtuals = processScripts(!context ? document : context),
                nodes    = document.querySelectorAll(nodeSelector);

            _.toArray(nodes)
                .map(getData)
                .concat(virtuals)
                .forEach(function (itemContainer) {
                    var element = itemContainer.el;

                    _.each(itemContainer.data, function (obj, key) {
                        if (obj.mixins) {
                            require(obj.mixins, function () { //eslint-disable-line max-nested-callbacks
                                var i, len;

                                for (i = 0, len = arguments.length; i < len; i++) {
                                    $.extend(
                                        true,
                                        itemContainer.data[key],
                                        arguments[i](itemContainer.data[key], element)
                                    );
                                }

                                delete obj.mixins;
                                init.call(null, element, obj, key);
                            });
                        } else {
                            init.call(null, element, obj, key);
                        }
                    });
                });
        },

        applyFor: init
    };
});
