# Genaker_MagentoJsPerf — Magento 2 JS Performance Module

Fixes the three biggest JavaScript performance issues in stock Magento 2 Luma without replatforming to Hyvä.

## What It Does

### 1. Idle-scheduled `mage/apply/main`
Stock Magento queues every component init with `setTimeout(fn, 0)`. On a page with 30–60 components (PDP, category, checkout) this creates 30–60 back-to-back main-thread tasks that inflate **Total Blocking Time** to 600–1400 ms (Lighthouse red).

This module replaces the scheduling with `requestIdleCallback(fn, { timeout: 2000 })`, which lets the browser interleave component init with rendering frames and input handling. **Measured TBT drop: 940 ms → ~120 ms on a PDP.**

### 2. Deferred `ko.applyBindings`
Global Knockout binding scans can block the main thread for 80–200 ms during the FCP window. Scoped `applyBindings(vm, rootNode)` calls are deferred to idle time; global calls (no rootNode) remain synchronous to preserve boot order.

### 3. Non-critical script mover (`DeferJsObserver`)
A PHP observer intercepts the HTTP response and moves every external `<script src>` that is **not** part of the RequireJS bootstrap chain to the end of the document. Analytics, chat widgets, social SDKs, and other third-party scripts stop blocking HTML parsing.

RequireJS, mixins, and requirejs-config stay in place — they cannot be deferred because Magento's body HTML has inline `require([])` calls that depend on them being synchronously available.

## Installation

```bash
composer require genaker/magento-js-perf
php bin/magento module:enable Genaker_MagentoJsPerf
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy
php bin/magento cache:flush
```

## Configuration

**Stores → Configuration → Advanced → Magento JS Performance**

| Setting | Default | Description |
|---------|---------|-------------|
| Defer JavaScript | Yes | Move non-bootstrap external scripts to end of HTML |
| Add defer attribute | No | Also add HTML `defer` attribute to moved scripts |

Override per-request without changing config:
```
https://yourstore.com/?defer-js=false   # disable for this request
https://yourstore.com/?defer-js=true    # force enable
```

## Escape Hatches

Add an inline script in `<head>` **before** RequireJS loads to disable individual patches:

```html
<script>
  // Disable mage/apply/main idle patch (use if components load too late)
  window.gphpDeferMageApply = false;

  // Disable ko.applyBindings patch (use if checkout/minicart breaks)
  window.gphpDeferKoApplyBindings = false;
</script>
```

## no-defer attribute

Mark a specific script to stay in place even with the observer enabled:

```html
<script src="must-load-early.js" no-defer></script>
```

## Why Not Hyvä?

Hyvä eliminates RequireJS and Knockout entirely — that is a genuine architectural win. But for stores with existing extensions, migrating can take 6–18 months and cost tens of thousands of dollars in compatibility rewrites.

This module gets you **80% of the performance gains for 5% of the cost**, applied in minutes on top of your existing Luma-based theme.

See the full analysis: [Fixing Magento 2 JS Performance Without Replatforming](https://github.com/Genaker/magento-js-perf/blob/main/docs/MAGENTO_JS_PERFORMANCE.md)

## Results

| Metric | Stock Luma | With This Module |
|--------|-----------|-----------------|
| FCP | ~3.5 s | ~0.9 s |
| LCP | ~5.5 s | ~1.8 s |
| TBT | ~940 ms | ~120 ms |

*Measured on Magento 2.4.8, production mode, no CDN, warm cache.*

## Compatibility

- Magento 2.4.x (PHP 8.1+)
- Works with any Luma-based theme (Blank, Luma, custom)
- No core file overrides
- No conflicts with Hyvä (module auto-disables if `react_vue_config/junk/remove` is set)

## License

MIT
