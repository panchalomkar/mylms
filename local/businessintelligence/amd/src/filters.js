// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Shared filter-bar behaviour: state, applied-filter counter, reset, URL sync, info tooltips on touch.
 *
 * @module     local_businessintelligence/filters
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var DEFAULTS = {range: '6m', department: '', designation: '', branch: '', manager: '', competency: 0, from: '', to: ''};
    var KEYS = Object.keys(DEFAULTS);

    var ENTITIES = {amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', ndash: '\u2013', mdash: '\u2014'};

    /**
     * Decode HTML entities that were stored or escaped upstream (e.g. "&amp;" -> "&") so that they are never
     * shown literally. The result is only ever inserted with textContent, never as HTML.
     *
     * @param {*} value
     * @return {*} decoded string (non-strings are returned unchanged)
     */
    function plain(value) {
        if (typeof value !== 'string' || value.indexOf('&') < 0) {
            return value;
        }
        var out = value;
        for (var i = 0; i < 3; i++) {
            var before = out;
            out = out.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, function(m, e) {
                var c = e.charAt(0) === '#' ? e : e.toLowerCase();
                if (c.charAt(0) === '#') {
                    var code = c.charAt(1).toLowerCase() === 'x' ? parseInt(c.substr(2), 16) : parseInt(c.substr(1), 10);
                    try {
                        return code > 0 ? String.fromCodePoint(code) : m;
                    } catch (err) {
                        return m;
                    }
                }
                return Object.prototype.hasOwnProperty.call(ENTITIES, c) ? ENTITIES[c] : m;
            });
            if (out === before) {
                break;
            }
        }
        return out;
    }

    /**
     * Normalise a state object.
     *
     * @param {Object} s
     * @return {Object}
     */
    function normalise(s) {
        var out = {};
        KEYS.forEach(function(k) {
            var v = s && s[k] !== undefined && s[k] !== null ? s[k] : DEFAULTS[k];
            out[k] = k === 'competency' ? (parseInt(v, 10) || 0) : String(v);
        });
        if (out.range !== 'custom') {
            out.from = '';
            out.to = '';
        }
        return out;
    }

    /**
     * Number of applied filters (date range counts unless "all").
     *
     * @param {Object} s
     * @return {Number}
     */
    function count(s) {
        var n = s.range !== 'all' ? 1 : 0;
        ['department', 'designation', 'branch', 'manager'].forEach(function(k) {
            if (s[k] !== '') {
                n++;
            }
        });
        if (s.competency > 0) {
            n++;
        }
        return n;
    }

    /**
     * Reflect the state in the filter bar (selected values, active outline, badge).
     *
     * @param {HTMLElement} root
     * @param {Object} s
     */
    function refresh(root, s) {
        root.querySelectorAll('[data-filter]').forEach(function(sel) {
            var k = sel.getAttribute('data-filter');
            var v = String(s[k] === 0 ? '' : s[k]);
            if (k === 'range') {
                v = s.range;
            }
            if (sel.value !== v) {
                sel.value = v;
            }
            var label = sel.closest('.lbi-select');
            if (label) {
                label.classList.toggle('is-active', k === 'range' ? v !== 'all' : v !== '');
            }
        });
        updateChip(root, s);
        var badge = root.querySelector('[data-region="filtercount"]');
        if (badge) {
            var n = count(s);
            if (badge.textContent !== String(n)) {
                badge.textContent = n;
                badge.classList.add('is-bump');
                window.setTimeout(function() {
                    badge.classList.remove('is-bump');
                }, 200);
            }
            badge.classList.toggle('is-zero', n === 0);
        }
    }

    /**
     * Query string for a state (defaults omitted except range).
     *
     * @param {Object} s
     * @param {Object} extra
     * @return {String}
     */
    function query(s, extra) {
        var p = new URLSearchParams();
        Object.keys(extra || {}).forEach(function(k) {
            if (extra[k] !== '' && extra[k] !== null && extra[k] !== undefined) {
                p.set(k, extra[k]);
            }
        });
        KEYS.forEach(function(k) {
            if ((k === 'from' || k === 'to') && s.range !== 'custom') {
                return;
            }
            if (k === 'range' || (s[k] !== '' && s[k] !== 0)) {
                p.set(k, s[k]);
            }
        });
        return p.toString();
    }


    var CAL_ICON = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" ' +
        'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/>' +
        '<path d="M16 2v4M8 2v4M3 10h18"/></svg>';
    var CHEV_L = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" ' +
        'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>';
    var CHEV_R = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" ' +
        'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>';

    /**
     * Calendar configuration (strings, today, first weekday) rendered by the server on the filter bar.
     *
     * @param {HTMLElement} root
     * @return {Object}
     */
    function calConfig(root) {
        if (!root.lbiCal) {
            var cfg = {};
            try {
                var el = root.getAttribute('data-calconfig') ? root
                    : root.querySelector('[data-calconfig]');
                cfg = JSON.parse((el ? el.getAttribute('data-calconfig') : null) || '{}');
            } catch (e) {
                cfg = {};
            }
            root.lbiCal = cfg;
        }
        return root.lbiCal;
    }

    /**
     * Date -> Y-m-d.
     *
     * @param {Date} d
     * @return {String}
     */
    function ymd(d) {
        var m = d.getMonth() + 1;
        var day = d.getDate();
        return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
    }

    /**
     * Y-m-d -> Date (local midnight) or null.
     *
     * @param {String} v
     * @return {Date|null}
     */
    function parseYmd(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        return m ? new Date(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10)) : null;
    }

    /**
     * Whole days between two dates, inclusive.
     *
     * @param {Date} a
     * @param {Date} b
     * @return {Number}
     */
    function span(a, b) {
        return Math.round((Date.UTC(b.getFullYear(), b.getMonth(), b.getDate()) -
            Date.UTC(a.getFullYear(), a.getMonth(), a.getDate())) / 86400000) + 1;
    }

    /**
     * Locale formatter with a safe fallback.
     *
     * @param {String} lang
     * @param {Object} opts
     * @param {Function} fallback
     * @return {Function}
     */
    function formatter(lang, opts, fallback) {
        try {
            var f = new Intl.DateTimeFormat(lang || undefined, opts);
            return function(d) {
                return f.format(d);
            };
        } catch (e) {
            return fallback;
        }
    }

    /**
     * Short readable date (e.g. 12 Nov 2026).
     *
     * @param {Object} cfg
     * @param {String} v Y-m-d
     * @return {String}
     */
    function pretty(cfg, v) {
        var d = parseYmd(v);
        if (!d) {
            return '';
        }
        return formatter(cfg.lang, {day: 'numeric', month: 'short', year: 'numeric'}, ymd)(d);
    }

    /**
     * Create the "custom range" chip next to the date range select (once).
     *
     * @param {HTMLElement} root
     * @return {HTMLElement|null}
     */
    function ensureChip(root) {
        var existing = root.querySelector('[data-region="daterange-chip"]');
        if (existing) {
            return existing;
        }
        var sel = root.querySelector('[data-select="range"]');
        if (!sel) {
            return null;
        }
        var cfg = calConfig(root);
        var chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'lbi-daterange-chip';
        chip.setAttribute('data-region', 'daterange-chip');
        chip.setAttribute('title', cfg.cal_editrange || '');
        chip.setAttribute('aria-label', cfg.cal_editrange || '');
        chip.hidden = true;
        var ic = document.createElement('span');
        ic.className = 'lbi-daterange-chip-icon';
        ic.innerHTML = CAL_ICON;
        var tx = document.createElement('span');
        tx.className = 'lbi-daterange-chip-text';
        chip.appendChild(ic);
        chip.appendChild(tx);
        sel.parentNode.insertBefore(chip, sel.nextSibling);
        return chip;
    }

    /**
     * Show / hide the custom range chip for a state.
     *
     * @param {HTMLElement} root
     * @param {Object} s
     */
    function updateChip(root, s) {
        var chip = root.querySelector('[data-region="daterange-chip"]');
        if (!chip) {
            return;
        }
        var on = s.range === 'custom' && s.from && s.to;
        chip.hidden = !on;
        if (on) {
            var cfg = calConfig(root);
            chip.querySelector('.lbi-daterange-chip-text').textContent = pretty(cfg, s.from) + ' – ' + pretty(cfg, s.to);
        }
    }

    /**
     * Close an open calendar popover.
     *
     * @param {HTMLElement} root
     */
    function closeCalendar(root) {
        var pop = root.querySelector('[data-region="lbi-cal"]');
        if (pop) {
            if (pop.lbiCleanup) {
                pop.lbiCleanup();
            }
            pop.remove();
        }
    }

    /**
     * Open the date range calendar.
     *
     * @param {HTMLElement} root filter bar
     * @param {Object} state mutable filter state (from/to/range are written on Apply)
     * @param {Function} done called with true after Apply, false when cancelled
     */
    function openCalendar(root, state, done) {
        closeCalendar(root);
        var cfg = calConfig(root);
        var today = parseYmd(cfg.today) || new Date();
        today = new Date(today.getFullYear(), today.getMonth(), today.getDate());
        var startw = parseInt(cfg.startwday, 10);
        startw = isNaN(startw) ? 1 : startw % 7;
        var narrow = window.matchMedia && window.matchMedia('(max-width: 767.98px)').matches;

        var sel = {
            from: state.range === 'custom' ? parseYmd(state.from) : null,
            to: state.range === 'custom' ? parseYmd(state.to) : null
        };
        var hover = null;
        var view = sel.from ? new Date(sel.from.getFullYear(), sel.from.getMonth(), 1)
            : new Date(today.getFullYear(), today.getMonth(), 1);
        if (!narrow && !sel.from) {
            // Show the previous month on the left so "today" sits on the right-hand month.
            view = new Date(today.getFullYear(), today.getMonth() - 1, 1);
        }
        var months = narrow ? 1 : 2;
        var cells = [];
        var settled = false;

        var monthFmt = formatter(cfg.lang, {month: 'long', year: 'numeric'}, function(d) {
            return (d.getMonth() + 1) + '/' + d.getFullYear();
        });
        var dowFmt = formatter(cfg.lang, {weekday: 'short'}, function(d) {
            return String(d.getDay());
        });

        var pop = document.createElement('div');
        pop.className = 'lbi-cal';
        pop.setAttribute('data-region', 'lbi-cal');
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', cfg.cal_title || '');

        var backdrop = document.createElement('div');
        backdrop.className = 'lbi-cal-backdrop';
        pop.appendChild(backdrop);

        var panel = document.createElement('div');
        panel.className = 'lbi-cal-panel';
        pop.appendChild(panel);

        // Quick select column.
        var side = document.createElement('div');
        side.className = 'lbi-cal-side';
        var sidetitle = document.createElement('p');
        sidetitle.className = 'lbi-cal-sidetitle';
        sidetitle.textContent = cfg.cal_quick || '';
        side.appendChild(sidetitle);
        var quick = document.createElement('div');
        quick.className = 'lbi-cal-quick';
        side.appendChild(quick);
        panel.appendChild(side);

        var main = document.createElement('div');
        main.className = 'lbi-cal-main';
        panel.appendChild(main);

        // Header: title + start/end fields.
        var head = document.createElement('div');
        head.className = 'lbi-cal-head';
        var title = document.createElement('p');
        title.className = 'lbi-cal-title';
        title.textContent = cfg.cal_title || '';
        head.appendChild(title);
        var fields = document.createElement('div');
        fields.className = 'lbi-cal-fields';
        function field(label) {
            var box = document.createElement('div');
            box.className = 'lbi-cal-field';
            var l = document.createElement('span');
            l.className = 'lbi-cal-field-label';
            l.textContent = label;
            var v = document.createElement('span');
            v.className = 'lbi-cal-field-value';
            box.appendChild(l);
            box.appendChild(v);
            fields.appendChild(box);
            return {box: box, value: v};
        }
        var ffrom = field(cfg.cal_from || '');
        var arrow = document.createElement('span');
        arrow.className = 'lbi-cal-field-arrow';
        arrow.textContent = '→';
        fields.insertBefore(arrow, fields.lastChild);
        var fto = field(cfg.cal_to || '');
        head.appendChild(fields);
        main.appendChild(head);

        // Navigation + months.
        var nav = document.createElement('div');
        nav.className = 'lbi-cal-nav';
        var prev = document.createElement('button');
        prev.type = 'button';
        prev.className = 'lbi-cal-navbtn';
        prev.setAttribute('aria-label', cfg.cal_prev || '');
        prev.innerHTML = CHEV_L;
        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'lbi-cal-navbtn';
        next.setAttribute('aria-label', cfg.cal_next || '');
        next.innerHTML = CHEV_R;
        var titles = document.createElement('div');
        titles.className = 'lbi-cal-monthtitles';
        nav.appendChild(prev);
        nav.appendChild(titles);
        nav.appendChild(next);
        main.appendChild(nav);

        var grids = document.createElement('div');
        grids.className = 'lbi-cal-grids';
        main.appendChild(grids);

        // Footer.
        var foot = document.createElement('div');
        foot.className = 'lbi-cal-foot';
        var summary = document.createElement('p');
        summary.className = 'lbi-cal-summary';
        var actions = document.createElement('div');
        actions.className = 'lbi-cal-actions';
        var bcancel = document.createElement('button');
        bcancel.type = 'button';
        bcancel.className = 'lbi-btn lbi-btn-outline lbi-cal-btn';
        bcancel.textContent = cfg.cal_cancel || 'Cancel';
        var bapply = document.createElement('button');
        bapply.type = 'button';
        bapply.className = 'lbi-btn lbi-cal-btn lbi-cal-apply';
        bapply.textContent = cfg.cal_apply || 'Apply';
        actions.appendChild(bcancel);
        actions.appendChild(bapply);
        foot.appendChild(summary);
        foot.appendChild(actions);
        main.appendChild(foot);

        /**
         * Range limits for painting.
         *
         * @return {Object} {a, b} ordered dates or nulls
         */
        function limits() {
            var a = sel.from;
            var b = sel.to;
            if (a && !b && hover) {
                b = hover;
            }
            if (a && b && b < a) {
                return {a: b, b: a};
            }
            return {a: a, b: b};
        }

        /**
         * Update day classes, fields and summary without rebuilding the grid.
         */
        function paint() {
            var l = limits();
            cells.forEach(function(c) {
                var t = c.date.getTime();
                var isStart = l.a && t === l.a.getTime();
                var isEnd = l.b && t === l.b.getTime();
                var inside = l.a && l.b && t > l.a.getTime() && t < l.b.getTime();
                c.btn.classList.toggle('is-start', !!isStart);
                c.btn.classList.toggle('is-end', !!isEnd);
                c.btn.classList.toggle('is-single', !!(isStart && isEnd));
                c.btn.classList.toggle('is-inrange', !!inside);
                c.btn.setAttribute('aria-pressed', (isStart || isEnd) ? 'true' : 'false');
            });
            ffrom.value.textContent = sel.from ? pretty(cfg, ymd(sel.from)) : (cfg.cal_pickdate || '');
            fto.value.textContent = sel.to ? pretty(cfg, ymd(sel.to)) : (cfg.cal_pickdate || '');
            ffrom.box.classList.toggle('is-active', !sel.from || (!!sel.from && !!sel.to));
            fto.box.classList.toggle('is-active', !!sel.from && !sel.to);
            ffrom.value.classList.toggle('is-empty', !sel.from);
            fto.value.classList.toggle('is-empty', !sel.to);
            if (sel.from && sel.to) {
                var n = span(sel.from, sel.to);
                summary.textContent = n === 1 ? (cfg.cal_day1 || '') : String(cfg.cal_days || '{$a}').replace('{$a}', n);
            } else {
                summary.textContent = cfg.cal_hint || '';
            }
            bapply.disabled = !(sel.from && sel.to);
        }

        /**
         * Pick a day (first click = start, second = end, third restarts).
         *
         * @param {Date} d
         */
        function pick(d) {
            if (!sel.from || (sel.from && sel.to)) {
                sel.from = d;
                sel.to = null;
                hover = null;
            } else {
                if (d < sel.from) {
                    sel.to = sel.from;
                    sel.from = d;
                } else {
                    sel.to = d;
                }
                hover = null;
            }
            paint();
        }

        /**
         * Build the visible month grids.
         */
        function build() {
            grids.innerHTML = '';
            titles.innerHTML = '';
            cells = [];
            for (var i = 0; i < months; i++) {
                var first = new Date(view.getFullYear(), view.getMonth() + i, 1);
                var t = document.createElement('p');
                t.className = 'lbi-cal-monthtitle';
                t.textContent = monthFmt(first);
                titles.appendChild(t);

                var grid = document.createElement('div');
                grid.className = 'lbi-cal-grid';
                grid.setAttribute('role', 'grid');
                for (var w = 0; w < 7; w++) {
                    var dw = document.createElement('span');
                    dw.className = 'lbi-cal-dow';
                    dw.textContent = dowFmt(new Date(2023, 0, 1 + ((startw + w) % 7)));
                    grid.appendChild(dw);
                }
                var lead = (first.getDay() - startw + 7) % 7;
                for (var b = 0; b < lead; b++) {
                    var sp = document.createElement('span');
                    sp.className = 'lbi-cal-blank';
                    grid.appendChild(sp);
                }
                var dim = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
                for (var dd = 1; dd <= dim; dd++) {
                    grid.appendChild(dayButton(new Date(first.getFullYear(), first.getMonth(), dd)));
                }
                grids.appendChild(grid);
            }
            var lastvisible = new Date(view.getFullYear(), view.getMonth() + months - 1, 1);
            next.disabled = lastvisible >= new Date(today.getFullYear(), today.getMonth(), 1);
            paint();
        }

        /**
         * One day cell.
         *
         * @param {Date} d
         * @return {HTMLElement}
         */
        function dayButton(d) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'lbi-cal-day';
            btn.textContent = String(d.getDate());
            btn.setAttribute('aria-label', pretty(cfg, ymd(d)));
            if (d.getTime() === today.getTime()) {
                btn.classList.add('is-today');
            }
            if (d > today) {
                btn.disabled = true;
                btn.classList.add('is-disabled');
            } else {
                btn.addEventListener('click', function() {
                    pick(d);
                });
                btn.addEventListener('mouseenter', function() {
                    if (sel.from && !sel.to) {
                        hover = d;
                        paint();
                    }
                });
            }
            cells.push({date: d, btn: btn});
            return btn;
        }

        // Quick selections.
        function addDays(d, n) {
            return new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
        }
        var presets = [
            ['cal_today', function() {
                return [today, today];
            }],
            ['cal_last7', function() {
                return [addDays(today, -6), today];
            }],
            ['cal_last30', function() {
                return [addDays(today, -29), today];
            }],
            ['cal_last90', function() {
                return [addDays(today, -89), today];
            }],
            ['cal_thismonth', function() {
                return [new Date(today.getFullYear(), today.getMonth(), 1), today];
            }],
            ['cal_lastmonth', function() {
                return [new Date(today.getFullYear(), today.getMonth() - 1, 1), new Date(today.getFullYear(), today.getMonth(), 0)];
            }],
            ['cal_thisyear', function() {
                return [new Date(today.getFullYear(), 0, 1), today];
            }],
            ['cal_lastyear', function() {
                return [new Date(today.getFullYear() - 1, 0, 1), new Date(today.getFullYear() - 1, 11, 31)];
            }]
        ];
        presets.forEach(function(pr) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'lbi-cal-chip';
            b.textContent = cfg[pr[0]] || pr[0];
            b.addEventListener('click', function() {
                var r = pr[1]();
                sel.from = r[0];
                sel.to = r[1];
                hover = null;
                var target = new Date(r[1].getFullYear(), r[1].getMonth() - (months - 1), 1);
                view = target;
                build();
            });
            quick.appendChild(b);
        });

        function finish(applied) {
            if (settled) {
                return;
            }
            settled = true;
            closeCalendar(root);
            done(applied);
        }

        prev.addEventListener('click', function() {
            view = new Date(view.getFullYear(), view.getMonth() - 1, 1);
            build();
        });
        next.addEventListener('click', function() {
            view = new Date(view.getFullYear(), view.getMonth() + 1, 1);
            build();
        });
        grids.addEventListener('mouseleave', function() {
            if (hover) {
                hover = null;
                paint();
            }
        });
        bcancel.addEventListener('click', function() {
            finish(false);
        });
        backdrop.addEventListener('click', function() {
            finish(false);
        });
        bapply.addEventListener('click', function() {
            if (!(sel.from && sel.to)) {
                return;
            }
            state.range = 'custom';
            state.from = ymd(sel.from);
            state.to = ymd(sel.to);
            finish(true);
        });

        var onkey = function(e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                finish(false);
            }
        };
        var onout = function(e) {
            if (!pop.contains(e.target) && !e.target.closest('[data-select="range"]') &&
                    !e.target.closest('[data-region="daterange-chip"]')) {
                finish(false);
            }
        };
        document.addEventListener('keydown', onkey, true);
        document.addEventListener('mousedown', onout, true);
        pop.lbiCleanup = function() {
            document.removeEventListener('keydown', onkey, true);
            document.removeEventListener('mousedown', onout, true);
        };

        // Anchor under the date range field.
        var anchor = root.querySelector('[data-select="range"]');
        root.appendChild(pop);
        if (anchor && !narrow) {
            var left = anchor.offsetLeft;
            var maxleft = Math.max(0, root.clientWidth - 700);
            pop.style.setProperty('--lbi-cal-left', Math.max(0, Math.min(left, maxleft)) + 'px');
        }
        build();
        var focusbtn = pop.querySelector('.lbi-cal-day.is-start') || pop.querySelector('.lbi-cal-day.is-today') ||
            pop.querySelector('.lbi-cal-day:not([disabled])');
        if (focusbtn) {
            focusbtn.focus();
        }
    }

    /**
     * Wire the filter bar.
     *
     * @param {HTMLElement} root
     * @param {Object} state mutable state object
     * @param {Function} onchange called after every change
     */
    function bind(root, state, onchange) {
        root.lbiState = state;
        var chip = ensureChip(root);
        if (chip) {
            chip.addEventListener('click', function() {
                openCalendar(root, state, function(applied) {
                    refresh(root, state);
                    if (applied) {
                        onchange();
                    }
                });
            });
        }
        root.querySelectorAll('[data-filter]').forEach(function(sel) {
            sel.addEventListener('change', function() {
                var k = sel.getAttribute('data-filter');
                if (k === 'range' && sel.value === 'custom') {
                    // Custom range: pick the dates in the calendar first; cancelling restores the previous range.
                    openCalendar(root, state, function(applied) {
                        if (applied) {
                            refresh(root, state);
                            onchange();
                        } else {
                            refresh(root, state);
                        }
                    });
                    return;
                }
                state[k] = k === 'competency' ? (parseInt(sel.value, 10) || 0) : sel.value;
                if (k === 'range') {
                    state.from = '';
                    state.to = '';
                }
                refresh(root, state);
                onchange();
            });
        });
        var reset = root.querySelector('[data-action="reset"]');
        if (reset) {
            reset.addEventListener('click', function() {
                var before = JSON.stringify(normalise(state));
                KEYS.forEach(function(k) {
                    state[k] = DEFAULTS[k];
                });
                refresh(root, state);
                if (before !== JSON.stringify(normalise(state))) {
                    onchange();
                }
            });
        }
        // Info tooltips: tap to toggle on touch devices, Escape closes.
        root.addEventListener('click', function(e) {
            var btn = e.target.closest('.lbi-info-btn');
            root.querySelectorAll('.lbi-info.is-open').forEach(function(i) {
                if (!btn || i !== btn.parentNode) {
                    i.classList.remove('is-open');
                }
            });
            if (btn) {
                btn.parentNode.classList.toggle('is-open');
            }
        });
        root.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                root.querySelectorAll('.lbi-info.is-open').forEach(function(i) {
                    i.classList.remove('is-open');
                });
            }
        });
        refresh(root, state);
    }

    /**
     * Download text as a CSV file.
     *
     * @param {String} filename
     * @param {Array} rows array of arrays
     */
    function downloadCsv(filename, rows) {
        var esc = function(v) {
            v = v === null || v === undefined ? '' : String(plain(String(v)));
            return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
        };
        var csv = '﻿' + rows.map(function(r) {
            return r.map(esc).join(',');
        }).join('\r\n');
        var blob = new Blob([csv], {type: 'text/csv;charset=utf-8'});
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        window.setTimeout(function() {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 500);
    }

    /**
     * Human readable filter summary for exports.
     *
     * @param {HTMLElement} root
     * @return {Array} rows [label, value]
     */
    function summary(root) {
        var rows = [];
        root.querySelectorAll('[data-filter]').forEach(function(sel) {
            var opt = sel.options[sel.selectedIndex];
            var text = opt ? opt.text : '';
            var st = root.lbiState;
            if (sel.getAttribute('data-filter') === 'range' && st && st.range === 'custom' && st.from && st.to) {
                text = st.from + ' - ' + st.to;
            }
            rows.push([sel.getAttribute('title') || sel.getAttribute('data-filter'), text]);
        });
        return rows;
    }

    return {
        DEFAULTS: DEFAULTS,
        plain: plain,
        normalise: normalise,
        count: count,
        refresh: refresh,
        query: query,
        bind: bind,
        downloadCsv: downloadCsv,
        summary: summary
    };
});
