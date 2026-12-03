/**
 * amNext Image Optimizer — Block editor conversion status.
 *
 * While any image used in the post (featured image, core/image, core/gallery,
 * core/cover, core/media-text) is still converting to AVIF/WebP:
 *   - keeps a persistent dismissible warning notice in the editor
 *   - shows a pre-publish panel warning that images may look broken if
 *     published before optimization finishes
 *
 * Non-blocking by design: publishing stays possible (the frontend renders
 * unconverted images as plain JPG). To hard-block publishing instead, call
 * wp.data.dispatch('core/editor').lockPostSaving('amnext-io') while
 * converting.length > 0.
 *
 * Plain JS, no build step. Uses wp.element.createElement (no JSX).
 */
(function (wp) {
    'use strict';

    if (!wp || !wp.plugins || !wp.data || !wp.element || !wp.apiFetch) {
        return;
    }

    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useSelect = wp.data.useSelect;
    var useDispatch = wp.data.useDispatch;
    var registerPlugin = wp.plugins.registerPlugin;

    // WP 6.6 moved PluginPrePublishPanel to wp.editor; older versions have it
    // on wp.editPost.
    var PluginPrePublishPanel =
        (wp.editor && wp.editor.PluginPrePublishPanel) ||
        (wp.editPost && wp.editPost.PluginPrePublishPanel);

    var NOTICE_ID = 'amnext-io-converting';
    var POLL_MS = 10000;

    /**
     * Recursively collect attachment IDs from blocks.
     */
    function collectImageIds(blocks, acc) {
        (blocks || []).forEach(function (block) {
            var attrs = block.attributes || {};

            if (block.name === 'core/image' || block.name === 'core/cover') {
                if (attrs.id) acc.push(attrs.id);
            } else if (block.name === 'core/media-text') {
                if (attrs.mediaId) acc.push(attrs.mediaId);
            } else if (block.name === 'core/gallery') {
                // Modern galleries use inner core/image blocks; legacy ones
                // store attrs.ids.
                (attrs.ids || []).forEach(function (id) {
                    if (id) acc.push(id);
                });
            }

            if (block.innerBlocks && block.innerBlocks.length) {
                collectImageIds(block.innerBlocks, acc);
            }
        });
        return acc;
    }

    function StatusWatcher() {
        var ids = useSelect(function (select) {
            var blockEditor = select('core/block-editor');
            var editor = select('core/editor');

            var acc = collectImageIds(blockEditor ? blockEditor.getBlocks() : [], []);

            var featured = editor ? editor.getEditedPostAttribute('featured_media') : 0;
            if (featured) acc.push(featured);

            return acc.filter(function (v, i, a) {
                return v && a.indexOf(v) === i;
            });
        }, []);

        var idsKey = ids.join(',');

        var state = useState({ converting: [], failed: [] });
        var status = state[0];
        var setStatus = state[1];

        var notices = useDispatch('core/notices');

        // Poll conversion status while anything is converting.
        useEffect(function () {
            var cancelled = false;
            var timer = null;

            function check() {
                if (!idsKey) {
                    setStatus({ converting: [], failed: [] });
                    return;
                }

                wp.apiFetch({ path: '/amnext-io/v1/attachment-status?include=' + idsKey })
                    .then(function (states) {
                        if (cancelled) return;

                        var converting = [];
                        var failed = [];

                        ids.forEach(function (id) {
                            var s = states && states[id];
                            if (!s) return;
                            if (s.state === 'converting') {
                                converting.push(id);
                            } else if (s.state === 'failed') {
                                failed.push(id);
                            }
                        });

                        setStatus({ converting: converting, failed: failed });

                        if (converting.length) {
                            timer = setTimeout(check, POLL_MS);
                        }
                    })
                    .catch(function () {
                        // Silent — re-checked when the post content changes.
                    });
            }

            check();

            return function () {
                cancelled = true;
                if (timer) clearTimeout(timer);
            };
        }, [idsKey]);

        // Keep a persistent warning notice while converting.
        useEffect(function () {
            if (status.converting.length) {
                notices.createWarningNotice(
                    'Optimizacija slika je u toku (' + status.converting.length + '). ' +
                    'Ako objavite prije završetka, slike mogu izgledati neispravno nekoliko minuta.',
                    { id: NOTICE_ID, isDismissible: true }
                );
            } else {
                notices.removeNotice(NOTICE_ID);
            }
        }, [status.converting.join(',')]);

        if (!PluginPrePublishPanel) {
            return null;
        }
        if (!status.converting.length && !status.failed.length) {
            return null;
        }

        var children = [];

        if (status.converting.length) {
            children.push(el(
                'p',
                { key: 'converting' },
                'Slike koje se još obrađuju: ' +
                status.converting.map(function (id) { return '#' + id; }).join(', ') + '. ' +
                'Preporučujemo da sačekate da se optimizacija završi prije objave.'
            ));
        }

        if (status.failed.length) {
            children.push(el(
                'p',
                { key: 'failed' },
                'Optimizacija NIJE uspjela za: ' +
                status.failed.map(function (id) { return '#' + id; }).join(', ') + '. ' +
                'Pokrenite "Retry Failed" ili "Scan & Repair" u podešavanjima optimizatora, ili ponovo otpremite sliku.'
            ));
        }

        return el(
            PluginPrePublishPanel,
            {
                title: 'Slike se još optimizuju',
                initialOpen: true,
                icon: 'warning',
            },
            children
        );
    }

    registerPlugin('amnext-io-status', {
        render: StatusWatcher,
    });
})(window.wp);
