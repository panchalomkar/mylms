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
 * Learning Performance Configuration and External Business KPI Configuration.
 *
 * @module     local_businessintelligence/perfconfig
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var root = null;
    var str = {};
    var lastFocus = null;

    /**
     * querySelector shortcut.
     *
     * @param {string} sel
     * @param {Element} ctx
     * @return {Element|null}
     */
    function q(sel, ctx) {
        return (ctx || root).querySelector(sel);
    }

    /**
     * querySelectorAll as array.
     *
     * @param {string} sel
     * @param {Element} ctx
     * @return {Element[]}
     */
    function qa(sel, ctx) {
        return Array.prototype.slice.call((ctx || root).querySelectorAll(sel));
    }

    /**
     * Element factory.
     *
     * @param {string} tag
     * @param {string} cls
     * @param {string} text
     * @return {Element}
     */
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) {
            e.className = cls;
        }
        if (text !== undefined && text !== null) {
            e.textContent = text;
        }
        return e;
    }

    /**
     * Read embedded JSON.
     *
     * @param {string} region
     * @param {*} fallback
     * @return {*}
     */
    function json(region, fallback) {
        var n = q('[data-region="' + region + '"]');
        if (!n) {
            return fallback;
        }
        try {
            return JSON.parse(n.textContent);
        } catch (e) {
            return fallback;
        }
    }

    /**
     * Open a modal.
     *
     * @param {Element} m
     */
    function openModal(m) {
        if (!m) {
            return;
        }
        lastFocus = document.activeElement;
        m.hidden = false;
        document.body.classList.add('lbi-tx-noscroll');
        var f = m.querySelector('select:not([disabled]), input:not([type=hidden]):not([disabled]), button.is-primary');
        if (f) {
            window.setTimeout(function() {
                f.focus();
            }, 30);
        }
    }

    /**
     * Close a modal.
     *
     * @param {Element} m
     */
    function closeModal(m) {
        if (!m || m.hidden) {
            return;
        }
        m.hidden = true;
        if (!qa('.lbi-tx-modal').some(function(x) {
            return !x.hidden;
        })) {
            document.body.classList.remove('lbi-tx-noscroll');
        }
        if (lastFocus && lastFocus.focus) {
            lastFocus.focus();
        }
    }

    /**
     * Generic modal behaviour.
     */
    function modals() {
        qa('.lbi-tx-modal').forEach(function(m) {
            m.addEventListener('click', function(e) {
                if (e.target === m || e.target.closest('[data-action="close"]')) {
                    closeModal(m);
                }
            });
            if (m.getAttribute('data-open') === '1') {
                openModal(m);
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                qa('.lbi-tx-modal').filter(function(m) {
                    return !m.hidden;
                }).forEach(closeModal);
            }
        });
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Learning Performance Configuration.
    // -----------------------------------------------------------------------------------------------------------------

    /**
     * Weightage table.
     */
    function learning() {
        var form = q('[data-region="lpform"]');
        if (!form) {
            return;
        }
        var rows = qa('tr[data-comp]', form);
        var save = q('[data-region="savebtn"]', form);
        var locked = form.getAttribute('data-locked') === '1';

        /**
         * Recalculate totals, statuses and the preview.
         */
        function refresh() {
            var total = 0;
            var n = 0;
            var missing = false;
            var parts = [];
            rows.forEach(function(r) {
                var cb = q('.lbi-pc-check', r);
                var input = q('.lbi-pc-weightinput', r);
                var on = cb.checked;
                q('[data-region="weightwrap"]', r).hidden = !on;
                q('[data-region="weightdash"]', r).hidden = on;
                var st = q('[data-region="status"]', r);
                st.textContent = on ? str.enabled : str.disabled;
                st.classList.toggle('is-on', on);
                cb.disabled = locked;
                input.disabled = locked || !on;
                if (on) {
                    var w = parseInt(input.value, 10) || 0;
                    missing = missing || w <= 0;
                    n++;
                    total += w;
                    parts.push(q('.lbi-pc-compname', r).textContent + ' ' + w + '%');
                }
            });
            q('[data-region="enabledcount"]', form).textContent = n;
            var t = q('[data-region="total"]', form);
            t.textContent = total + '%';
            t.classList.toggle('is-ok', total === 100);
            t.classList.toggle('is-bad', total !== 100);
            q('[data-region="preview"]', form).textContent = parts.length ? parts.join(' · ') : str.nopreview;
            save.disabled = locked || total !== 100 || !n || missing;
            q('[data-action="editlp"]', form).disabled = !locked;
        }
        form.addEventListener('input', refresh);
        form.addEventListener('change', function(e) {
            if (e.target.classList.contains('lbi-pc-check') && e.target.checked) {
                var input = q('.lbi-pc-weightinput', e.target.closest('tr'));
                if (!input.value) {
                    input.value = e.target.closest('tr').getAttribute('data-default') || '';
                }
            }
            refresh();
        });
        q('[data-action="editlp"]', form).addEventListener('click', function() {
            locked = false;
            refresh();
        });
        q('[data-action="resetlp"]', form).addEventListener('click', function() {
            locked = false;
            rows.forEach(function(r) {
                var d = parseInt(r.getAttribute('data-default'), 10) || 0;
                q('.lbi-pc-check', r).checked = d > 0;
                q('.lbi-pc-weightinput', r).value = d > 0 ? d : '';
            });
            refresh();
        });
        form.addEventListener('submit', function() {
            // Disabled inputs are not sent.
            qa('input', form).forEach(function(i) {
                i.disabled = false;
            });
        });
        refresh();
    }

    // -----------------------------------------------------------------------------------------------------------------
    // External Business KPI Configuration.
    // -----------------------------------------------------------------------------------------------------------------

    /**
     * Department / designation / period selectors and the CSV upload.
     */
    function selectors() {
        var dept = q('[data-region="dept"]');
        if (dept) {
            dept.addEventListener('change', function() {
                var d = q('[data-region="desig"]');
                if (d) {
                    d.disabled = true;
                }
                q('[data-region="groupform"]').submit();
            });
            q('[data-region="desig"]').addEventListener('change', function() {
                q('[data-region="groupform"]').submit();
            });
        }
        var month = q('[data-region="month"]');
        if (month) {
            month.addEventListener('change', function() {
                q('[data-region="monthform"]').submit();
            });
        }
        var file = q('[data-region="csvfile"]');
        if (file) {
            file.addEventListener('change', function() {
                if (file.files && file.files.length) {
                    q('[data-region="uploadform"]').submit();
                }
            });
        }
        qa('.lbi-pc-segbtn').forEach(function(b) {
            b.addEventListener('click', function() {
                qa('.lbi-pc-segbtn').forEach(function(x) {
                    x.setAttribute('aria-selected', x === b ? 'true' : 'false');
                });
                qa('.lbi-pc-dspane').forEach(function(p) {
                    p.hidden = p.getAttribute('data-pane') !== b.getAttribute('data-ds');
                });
            });
        });
    }

    /**
     * Add / edit KPI modal.
     */
    function kpimodal() {
        var m = q('[data-region="kpimodal"]');
        if (!m) {
            return;
        }
        var form = q('form', m);
        var predefined = json('predefinedjson', []);
        var courses = json('coursesjson', []);
        var byid = {};
        courses.forEach(function(c) {
            byid[c.id] = c;
        });
        var selected = []; // [{id, w}]
        var useweights = q('[data-region="useweights"]', form);
        var search = q('[data-region="coursesearch"]', form);
        var coursecat = q('[data-region="coursecat"]', form);

        /**
         * Set a form field.
         *
         * @param {string} name
         * @param {*} value
         */
        function set(name, value) {
            var f = form.elements[name];
            if (f) {
                f.value = value === null || value === undefined ? '' : value;
            }
        }

        /**
         * Show validation errors.
         *
         * @param {Object} errors
         */
        function errors(errors) {
            qa('[data-error]', form).forEach(function(n) {
                var msg = errors[n.getAttribute('data-error')];
                n.hidden = !msg;
                n.textContent = msg || '';
            });
        }

        /**
         * Draw the selected course chips and the weight total.
         */
        function drawSelected() {
            var box = q('[data-region="selcourses"]', form);
            box.innerHTML = '';
            var weights = useweights.checked && selected.length >= 2;
            selected.forEach(function(s, i) {
                var c = byid[s.id];
                if (!c) {
                    return;
                }
                var chip = el('span', 'lbi-pc-selchip');
                chip.appendChild(el('span', '', c.name));
                if (weights) {
                    var w = el('input', 'lbi-pc-chipweight');
                    w.type = 'number';
                    w.min = '1';
                    w.max = '100';
                    w.value = s.w === null || s.w === undefined ? '' : s.w;
                    w.setAttribute('aria-label', c.name + ' %');
                    w.addEventListener('input', function() {
                        selected[i].w = w.value === '' ? null : parseFloat(w.value);
                        sum();
                    });
                    chip.appendChild(w);
                    chip.appendChild(el('span', 'lbi-pc-muted', '%'));
                }
                var x = el('button', 'lbi-pc-chipx', '✕');
                x.type = 'button';
                x.setAttribute('aria-label', c.name);
                x.addEventListener('click', function() {
                    selected.splice(i, 1);
                    drawSelected();
                    drawList();
                });
                chip.appendChild(x);
                box.appendChild(chip);
            });
            q('[data-region="nocourses"]', form).hidden = selected.length > 0;
            useweights.disabled = selected.length < 2;
            if (selected.length < 2) {
                useweights.checked = false;
            }
            sum();
        }

        /**
         * Course weight total.
         */
        function sum() {
            var out = q('[data-region="weightsum"]', form);
            var on = useweights.checked && selected.length >= 2;
            out.hidden = !on;
            if (!on) {
                return;
            }
            var t = 0;
            selected.forEach(function(s) {
                t += parseFloat(s.w) || 0;
            });
            out.textContent = str.weightsum.replace('{$a}', Math.round(t * 10) / 10);
            out.classList.toggle('is-bad', Math.abs(t - 100) > 0.01);
        }

        /**
         * Draw the course search results.
         */
        function drawList() {
            var box = q('[data-region="courselist"]', form);
            box.innerHTML = '';
            var t = (search.value || '').trim().toLowerCase();
            var cat = coursecat ? parseInt(coursecat.value, 10) || 0 : 0;
            var taken = {};
            selected.forEach(function(s) {
                taken[s.id] = true;
            });
            var shown = 0;
            courses.forEach(function(c) {
                if (taken[c.id] || shown >= 60) {
                    return;
                }
                if (cat && c.cat !== cat) {
                    return;
                }
                if (t && (c.name + ' ' + (c.code || '')).toLowerCase().indexOf(t) < 0) {
                    return;
                }
                shown++;
                var b = el('button', 'lbi-pc-coursechip');
                b.type = 'button';
                b.appendChild(el('span', 'lbi-pc-plus', '+'));
                b.appendChild(el('span', '', c.name));
                if (c.code) {
                    b.appendChild(el('span', 'lbi-pc-muted is-small', c.code));
                }
                b.addEventListener('click', function() {
                    selected.push({id: c.id, w: null});
                    drawSelected();
                    drawList();
                    search.focus();
                });
                box.appendChild(b);
            });
            if (!shown) {
                box.appendChild(el('p', 'lbi-pc-muted is-small', str.nomatch));
            }
        }

        /**
         * Open the modal.
         *
         * @param {Object|null} k KPI (edit) or null (add)
         * @param {string} preset predefined KPI name
         */
        function open(k, preset) {
            form.reset();
            errors({});
            set('id', k ? k.id : 0);
            set('name', k ? k.name : '');
            set('predefined', '');
            set('unit', k ? k.unit : 'number');
            set('datasource', k ? k.datasource : 'api');
            set('prevalue', k ? k.prevalue : '');
            set('postvalue', k ? k.postvalue : '');
            set('target', k ? k.target : '');
            set('frequency', k ? k.frequency : 'monthly');
            set('direction', k ? k.direction : 'higher');
            set('effectivefrom', k ? k.effectivefrom : new Date().getFullYear() + '-01');
            selected = k && k.courses ? k.courses.map(function(c) {
                return {id: c.id, w: c.w === undefined ? null : c.w};
            }) : [];
            useweights.checked = !!(k && parseInt(k.useweights, 10));
            search.value = '';
            if (coursecat) {
                coursecat.value = '0';
            }
            q('[data-region="kpititle"]', form).textContent = k && parseInt(k.id, 10) ? str.editkpi : str.addkpi;
            q('[data-region="kpisubmit"]', form).textContent = k && parseInt(k.id, 10) ? str.update : str.save;
            if (preset) {
                pick(preset);
            }
            drawSelected();
            drawList();
            openModal(m);
        }

        /**
         * Use a predefined KPI.
         *
         * @param {string} name
         */
        function pick(name) {
            predefined.forEach(function(p) {
                if (p.name === name) {
                    set('predefined', name);
                    set('name', name);
                    set('unit', p.unit);
                    set('direction', p.direction);
                }
            });
        }

        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="addkpi"], [data-action="editkpi"], [data-action="predefined"]');
            if (!b || b.disabled) {
                return;
            }
            if (b.getAttribute('data-action') === 'editkpi') {
                try {
                    open(JSON.parse(b.getAttribute('data-kpi')), '');
                } catch (ex) {
                    open(null, '');
                }
            } else {
                open(null, b.getAttribute('data-name') || '');
            }
        });
        q('[data-region="predefined"]', form).addEventListener('change', function(e) {
            if (e.target.value) {
                pick(e.target.value);
            }
        });
        useweights.addEventListener('change', drawSelected);
        search.addEventListener('input', drawList);
        if (coursecat) {
            coursecat.addEventListener('change', drawList);
        }
        form.addEventListener('submit', function(e) {
            var name = form.elements.name.value.trim() || form.elements.predefined.value;
            if (!name) {
                e.preventDefault();
                errors({name: str.namerequired});
                form.elements.name.focus();
                return;
            }
            form.elements.courses.value = JSON.stringify(selected.map(function(s) {
                return useweights.checked ? {id: s.id, w: s.w} : {id: s.id};
            }));
        });

        // Re-open after a server-side validation error.
        var again = json('reopen', null);
        if (again) {
            open(again, '');
            errors(json('reopenerrors', {}));
        }
    }

    /**
     * Delete confirmation.
     */
    function deletion() {
        var m = q('[data-region="delmodal"]');
        if (!m) {
            return;
        }
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="deletekpi"]');
            if (!b) {
                return;
            }
            q('input[name="id"]', m).value = b.getAttribute('data-id');
            q('[data-region="delmsg"]', m).textContent = b.getAttribute('data-message');
            openModal(m);
        });
    }

    /**
     * Small SVG trend line.
     *
     * @param {Array} values
     * @return {Element}
     */
    function sparkline(values) {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 100 28');
        svg.setAttribute('class', 'lbi-pc-spark');
        svg.setAttribute('aria-hidden', 'true');
        var pts = [];
        var nums = values.filter(function(v) {
            return v !== null;
        });
        if (nums.length < 2) {
            return svg;
        }
        var min = Math.min.apply(null, nums);
        var max = Math.max.apply(null, nums);
        var span = max - min || 1;
        values.forEach(function(v, i) {
            if (v !== null) {
                pts.push((i * 100 / Math.max(1, values.length - 1)).toFixed(1) + ',' + (26 - (v - min) * 24 / span).toFixed(1));
            }
        });
        var line = document.createElementNS(ns, 'polyline');
        line.setAttribute('points', pts.join(' '));
        line.setAttribute('fill', 'none');
        line.setAttribute('stroke', 'currentColor');
        line.setAttribute('stroke-width', '2');
        svg.appendChild(line);
        return svg;
    }

    /**
     * Simple table.
     *
     * @param {Array} heads [label, right?]
     * @param {Function} fill tbody filler
     * @return {Element}
     */
    function table(heads, fill) {
        var wrap = el('div', 'lbi-tx-tablewrap is-scroll lbi-pc-tablebox');
        var t = el('table', 'lbi-tx-table');
        var tr = el('tr');
        heads.forEach(function(h) {
            tr.appendChild(el('th', h[1] ? 'is-right' : '', h[0]));
        });
        var thead = el('thead');
        thead.appendChild(tr);
        t.appendChild(thead);
        var tb = el('tbody');
        fill(tb);
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    /**
     * View History popup.
     */
    function history() {
        var m = q('[data-region="historymodal"]');
        if (!m) {
            return;
        }
        var body = q('[data-region="histbody"]', m);
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="history"]');
            if (!b) {
                return;
            }
            q('[data-region="histtitle"]', m).textContent = '';
            q('[data-region="histdesc"]', m).textContent = '';
            body.innerHTML = '';
            body.appendChild(el('p', 'lbi-pc-muted', str.loading));
            openModal(m);
            fetch(root.getAttribute('data-ajax') + '&id=' + encodeURIComponent(b.getAttribute('data-id')),
                {credentials: 'same-origin'}).then(function(r) {
                return r.json();
            }).then(function(d) {
                render(d);
            }).catch(function() {
                body.innerHTML = '';
                body.appendChild(el('p', 'lbi-pc-bad', str.nohistory));
            });
        });

        /**
         * Draw the history.
         *
         * @param {Object} d
         */
        function render(d) {
            q('[data-region="histtitle"]', m).textContent = d.title;
            q('[data-region="histdesc"]', m).textContent = d.desc;
            body.innerHTML = '';
            if (d.courses && d.courses.length) {
                body.appendChild(el('p', 'lbi-pc-label', str.relevant));
                var chips = el('div', 'lbi-pc-coursechips');
                d.courses.forEach(function(c) {
                    chips.appendChild(el('span', '', c));
                });
                body.appendChild(chips);
            }
            if (!d.rows.length) {
                body.appendChild(el('div', 'lbi-pc-empty', str.nohistory));
                return;
            }
            body.appendChild(el('p', 'lbi-pc-label', str.monthly));
            body.appendChild(table([[str.employee]].concat(d.months.map(function(mo) {
                return [mo, true];
            })), function(tb) {
                d.rows.forEach(function(r) {
                    var tr = el('tr');
                    var td = el('td');
                    td.appendChild(el('span', 'lbi-pc-strong', r.name));
                    if (r.sub) {
                        td.appendChild(el('span', 'lbi-pc-subline', r.sub));
                    }
                    tr.appendChild(td);
                    r.cells.forEach(function(c) {
                        tr.appendChild(el('td', 'is-right lbi-pc-cell' + (c.phase ? ' is-' + c.phase : ''), c.v));
                    });
                    tb.appendChild(tr);
                });
            }));
            body.appendChild(el('p', 'lbi-pc-muted is-small', str.shading));
            body.appendChild(el('p', 'lbi-pc-label', str.prepost));
            body.appendChild(table([[str.employee], [str.preavg, true], [str.postavg, true], [str.change, true],
                [str.latest, true], [str.achievement, true], [str.trend]], function(tb) {
                d.summary.forEach(function(r) {
                    var tr = el('tr');
                    var td = el('td');
                    td.appendChild(el('span', 'lbi-pc-strong', r.name + ' '));
                    td.appendChild(el('span', 'lbi-pc-muted is-small', r.emp));
                    tr.appendChild(td);
                    tr.appendChild(el('td', 'is-right', r.pre));
                    tr.appendChild(el('td', 'is-right', r.post));
                    tr.appendChild(el('td', 'is-right lbi-pc-chg' + (r.tone ? ' is-' + r.tone : ''), r.change));
                    var lt = el('td', 'is-right', r.latest);
                    if (r.latestp) {
                        lt.appendChild(el('span', 'lbi-pc-subline', r.latestp));
                    }
                    tr.appendChild(lt);
                    tr.appendChild(el('td', 'is-right lbi-pc-strong' + (r.achtone === 'up' ? ' lbi-pc-good' : ''), r.ach));
                    var tt = el('td', 'lbi-pc-trendcell');
                    tt.appendChild(sparkline(r.trend));
                    tr.appendChild(tt);
                    tb.appendChild(tr);
                });
            }));
            body.appendChild(el('p', 'lbi-pc-muted is-small', str.trendnote));
            if (d.periods.length) {
                body.appendChild(el('p', 'lbi-pc-label', str.periodsum));
                var grid = el('div', 'lbi-pc-periods');
                d.periods.forEach(function(p) {
                    var c = el('div', 'lbi-pc-period');
                    c.appendChild(el('strong', '', p.period));
                    c.appendChild(el('span', '', p.avg + ' ' + str.avg + ' · ' + p.n + ' ' + str.records));
                    grid.appendChild(c);
                });
                body.appendChild(grid);
            }
        }
    }

    /**
     * Rejected rows of an earlier upload.
     */
    function rejects() {
        var m = q('[data-region="rejectmodal"]');
        if (!m) {
            return;
        }
        var data = json('rejectsjson', {});
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="rejects"]');
            if (!b) {
                return;
            }
            var d = data[b.getAttribute('data-id')];
            if (!d) {
                return;
            }
            q('[data-region="rejtitle"]', m).textContent = d.title;
            var body = q('[data-region="rejbody"]', m);
            body.innerHTML = '';
            body.appendChild(table([[str.row], [str.username], [str.kpi], [str.date], [str.reason]], function(tb) {
                d.rows.forEach(function(r) {
                    var tr = el('tr');
                    [0, 1, 2, 3].forEach(function(i) {
                        tr.appendChild(el('td', '', String(r[i])));
                    });
                    tr.appendChild(el('td', 'lbi-pc-bad', r[4]));
                    tb.appendChild(tr);
                });
            }));
            if (d.more) {
                body.appendChild(el('p', 'lbi-pc-muted is-small', str.morerejects));
            }
            openModal(m);
        });
    }

    return {
        /**
         * Initialise.
         */
        init: function() {
            root = document.querySelector('[data-region="lbi-perfconfig"]');
            if (!root) {
                return;
            }
            str = json('strings', {});
            modals();
            learning();
            selectors();
            kpimodal();
            deletion();
            history();
            rejects();
        }
    };
});
