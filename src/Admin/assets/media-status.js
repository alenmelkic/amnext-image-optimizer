/**
 * amNext Image Optimizer — Media Library / media modal conversion badges.
 *
 * Overlays a status badge on every attachment tile (grid library AND the
 * media modal in the editors) while AVIF/WebP conversion is still running:
 *   amber "Optimizacija u toku…" → green "Spremno" flash when finished,
 *   red badge when conversion failed.
 *
 * Polls /amnext-io/v1/attachment-status for the visible tiles until nothing
 * is converting. A MutationObserver reacts quickly to freshly uploaded tiles.
 */
(function () {
    'use strict';

    var cfg = window.AmnextIOMedia || {};
    if (!cfg.restUrl) return;

    var labels = cfg.labels || {};
    var states = {};        // id -> state (converting|failed|complete|unknown)
    var hadConverting = {}; // id -> true when we saw it converting this session
    var timer = null;
    var inFlight = false;

    function collectIds() {
        var seen = {};
        document.querySelectorAll('.attachment[data-id]').forEach(function (el) {
            var id = parseInt(el.getAttribute('data-id'), 10);
            if (id > 0) seen[id] = true;
        });
        document.querySelectorAll('[data-amnext-state-for]').forEach(function (el) {
            var id = parseInt(el.getAttribute('data-amnext-state-for'), 10);
            if (id > 0) seen[id] = true;
        });
        return Object.keys(seen);
    }

    function unresolved(ids) {
        return ids.filter(function (id) {
            var s = states[id];
            return !s || s === 'converting';
        });
    }

    function setBadge(tile, cls, text) {
        var host = tile.querySelector('.thumbnail') || tile;
        var badge = tile.querySelector('.amnext-io-media-badge');
        if (!badge) {
            badge = document.createElement('div');
            host.appendChild(badge);
        }
        badge.className = 'amnext-io-media-badge amnext-io-media-badge--' + cls;
        badge.textContent = text;
        return badge;
    }

    function removeBadge(tile) {
        var badge = tile.querySelector('.amnext-io-media-badge');
        if (badge) badge.remove();
    }

    function render() {
        document.querySelectorAll('.attachment[data-id]').forEach(function (tile) {
            var id = tile.getAttribute('data-id');
            var s = states[id];

            if (s === 'converting') {
                hadConverting[id] = true;
                setBadge(tile, 'converting', labels.converting || 'Optimizing…');
            } else if (s === 'failed') {
                setBadge(tile, 'failed', labels.failed || 'Optimization failed');
            } else if ((s === 'complete' || s === 'unknown') && hadConverting[id]) {
                // Just finished — flash "ready", then clean up.
                delete hadConverting[id];
                var badge = setBadge(tile, 'ready', '✓ ' + (labels.ready || 'Ready'));
                setTimeout(function () { badge.remove(); }, 2500);
            } else if (s === 'complete' || s === 'unknown') {
                removeBadge(tile);
            }
        });

        // List-mode column cells.
        document.querySelectorAll('[data-amnext-state-for]').forEach(function (cell) {
            var id = cell.getAttribute('data-amnext-state-for');
            var s = states[id];
            if (!s) return;
            if (s === 'converting') {
                cell.className = 'amnext-io-state amnext-io-state--converting';
                cell.textContent = labels.converting || 'Optimizing…';
            } else if (s === 'failed') {
                cell.className = 'amnext-io-state amnext-io-state--failed';
                cell.textContent = labels.failed || 'Optimization failed';
            } else {
                cell.className = 'amnext-io-state amnext-io-state--complete';
                cell.textContent = '✓ ' + (labels.ready || 'Ready');
            }
        });
    }

    function schedule(ms) {
        clearTimeout(timer);
        timer = setTimeout(poll, ms);
    }

    function poll() {
        if (inFlight) return;

        var ids = unresolved(collectIds()).slice(0, 100);
        if (!ids.length) {
            render();
            schedule(10000); // idle — cheap re-check for new tiles
            return;
        }

        inFlight = true;
        fetch(cfg.restUrl + 'attachment-status?include=' + ids.join(','), {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': cfg.nonce }
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            ids.forEach(function (id) {
                if (data && data[id] && data[id].state) states[id] = data[id].state;
            });
            render();
            var anyConverting = ids.some(function (id) { return states[id] === 'converting'; });
            schedule(anyConverting ? 4000 : 10000);
        })
        .catch(function () {
            schedule(10000);
        })
        .finally(function () {
            inFlight = false;
        });
    }

    // Fresh uploads / modal opening add tiles — check them quickly.
    var observer = new MutationObserver(function (mutations) {
        for (var i = 0; i < mutations.length; i++) {
            var nodes = mutations[i].addedNodes;
            for (var j = 0; j < nodes.length; j++) {
                var n = nodes[j];
                if (n.nodeType === 1 && (
                    (n.matches && n.matches('.attachment')) ||
                    (n.querySelector && n.querySelector('.attachment'))
                )) {
                    schedule(500);
                    return;
                }
            }
        }
    });

    function init() {
        observer.observe(document.body, { childList: true, subtree: true });
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) schedule(300);
        });
        poll();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
