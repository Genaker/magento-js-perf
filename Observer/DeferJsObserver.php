<?php
declare(strict_types=1);

namespace Genaker\MagentoJsPerf\Observer;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Moves external (src) non-bootstrap script tags to the end of the HTML.
 * Inline scripts are never moved — moving them breaks require.config() order
 * and module path resolution.
 *
 * Bootstrap scripts (RequireJS, mixins, requirejs-config) stay in place because
 * Magento has dozens of inline require([]) calls throughout the body HTML that
 * depend on RequireJS being available synchronously.
 *
 * @see https://github.com/Genaker/magento-js-perf
 */
class DeferJsObserver implements ObserverInterface
{
    public const XML_PATH_DEFER_JS           = 'genaker_magento_js_perf/js/defer_js';
    public const XML_PATH_DEFER_NON_CRITICAL = 'genaker_magento_js_perf/js/defer_non_critical';

    public function __construct(
        private readonly State $state,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            if ($this->state->getAreaCode() !== Area::AREA_FRONTEND) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        /** @var HttpResponse|null $response */
        $response = $observer->getEvent()->getData('response');
        if (!$response instanceof HttpResponse) {
            return;
        }

        // Skip non-HTML responses (AJAX, JSON, XML) — no script tags to move.
        $contentType = $response->getHeader('Content-Type');
        if ($contentType && !str_contains((string) $contentType->getFieldValue(), 'text/html')) {
            return;
        }

        $html = $response->getBody();
        if ($html === '') {
            return;
        }

        /** @var RequestInterface|null $request */
        $request = $observer->getEvent()->getData('request');
        if (!$this->shouldDeferJs($request)) {
            return;
        }

        if ($this->shouldSkipDeferForReactVueConfig()) {
            return;
        }

        if (stripos($html, '<script') === false) {
            return;
        }

        $pattern = '@(?:<script type="text/javascript"|<script)(?![^>]*no-defer)(.*)</script>@msU';
        $deferNonCritical = $this->scopeConfig->isSetFlag(
            self::XML_PATH_DEFER_NON_CRITICAL,
            ScopeInterface::SCOPE_STORE
        );
        $toAppend = [];
        $html = (string) preg_replace_callback(
            $pattern,
            function (array $m) use ($deferNonCritical, &$toAppend): string {
                $tag = $m[0];
                if (!$this->isExternalScriptTag($tag)) {
                    return $tag;
                }
                if ($this->shouldKeepBootstrapScriptInPlace($tag)) {
                    return $tag;
                }
                $toAppend[] = $this->maybeDeferNonCriticalExternalScript($tag, $deferNonCritical);

                return '';
            },
            $html
        );

        if ($toAppend === []) {
            return;
        }
        $html .= implode('', $toAppend);
        $response->setBody($html);
    }

    /**
     * Upstream: when react_vue_config/junk/remove is set, skip script reordering.
     * Compatibility with Genaker ReactMagento2.
     */
    private function shouldSkipDeferForReactVueConfig(): bool
    {
        $v = $this->scopeConfig->getValue('react_vue_config/junk/remove', ScopeInterface::SCOPE_STORE);

        return $v !== null && $v !== '' && (bool) $v;
    }

    private function isExternalScriptTag(string $scriptTag): bool
    {
        return (bool) preg_match('/\bsrc\s*=/i', $scriptTag);
    }

    private function shouldKeepBootstrapScriptInPlace(string $scriptTag): bool
    {
        if (!preg_match('/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $scriptTag, $srcMatch)) {
            return false;
        }
        $raw = $srcMatch[2];
        $path = strtolower((string) (parse_url($raw, PHP_URL_PATH) ?: ''));
        if ($path === '') {
            $path = strtolower($raw);
        }

        return $this->isCriticalMagentoScriptPath($path);
    }

    private function maybeDeferNonCriticalExternalScript(string $scriptTag, bool $deferNonCritical): string
    {
        if (!$deferNonCritical) {
            return $scriptTag;
        }
        if (!preg_match('/^<script\b([^>]*)>/is', $scriptTag, $m)) {
            return $scriptTag;
        }
        $attrs = $m[1];
        if (!preg_match('/\bsrc\s*=/i', $attrs)) {
            return $scriptTag;
        }
        if (preg_match('/\bno-defer\b/i', $attrs)) {
            return $scriptTag;
        }
        if (preg_match('/\b(?:defer|async)\b/i', $attrs)) {
            return $scriptTag;
        }
        if (preg_match('/type\s*=\s*["\']module["\']/i', $attrs)) {
            return $scriptTag;
        }
        if (!preg_match('/\bsrc\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $srcMatch)) {
            return $scriptTag;
        }
        $srcPath = strtolower((string) (parse_url($srcMatch[2], PHP_URL_PATH) ?: $srcMatch[2]));
        if ($this->isCriticalMagentoScriptPath($srcPath)) {
            return $scriptTag;
        }

        return (string) preg_replace('/^<script\b/i', '<script defer', $scriptTag, 1);
    }

    /**
     * RequireJS bootstrap — never move, never defer.
     * These must execute synchronously in place because Magento's body HTML contains
     * inline require([]) calls that depend on RequireJS being a live function.
     */
    private function isCriticalMagentoScriptPath(string $path): bool
    {
        if ($path === '') {
            return true;
        }
        $critical = [
            'requirejs/require',
            'mage/requirejs/mixins',
            'mage/requirejs/static',
            'requirejs-min-resolver',
            'requirejs-config',
        ];
        foreach ($critical as $needle) {
            if (str_contains($path, $needle)) {
                return true;
            }
        }
        if (preg_match('#/bundle\d+(?:\.min)?\.js(\?|$)#', $path)) {
            return true;
        }
        if (preg_match('#/(?:require|requirejs)(?:\.min)?\.js(\?|$)#', $path)) {
            return true;
        }

        return false;
    }

    /**
     * GET ?defer-js=true|false overrides store config.
     * Unset config defaults to enabled (safe default for performance).
     */
    private function shouldDeferJs(?RequestInterface $request): bool
    {
        if ($request !== null) {
            $param = $request->getParam('defer-js');
            if ($param === 'false') {
                return false;
            }
            if ($param === 'true') {
                return true;
            }
        }

        $configValue = $this->scopeConfig->getValue(
            self::XML_PATH_DEFER_JS,
            ScopeInterface::SCOPE_STORE
        );

        return $configValue === null || $configValue === '' ? true : (bool) $configValue;
    }
}
