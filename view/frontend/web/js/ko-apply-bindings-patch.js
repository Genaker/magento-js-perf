/**
 * Defers ko.applyBindings for scoped subtree roots to idle time.
 *
 * Stock Magento calls ko.applyBindings() synchronously in the RequireJS boot chain.
 * On pages with a minicart, customer section, and product swatches, a global scan
 * can block the main thread for 80–200 ms — squarely inside the FCP/LCP window.
 *
 * This module wraps ko.applyBindings:
 *   - Calls with no rootNode (global document scan): run synchronously.
 *     These are the initial app-shell bindings and must stay in order.
 *   - Calls with a rootNode (scoped widget/component): defer to requestIdleCallback.
 *     These can safely run after paint without affecting visible content.
 *
 * Falls back to setTimeout(fn, 0) on browsers without requestIdleCallback (Safari < 16).
 *
 * Escape hatch: set window.gphpDeferKoApplyBindings = false in an inline <head> script
 * to bypass this patch entirely. Use this if checkout or minicart breaks.
 *
 * @see https://github.com/Genaker/magento-js-perf
 */
define(['ko'], function (ko) {
    'use strict';

    if (typeof window !== 'undefined' && window.gphpDeferKoApplyBindings === false) {
        return ko;
    }

    var original = ko.applyBindings;

    var schedule = typeof requestIdleCallback !== 'undefined'
        ? function (fn) { requestIdleCallback(fn, { timeout: 2000 }); }
        : function (fn) { setTimeout(fn, 0); };

    ko.applyBindings = function (viewModelOrBindingContext, rootNode) {
        // No rootNode = global document scan; keep synchronous (app shell init order matters).
        if (!rootNode) {
            return original.call(ko, viewModelOrBindingContext, rootNode);
        }

        // Scoped binding: defer to idle so the browser can paint first.
        schedule(function () {
            original.call(ko, viewModelOrBindingContext, rootNode);
        });
    };

    return ko;
});
