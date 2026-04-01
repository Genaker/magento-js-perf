/**
 * Genaker_MagentoJsPerf — RequireJS overrides
 *
 * mage/apply/main  → idle-scheduled version (reduces TBT on component-heavy pages)
 * ko               → idle-scheduled applyBindings for global scans (reduces TBT from KO boot)
 *
 * Escape hatches (set before RequireJS loads, e.g. inline in <head>):
 *   window.gphpDeferMageApply      = false  → disables mage/apply/main patch
 *   window.gphpDeferKoApplyBindings = false  → disables ko.applyBindings patch
 */
var config = {
    map: {
        '*': {
            'mage/apply/main': 'Genaker_MagentoJsPerf/js/mage-apply-main-perf',
            'ko':              'Genaker_MagentoJsPerf/js/ko-apply-bindings-patch'
        }
    }
};
