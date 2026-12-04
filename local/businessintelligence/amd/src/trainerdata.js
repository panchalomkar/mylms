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
 * Trainer & Business Data page: popups, searchable paginated tables, trainer picker, LMS session fetch,
 * duration calculation, learner feedback import wizard and the session feedback report.
 * Everything is validated again on the server.
 *
 * @module     local_businessintelligence/trainerdata
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var PAGESIZE = 10;
    var root = null;
    var str = {};
    var trainers = [];

    /**
     * Decode HTML entities that arrive escaped (e.g. "&amp;" -> "&"); the result is only used with textContent.
     *
     * @param {*} value
     * @return {*}
     */
    function plain(value) {
        if (typeof value !== 'string' || value.indexOf('&') < 0) {
            return value;
        }
        var map = {amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0'};
        var out = value;
        for (var i = 0; i < 3; i++) {
            var before = out;
            out = out.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, function(m, e) {
                if (e.charAt(0) === '#') {
                    var code = e.charAt(1).toLowerCase() === 'x' ? parseInt(e.substr(2), 16) : parseInt(e.substr(1), 10);
                    try {
                        return code > 0 ? String.fromCodePoint(code) : m;
                    } catch (err) {
                        return m;
                    }
                }
                var k = e.toLowerCase();
                return Object.prototype.hasOwnProperty.call(map, k) ? map[k] : m;
            });
            if (out === before) {
                break;
            }
        }
        return out;
    }

    /**
     * Element helper.
     *
     * @param {String} tag
     * @param {String} cls
     * @param {String|Number} text
     * @return {HTMLElement}
     */
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) {
            e.className = cls;
        }
        if (text !== undefined && text !== null) {
            e.textContent = String(plain(String(text)));
        }
        return e;
    }

    /**
     * Replace {$a->x} / {$a} placeholders.
     *
     * @param {String} s
     * @param {Object|String|Number} a
     * @return {String}
     */
    function fmt(s, a) {
        s = String(s || '');
        if (a !== null && typeof a === 'object') {
            Object.keys(a).forEach(function(k) {
                s = s.split('{$a->' + k + '}').join(String(a[k]));
            });
            return s;
        }
        return s.split('{$a}').join(String(a));
    }

    /**
     * Find inside the page.
     *
     * @param {String} sel
     * @param {HTMLElement} ctx
     * @return {HTMLElement}
     */
    function q(sel, ctx) {
        return (ctx || root).querySelector(sel);
    }

    /**
     * All matches.
     *
     * @param {String} sel
     * @param {HTMLElement} ctx
     * @return {HTMLElement[]}
     */
    function qa(sel, ctx) {
        return Array.prototype.slice.call((ctx || root).querySelectorAll(sel));
    }

    // ------------------------------------------------------------------------------------------------------------
    // Popups.
    // ------------------------------------------------------------------------------------------------------------

    var lastFocus = null;

    /**
     * Open a popup.
     *
     * @param {HTMLElement} m
     */
    function openModal(m) {
        if (!m) {
            return;
        }
        lastFocus = document.activeElement;
        m.hidden = false;
        document.body.classList.add('lbi-tx-noscroll');
        var f = m.querySelector('input:not([type=hidden]):not([readonly]), select, button.is-primary, button');
        if (f) {
            window.setTimeout(function() {
                f.focus();
            }, 30);
        }
    }

    /**
     * Close a popup.
     *
     * @param {HTMLElement} m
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
        if (m._onclose) {
            m._onclose();
        }
        if (lastFocus && lastFocus.focus) {
            lastFocus.focus();
        }
    }

    /**
     * Success popup.
     *
     * @param {String} message
     */
    function success(message) {
        var m = q('[data-region="successmodal"]');
        q('[data-region="smessage"]', m).textContent = message;
        openModal(m);
    }

    /**
     * Wire popups.
     */
    function bindModals() {
        qa('.lbi-tx-modal').forEach(function(m) {
            m.addEventListener('click', function(e) {
                if (e.target === m || e.target.closest('[data-action="close"]')) {
                    e.preventDefault();
                    closeModal(m);
                }
            });
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                var open = qa('.lbi-tx-modal').filter(function(x) {
                    return !x.hidden;
                });
                if (open.length) {
                    closeModal(open[open.length - 1]);
                }
            }
        });
        qa('.lbi-tx-modal[data-open="1"]').forEach(openModal);
        if (root.getAttribute('data-success')) {
            success(root.getAttribute('data-success'));
            if (window.history && window.history.replaceState) {
                var u = new URL(window.location.href);
                u.searchParams.delete('done');
                u.searchParams.delete('name');
                window.history.replaceState(null, '', u.toString());
            }
        }
        // Delete confirmations.
        var cm = q('[data-region="confirmmodal"]');
        var pending = null;
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="confirm"]');
            if (!b) {
                return;
            }
            e.preventDefault();
            pending = b;
            q('[data-region="ctitle"]', cm).textContent = b.getAttribute('data-title');
            q('[data-region="cmessage"]', cm).textContent = b.getAttribute('data-message');
            openModal(cm);
        });
        q('[data-action="confirmyes"]', cm).addEventListener('click', function() {
            if (!pending) {
                return;
            }
            var form = q('[data-region="form-' + pending.getAttribute('data-form') + '"]');
            if (form.elements.id) {
                form.elements.id.value = pending.getAttribute('data-id');
            }
            if (form.elements.kpi) {
                form.elements.kpi.value = pending.getAttribute('data-kpi');
            }
            this.disabled = true;
            form.submit();
        });
        // Edit trainer.
        var em = q('[data-region="editmodal"]');
        if (em) {
            root.addEventListener('click', function(e) {
                var b = e.target.closest('[data-action="edittrainer"]');
                if (!b) {
                    return;
                }
                q('[data-region="editid"]', em).value = b.getAttribute('data-id');
                q('[data-region="editname"]', em).value = b.getAttribute('data-name');
                q('[data-region="editemail"]', em).value = b.getAttribute('data-email');
                qa('.lbi-tx-field', em).forEach(function(f) {
                    f.classList.remove('has-error');
                    q('.lbi-tx-msg', f).textContent = '';
                });
                openModal(em);
            });
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Searchable, paginated tables.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Wire one list card.
     *
     * @param {HTMLElement} card
     */
    function bindList(card) {
        var table = q('[data-region="table"]', card);
        var pager = q('[data-region="pager"]', card);
        var search = q('[data-region="search"]', card);
        var empty = q('[data-region="empty"]', card);
        if (!table || !pager) {
            return;
        }
        var rows = qa('tbody > tr', table);
        var page = 1;
        var render = function() {
            var term = search ? search.value.trim().toLowerCase() : '';
            var match = rows.filter(function(r) {
                return !term || (r.getAttribute('data-search') || r.textContent.toLowerCase()).indexOf(term) !== -1;
            });
            var pages = Math.max(1, Math.ceil(match.length / PAGESIZE));
            page = Math.min(page, pages);
            rows.forEach(function(r) {
                r.hidden = true;
            });
            match.slice((page - 1) * PAGESIZE, page * PAGESIZE).forEach(function(r) {
                r.hidden = false;
            });
            if (empty) {
                empty.hidden = match.length > 0;
                if (!match.length && rows.length) {
                    empty.textContent = str.nomatch;
                }
            }
            pager.innerHTML = '';
            if (!rows.length) {
                return;
            }
            var from = match.length ? (page - 1) * PAGESIZE + 1 : 0;
            pager.appendChild(el('span', 'lbi-tx-pagerinfo', fmt(str.showing, {from: from,
                to: Math.min(page * PAGESIZE, match.length), total: match.length})));
            if (pages < 2) {
                return;
            }
            var nav = el('div', 'lbi-tx-pages');
            var add = function(label, p, disabled, active) {
                var b = el('button', 'lbi-tx-page' + (active ? ' is-active' : ''), label);
                b.type = 'button';
                b.disabled = disabled;
                if (active) {
                    b.setAttribute('aria-current', 'page');
                }
                b.addEventListener('click', function() {
                    page = p;
                    render();
                });
                nav.appendChild(b);
            };
            add('‹', page - 1, page === 1, false);
            var start = Math.max(1, Math.min(page - 2, pages - 4));
            for (var i = start; i <= Math.min(pages, start + 4); i++) {
                add(String(i), i, false, i === page);
            }
            add('›', page + 1, page === pages, false);
            pager.appendChild(nav);
        };
        if (search) {
            search.addEventListener('input', function() {
                page = 1;
                render();
            });
        }
        render();
    }

    // ------------------------------------------------------------------------------------------------------------
    // Form validation.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Message of an invalid control.
     *
     * @param {HTMLInputElement} i
     * @return {String}
     */
    function message(i) {
        var v = i.validity;
        if (v.valueMissing) {
            return i.type === 'hidden' ? str.choosetrainer : str.required;
        }
        if (v.typeMismatch && i.type === 'email') {
            return str.email;
        }
        if (v.tooShort) {
            return str.namelength;
        }
        if (v.rangeUnderflow || v.rangeOverflow || v.stepMismatch || v.badInput) {
            return str.attendees;
        }
        return i.validationMessage;
    }

    /**
     * Validate one control.
     *
     * @param {HTMLInputElement} i
     * @return {Boolean}
     */
    function check(i) {
        var f = i.closest('.lbi-tx-field');
        if (!f) {
            return true;
        }
        var ok = i.checkValidity();
        f.classList.toggle('has-error', !ok);
        i.setAttribute('aria-invalid', ok ? 'false' : 'true');
        var msg = q('.lbi-tx-msg', f);
        if (msg) {
            if (msg._help === undefined) {
                msg._help = ok ? msg.textContent : '';
            }
            msg.textContent = ok ? msg._help : message(i);
        }
        return ok;
    }

    /**
     * Wire validation of a form.
     *
     * @param {HTMLFormElement} form
     * @param {Function} extra additional check, returns false when invalid
     */
    function bindForm(form, extra) {
        var inputs = qa('.lbi-tx-input:not([readonly])', form);
        inputs.forEach(function(i) {
            i.addEventListener('blur', function() {
                check(i);
            });
            i.addEventListener('input', function() {
                if (i.closest('.lbi-tx-field') && i.closest('.lbi-tx-field').classList.contains('has-error')) {
                    check(i);
                }
            });
        });
        form.addEventListener('submit', function(e) {
            var first = null;
            inputs.forEach(function(i) {
                if (!check(i) && !first) {
                    first = i;
                }
            });
            if (extra && !extra() && !first) {
                first = q('[data-region="pickerinput"]', form);
            }
            if (first) {
                e.preventDefault();
                first.focus();
            } else {
                var b = q('button[type="submit"]', form);
                if (b) {
                    window.setTimeout(function() {
                        b.disabled = true;
                    }, 0);
                }
            }
        });
    }

    // ------------------------------------------------------------------------------------------------------------
    // CSV upload popup.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Wire the upload popup.
     */
    function bindUpload() {
        var m = q('[data-region="uploadmodal"]');
        if (!m) {
            return;
        }
        var form = q('[data-region="uploadform"]', m);
        var drop = q('[data-region="drop"]', m);
        var file = q('[data-region="file"]', m);
        var name = q('[data-region="dropname"]', m);
        var msg = q('[data-region="filemsg"]', m);
        qa('[data-action="openupload"]').forEach(function(b) {
            b.addEventListener('click', function() {
                openModal(m);
            });
        });
        var validate = function() {
            msg.textContent = '';
            drop.classList.remove('has-error', 'has-file');
            var f = file.files && file.files[0];
            if (!f) {
                name.textContent = str.dropfile;
                return false;
            }
            name.textContent = f.name + ' · ' + Math.max(1, Math.round(f.size / 1024)) + ' KB';
            if (!/\.csv$/i.test(f.name)) {
                msg.textContent = str.filetype;
            } else if (f.size > 5 * 1024 * 1024) {
                msg.textContent = str.filesize;
            } else {
                drop.classList.add('has-file');
                return true;
            }
            drop.classList.add('has-error');
            return false;
        };
        file.addEventListener('change', validate);
        ['dragenter', 'dragover'].forEach(function(ev) {
            drop.addEventListener(ev, function(e) {
                e.preventDefault();
                drop.classList.add('is-drag');
            });
        });
        ['dragleave', 'drop'].forEach(function(ev) {
            drop.addEventListener(ev, function() {
                drop.classList.remove('is-drag');
            });
        });
        drop.addEventListener('drop', function(e) {
            e.preventDefault();
            if (e.dataTransfer && e.dataTransfer.files.length) {
                file.files = e.dataTransfer.files;
                validate();
            }
        });
        form.addEventListener('submit', function(e) {
            if (!validate()) {
                e.preventDefault();
                if (!msg.textContent) {
                    msg.textContent = str.nofile;
                }
                drop.classList.add('has-error');
            }
        });
    }

    // ------------------------------------------------------------------------------------------------------------
    // Server calls.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Call the JSON endpoint.
     *
     * @param {String} action
     * @param {Object} params
     * @param {Object} body JSON body (POST) or null (GET)
     * @return {Promise}
     */
    function call(action, params, body) {
        var u = new URL(root.getAttribute('data-ajax'), window.location.href);
        u.searchParams.set('action', action);
        u.searchParams.set('sesskey', root.getAttribute('data-sesskey'));
        Object.keys(params || {}).forEach(function(k) {
            u.searchParams.set(k, params[k]);
        });
        var opts = {credentials: 'same-origin', headers: {'Accept': 'application/json'}};
        if (body) {
            opts.method = 'POST';
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        return window.fetch(u.toString(), opts).then(function(r) {
            return r.json();
        }).then(function(d) {
            if (d && d.error) {
                throw new Error(d.error);
            }
            return d;
        });
    }

    // ------------------------------------------------------------------------------------------------------------
    // Trainer picker and the session form.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Wire a trainer picker.
     *
     * @param {HTMLElement} picker
     * @param {HTMLFormElement} form
     * @param {Function} onpick called with the trainer (or null)
     * @return {Object} api
     */
    function bindPicker(picker, form, onpick) {
        var hidden = q('[data-region="' + picker.getAttribute('data-target') + '"]', form);
        var input = q('[data-region="pickerinput"]', picker);
        var list = q('[data-region="options"]', picker);
        var chip = q('[data-region="chip"]', picker);
        var typesel = q('[data-region="trainertype"]', form);
        var alltypes = picker.getAttribute('data-alltypes') === '1';
        var active = -1;
        var current = null;
        var matches = [];
        var type = function() {
            return typesel ? typesel.value : '';
        };
        var show = function(t) {
            current = t;
            hidden.value = t ? t.key : '';
            chip.hidden = !t;
            input.hidden = !!t;
            q('[data-region="chiptext"]', chip).textContent = t ? t.name + ' · ' + t.email + ' · ' + t.tid : '';
            if (onpick) {
                onpick(t);
            }
        };
        var render = function() {
            var term = input.value.trim().toLowerCase();
            matches = trainers.filter(function(t) {
                return (alltypes && !type() || t.type === type()) &&
                    (!term || (t.name + ' ' + t.email + ' ' + t.tid).toLowerCase().indexOf(term) !== -1);
            }).slice(0, 50);
            list.innerHTML = '';
            if (!matches.length) {
                list.appendChild(el('li', 'lbi-tx-option is-empty', str.notrainers));
            }
            matches.forEach(function(t, i) {
                var li = el('li', 'lbi-tx-option' + (i === active ? ' is-active' : ''));
                li.setAttribute('role', 'option');
                li.appendChild(el('span', 'lbi-tx-strong', t.name));
                li.appendChild(el('span', 'lbi-tx-muted is-small', t.email + ' · ' + t.tid));
                li.addEventListener('mousedown', function(e) {
                    e.preventDefault();
                    pick(t);
                });
                list.appendChild(li);
            });
            list.hidden = false;
        };
        var pick = function(t) {
            list.hidden = true;
            input.value = '';
            show(t);
            var f = picker.closest('.lbi-tx-field');
            if (f) {
                f.classList.remove('has-error');
            }
            if (picker.getAttribute('data-autosubmit') === '1') {
                form.submit();
            }
        };
        input.addEventListener('focus', function() {
            active = -1;
            render();
        });
        input.addEventListener('input', function() {
            active = 0;
            render();
        });
        input.addEventListener('blur', function() {
            window.setTimeout(function() {
                list.hidden = true;
            }, 120);
        });
        input.addEventListener('keydown', function(e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                active = Math.max(0, Math.min(matches.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
                render();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (matches[Math.max(0, active)]) {
                    pick(matches[Math.max(0, active)]);
                }
            }
        });
        q('[data-action="pickerchange"]', chip).addEventListener('click', function() {
            show(null);
            if (picker.getAttribute('data-autosubmit') === '1') {
                form.submit();
                return;
            }
            input.focus();
        });
        var initial = trainers.filter(function(t) {
            return t.key === hidden.value;
        })[0] || null;
        show(initial);
        return {
            reset: function() {
                if (current && type() && current.type !== type()) {
                    show(null);
                }
            },
            current: function() {
                return current;
            }
        };
    }

    /**
     * Wire the session form.
     *
     * @param {HTMLFormElement} form
     */
    function bindSessionForm(form) {
        var typesel = q('[data-region="trainertype"]', form);
        var lms = q('[data-region="lms"]', form);
        var lmssel = q('[data-region="lmsselect"]', form);
        var lmsmsg = q('[data-region="lmsmsg"]', form);
        var dur = q('[data-region="duration"]', form);
        var f = function(n) {
            return q('[data-region="f-' + n + '"]', form);
        };
        var lmsdata = [];
        var setlabel = function() {
            var t = typesel.value;
            var l = q('[data-region="pickerlabel"]', form);
            l.firstChild.textContent = l.getAttribute('data-' + t) + ' ';
            var il = q('[data-region="autoidlabel"]', form);
            il.textContent = il.getAttribute('data-' + t);
        };
        var calc = function() {
            var a = f('starttime').value;
            var b = f('endtime').value;
            if (!/^\d\d:\d\d$/.test(a) || !/^\d\d:\d\d$/.test(b)) {
                dur.value = '—';
                return;
            }
            var m = (parseInt(b.substr(0, 2), 10) * 60 + parseInt(b.substr(3), 10)) -
                (parseInt(a.substr(0, 2), 10) * 60 + parseInt(a.substr(3), 10));
            if (m <= 0) {
                m += 1440;
            }
            var h = Math.floor(m / 60);
            dur.value = (h ? h + 'h' : '') + (m % 60 ? ' ' + (m % 60) + 'm' : '');
            dur.value = dur.value.trim() + ' (' + fmt(str.minutes, m) + ')';
        };
        var loadLms = function(t) {
            lmssel.innerHTML = '';
            lmssel.appendChild(new Option(str.lmsmanual, ''));
            lmsdata = [];
            if (!t) {
                lms.hidden = true;
                return;
            }
            lms.hidden = false;
            lmssel.disabled = true;
            lmsmsg.textContent = str.loading;
            call('lmssessions', t.type === 'internal' ? {userid: t.key.substr(1)} : {extid: t.key.substr(1)}).then(function(d) {
                lmsdata = d.sessions || [];
                lmsdata.forEach(function(s, i) {
                    var o = new Option(s.name + ' · ' + s.sourcelabel + ' · ' + s.label + (s.recorded ? ' · ' + str.recorded : ''),
                        String(i));
                    o.disabled = s.recorded;
                    lmssel.appendChild(o);
                });
                lmssel.disabled = !lmsdata.length;
                lmsmsg.textContent = lmsdata.length ? fmt(str.lmsfound, lmsdata.length) : str.lmsnone;
                var ref = q('[data-region="sourceref"]', form).value;
                lmsdata.forEach(function(s, i) {
                    if (ref && s.ref === ref) {
                        lmssel.value = String(i);
                    }
                });
                return null;
            }).catch(function(e) {
                lmsmsg.textContent = e.message;
            });
        };
        var picker = bindPicker(q('[data-region="picker"]', form), form, function(t) {
            q('[data-region="autoname"]', form).value = t ? t.name : '';
            q('[data-region="autoemail"]', form).value = t ? t.email : '';
            q('[data-region="autoid"]', form).value = t ? t.tid : '';
            loadLms(t);
        });
        typesel.addEventListener('change', function() {
            setlabel();
            picker.reset();
            if (!picker.current()) {
                loadLms(null);
            }
        });
        lmssel.addEventListener('change', function() {
            var s = lmsdata[parseInt(lmssel.value, 10)];
            q('[data-region="source"]', form).value = s ? s.source : 'manual';
            q('[data-region="sourceref"]', form).value = s ? s.ref : '';
            if (!s) {
                return;
            }
            f('trainingname').value = s.name;
            f('trainingdate').value = s.date;
            f('starttime').value = s.start;
            f('endtime').value = s.end;
            f('mode').value = s.mode;
            if (s.attendees) {
                f('attendees').value = s.attendees;
            }
            calc();
        });
        ['starttime', 'endtime'].forEach(function(n) {
            f(n).addEventListener('input', calc);
            f(n).addEventListener('change', calc);
        });
        setlabel();
        calc();
        bindForm(form, function() {
            var ok = !!q('[data-region="trainerkey"]', form).value;
            var fld = q('[data-region="picker"]', form).closest('.lbi-tx-field');
            fld.classList.toggle('has-error', !ok);
            if (!ok) {
                q('.lbi-tx-msg', fld).textContent = str.choosetrainer;
            }
            return ok;
        });
    }

    // ------------------------------------------------------------------------------------------------------------
    // Learner feedback wizard.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Parse CSV text.
     *
     * @param {String} text
     * @return {Array[]}
     */
    function parseCsv(text) {
        text = text.replace(/^\uFEFF/, '');
        var first = text.split(/\r?\n/)[0] || '';
        var delim = (first.split(';').length > first.split(',').length) ? ';' : ',';
        var rows = [];
        var row = [];
        var cell = '';
        var quoted = false;
        for (var i = 0; i < text.length; i++) {
            var c = text[i];
            if (quoted) {
                if (c === '"' && text[i + 1] === '"') {
                    cell += '"';
                    i++;
                } else if (c === '"') {
                    quoted = false;
                } else {
                    cell += c;
                }
            } else if (c === '"') {
                quoted = true;
            } else if (c === delim) {
                row.push(cell);
                cell = '';
            } else if (c === '\n' || c === '\r') {
                if (c === '\r' && text[i + 1] === '\n') {
                    i++;
                }
                row.push(cell);
                rows.push(row);
                row = [];
                cell = '';
            } else {
                cell += c;
            }
        }
        if (cell !== '' || row.length) {
            row.push(cell);
            rows.push(row);
        }
        return rows.filter(function(r) {
            return r.join('').trim() !== '';
        });
    }

    var IDENTITY = {
        learnerid: ['learner id', 'learnerid', 'user name', 'username', 'user id', 'userid', 'employee id', 'learner'],
        firstname: ['first name', 'firstname', 'first'],
        lastname: ['last name', 'lastname', 'surname', 'last'],
        email: ['learner email id', 'learner email', 'email id', 'email', 'email address', 'e-mail'],
        comments: ['comments', 'comment', 'remarks', 'remark', 'feedback comments']
    };

    /**
     * Wire the wizard.
     */
    function bindWizard() {
        var m = q('[data-region="wizard"]');
        if (!m) {
            return;
        }
        var state = {};
        var err = q('[data-region="wizerror"]', m);
        var showError = function(t) {
            err.hidden = !t;
            q('span', err).textContent = t || '';
        };
        var step = function(n) {
            state.step = n;
            qa('[data-step]', m).forEach(function(s) {
                var k = parseInt(s.getAttribute('data-step'), 10);
                s.classList.toggle('is-active', k === n);
                s.classList.toggle('is-done', k < n);
            });
            qa('[data-pane]', m).forEach(function(p) {
                p.hidden = parseInt(p.getAttribute('data-pane'), 10) !== n;
            });
            showError('');
        };
        var status = function(info) {
            q('[data-region="wizstatus"]', m).textContent = info.status;
            q('[data-region="wizbatch"]', m).textContent = info.lastbatch;
        };
        var restart = function() {
            state.parsed = null;
            q('[data-region="fbfile"]', m).value = '';
            step(1);
        };
        m._onclose = function() {
            if (state.changed) {
                window.location.reload();
            }
        };
        var wicon = function(k) {
            var src = q('[data-region="wicons"] [data-icon="' + k + '"]', m);
            var i = el('span', 'lbi-tx-wicon');
            i.innerHTML = src ? src.innerHTML : '';
            return i;
        };
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="feedback"]');
            if (!b) {
                return;
            }
            var s = JSON.parse(b.getAttribute('data-session'));
            state = {session: s, step: 1};
            q('[data-region="wiztitle"]', m).textContent = fmt(str.wiztitle, s.training);
            var locked = q('[data-region="locked"]', m);
            locked.innerHTML = '';
            [[str.trainername, s.trainer, 'user'], [str.traineremail, s.email || '—', 'mail'],
                [str.trainingname, s.training, 'book'], [str.trainingdate, s.date, 'calendar'], [str.mode, s.mode, 'monitor'],
                [str.starttime, s.start, 'clock']].forEach(function(p) {
                var c = el('div', 'lbi-tx-lockcell has-icon');
                c.appendChild(wicon(p[2]));
                var w = el('div', 'lbi-tx-lockbody');
                w.appendChild(el('span', 'lbi-tx-locklabel', p[0]));
                w.appendChild(el('span', 'lbi-tx-lockvalue', p[1]));
                c.appendChild(w);
                locked.appendChild(c);
            });
            q('[data-region="wizstatus"]', m).textContent = str.loading;
            q('[data-region="wizbatch"]', m).textContent = '';
            call('session', {id: s.id}).then(status).catch(function(ex) {
                showError(ex.message);
            });
            restart();
            openModal(m);
        });
        qa('[data-action="restart"]', m).forEach(function(b) {
            b.addEventListener('click', restart);
        });
        q('[data-action="finish"]', m).addEventListener('click', function() {
            closeModal(m);
        });
        // Step 1: read the file.
        q('[data-region="fbfile"]', m).addEventListener('change', function() {
            var file = this.files && this.files[0];
            if (!file) {
                return;
            }
            if (!/\.csv$/i.test(file.name)) {
                showError(str.filetype);
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                showError(str.filesize);
                return;
            }
            var reader = new FileReader();
            reader.onload = function() {
                mapColumns(file.name, parseCsv(String(reader.result)));
            };
            reader.readAsText(file);
        });
        // Step 2: map columns.
        var mapColumns = function(filename, rows) {
            if (rows.length < 2) {
                showError(str.csvempty);
                return;
            }
            var header = rows[0].map(function(h) {
                return h.trim();
            });
            var ident = {};
            var qcols = [];
            header.forEach(function(h, i) {
                var low = h.toLowerCase().replace(/\s+/g, ' ');
                var found = null;
                Object.keys(IDENTITY).forEach(function(k) {
                    if (!found && ident[k] === undefined && IDENTITY[k].indexOf(low) !== -1) {
                        found = k;
                    }
                });
                if (found) {
                    ident[found] = i;
                } else if (h !== '') {
                    qcols.push(i);
                }
            });
            if (ident.learnerid === undefined && ident.email === undefined) {
                showError(str.noidentity);
                return;
            }
            if (!qcols.length) {
                showError(str.noquestions);
                return;
            }
            if (qcols.length > 5) {
                showError(fmt(str.toomanyq, qcols.length));
                return;
            }
            var data = rows.slice(1);
            state.parsed = {filename: filename, header: header, ident: ident, qcols: qcols, data: data};
            var body = q('[data-region="maprows"]', m);
            body.innerHTML = '';
            state.questions = qcols.map(function(ci, qi) {
                var text = header[ci].replace(/^q\s*\d+\s*[:.)-]\s*/i, '').trim() || header[ci];
                var vals = data.map(function(r) {
                    return (r[ci] || '').trim();
                }).filter(function(v) {
                    return v !== '';
                });
                // Guess the type from the answers: numbers = rating, mostly yes/no = yes/no, otherwise multiple choice.
                // Out-of-range answers are then reported as invalid rows instead of becoming options.
                var share = function(re) {
                    return vals.length ? vals.filter(function(v) {
                        return re.test(v);
                    }).length / vals.length : 0;
                };
                var type = 'mcq';
                if (share(/^-?\d+(\.\d+)?$/) >= 0.6) {
                    type = 'rating';
                } else if (share(/^(yes|no|y|n)$/i) >= 0.6) {
                    type = 'yesno';
                }
                var distinct = [];
                vals.forEach(function(v) {
                    if (distinct.indexOf(v) === -1 && distinct.length < 12) {
                        distinct.push(v);
                    }
                });
                var tr = el('tr');
                tr.appendChild(el('td', 'lbi-tx-strong', 'Q' + (qi + 1)));
                tr.appendChild(el('td', '', text));
                var sel = el('select', 'lbi-tx-input is-sm');
                [['rating', str.qtype_rating], ['yesno', str.qtype_yesno], ['mcq', str.qtype_mcq]].forEach(function(o) {
                    sel.appendChild(new Option(o[1], o[0], false, o[0] === type));
                });
                var td = el('td');
                td.appendChild(sel);
                tr.appendChild(td);
                var opt = el('input', 'lbi-tx-input is-sm');
                opt.type = 'text';
                opt.value = distinct.join(', ');
                opt.placeholder = str.optionsph;
                var td2 = el('td');
                var dash = el('span', 'lbi-tx-muted', '—');
                td2.appendChild(opt);
                td2.appendChild(dash);
                tr.appendChild(td2);
                tr.appendChild(el('td', 'lbi-tx-muted', vals.slice(0, 2).join(' · ') || '—'));
                var def = {text: text, type: type, sel: sel, opt: opt};
                var sync = function() {
                    def.type = sel.value;
                    opt.hidden = def.type !== 'mcq';
                    dash.hidden = def.type === 'mcq';
                };
                sel.addEventListener('change', sync);
                sync();
                body.appendChild(tr);
                return def;
            });
            var names = Object.keys(ident).map(function(k) {
                return header[ident[k]];
            });
            q('[data-region="identity"]', m).textContent = fmt(str.identity, names.join(', '));
            step(2);
        };
        var payload = function() {
            var p = state.parsed;
            var col = function(r, k) {
                return p.ident[k] === undefined ? '' : (r[p.ident[k]] || '').trim();
            };
            return {
                filename: p.filename,
                questions: state.questions.map(function(d) {
                    return {text: d.text, type: d.type, options: d.type === 'mcq' ? d.opt.value.split(',').map(function(o) {
                        return o.trim();
                    }).filter(function(o) {
                        return o !== '';
                    }) : []};
                }),
                rows: p.data.map(function(r, i) {
                    return {row: i + 2, learnerid: col(r, 'learnerid'), firstname: col(r, 'firstname'),
                        lastname: col(r, 'lastname'), email: col(r, 'email'), comments: col(r, 'comments'),
                        answers: p.qcols.map(function(ci) {
                            return (r[ci] || '').trim();
                        })};
                })
            };
        };
        // Step 3: validate on the server.
        q('[data-action="validate"]', m).addEventListener('click', function() {
            var bad = state.questions.filter(function(d) {
                return d.type === 'mcq' && d.opt.value.split(',').filter(function(o) {
                    return o.trim() !== '';
                }).length < 2;
            });
            if (bad.length) {
                showError(str.mcqoptions);
                return;
            }
            var btn = this;
            btn.disabled = true;
            state.payload = payload();
            call('checkfeedback', {id: state.session.id}, state.payload).then(function(d) {
                btn.disabled = false;
                var stats = q('[data-region="checkstats"]', m);
                stats.innerHTML = '';
                [[d.counts.total, str.c_total, 'total'], [d.counts.duplicate, str.c_duplicate, 'duplicate'],
                    [d.counts.eligible, str.c_eligible, 'eligible'], [d.counts.invalid, str.c_invalid, 'invalid']]
                    .forEach(function(c) {
                    var s = el('div', 'lbi-tx-stat is-plain is-' + c[2]);
                    var ic = wicon(c[2]);
                    ic.className = 'lbi-tx-staticon';
                    s.appendChild(ic);
                    var w = el('div');
                    w.appendChild(el('div', 'lbi-tx-statvalue', c[0]));
                    w.appendChild(el('div', 'lbi-tx-statlabel', c[1]));
                    s.appendChild(w);
                    stats.appendChild(s);
                });
                var body = q('[data-region="checkrows"]', m);
                body.innerHTML = '';
                d.rows.forEach(function(r) {
                    var tr = el('tr');
                    tr.appendChild(el('td', '', r.row));
                    tr.appendChild(el('td', '', r.learnerid || '—'));
                    tr.appendChild(el('td', '', r.email || '—'));
                    tr.appendChild(el('td', 'lbi-tx-muted', r.answers.map(function(a) {
                        return a.value;
                    }).join(' · ') || '—'));
                    var td = el('td');
                    td.appendChild(el('span', 'lbi-tx-badge is-xs is-st-' + r.status, str['st_' + r.status]));
                    tr.appendChild(td);
                    tr.appendChild(el('td', 'lbi-tx-muted', r.reason || '—'));
                    body.appendChild(tr);
                });
                var ib = q('[data-action="import"]', m);
                q('[data-region="importlabel"]', ib).textContent = fmt(str.importn, d.counts.eligible);
                ib.disabled = !d.counts.eligible;
                step(3);
                return null;
            }).catch(function(ex) {
                btn.disabled = false;
                showError(ex.message);
            });
        });
        // Step 4: import.
        q('[data-action="import"]', m).addEventListener('click', function() {
            var btn = this;
            btn.disabled = true;
            call('importfeedback', {id: state.session.id}, state.payload).then(function(d) {
                state.changed = true;
                status(d.session);
                q('[data-region="importsummary"]', m).textContent = d.summary;
                var body = q('[data-region="qsummary"]', m);
                body.innerHTML = '';
                d.questions.forEach(function(x, i) {
                    var tr = el('tr');
                    tr.appendChild(el('td', '', 'Q' + (i + 1) + ': ' + x.text));
                    tr.appendChild(el('td', '', x.type));
                    tr.appendChild(el('td', 'lbi-tx-muted', x.options));
                    body.appendChild(tr);
                });
                step(4);
                return null;
            }).catch(function(ex) {
                btn.disabled = false;
                showError(ex.message);
            });
        });
    }

    // ------------------------------------------------------------------------------------------------------------
    // Training reports.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Small table.
     *
     * @param {String[]} heads
     * @param {Array[]} rows cells: string or {lines: [[label, value]]}
     * @return {HTMLElement}
     */
    function smallTable(heads, rows) {
        var wrap = el('div', 'lbi-tx-tablewrap');
        var t = el('table', 'lbi-tx-table');
        var tr = el('tr');
        heads.forEach(function(h) {
            tr.appendChild(el('th', '', h));
        });
        var thead = el('thead');
        thead.appendChild(tr);
        t.appendChild(thead);
        var tb = el('tbody');
        rows.forEach(function(r) {
            var row = el('tr');
            r.forEach(function(c) {
                var td = el('td');
                if (c && c.lines) {
                    c.lines.forEach(function(l) {
                        var d = el('div', 'lbi-tx-answer');
                        d.appendChild(el('span', 'lbi-tx-muted', l[0] + ': '));
                        d.appendChild(el('strong', '', l[1]));
                        td.appendChild(d);
                    });
                } else if (c && c.badge) {
                    td.appendChild(el('span', 'lbi-tx-badge is-xs is-internal', c.badge));
                } else {
                    td.textContent = c === '' || c === null || c === undefined ? '—' : String(c);
                }
                row.appendChild(td);
            });
            tb.appendChild(row);
        });
        t.appendChild(tb);
        wrap.appendChild(t);
        return wrap;
    }

    /**
     * Wire the reports tab.
     */
    function bindReports() {
        var form = q('[data-region="filters"]');
        if (!form) {
            return;
        }
        qa('[data-autosubmit="1"]', form).forEach(function(i) {
            if (i.matches('select, input')) {
                i.addEventListener('change', function() {
                    if (i.matches('[data-region="trainertype"]')) {
                        q('[data-region="trainerkey"]', form).value = '';
                    }
                    form.submit();
                });
            }
        });
        bindPicker(q('[data-region="picker"]', form), form, null);
        var m = q('[data-region="detailmodal"]');
        root.addEventListener('click', function(e) {
            var b = e.target.closest('[data-action="detail"]');
            if (!b) {
                return;
            }
            var body = q('[data-region="dbody"]', m);
            body.innerHTML = '';
            body.appendChild(el('p', 'lbi-tx-muted', str.loading));
            q('[data-region="dtitle"]', m).textContent = '';
            openModal(m);
            call('detail', {id: b.getAttribute('data-id')}).then(function(d) {
                q('[data-region="dtitle"]', m).textContent = d.title;
                body.innerHTML = '';
                var dicon = function(k) {
                    var src = q('[data-region="dicons"] [data-icon="' + k + '"]', m);
                    return src ? src.innerHTML : '';
                };
                var heading = function(text, k) {
                    var h = el('h4', 'lbi-tx-h3 lbi-tx-dhead');
                    var i = el('span', 'lbi-tx-dheadicon');
                    i.innerHTML = dicon(k);
                    h.appendChild(i);
                    h.appendChild(el('span', '', text));
                    return h;
                };
                var none = function(text) {
                    var p = el('div', 'lbi-tx-dempty');
                    var i = el('span', 'lbi-tx-dheadicon is-muted');
                    i.innerHTML = dicon('empty');
                    p.appendChild(i);
                    p.appendChild(el('span', '', text));
                    return p;
                };
                var stats = el('div', 'lbi-tx-stats is-4 is-compact');
                [[d.mode, str.mode, 'mode'], [d.time, str.time, 'time'], [d.duration, str.duration, 'duration'],
                    [d.participants, str.participants, 'participants']]
                    .forEach(function(c) {
                        var s = el('div', 'lbi-tx-stat is-plain');
                        var ic = el('span', 'lbi-tx-staticon');
                        ic.innerHTML = dicon(c[2]);
                        s.appendChild(ic);
                        var w = el('div');
                        w.appendChild(el('div', 'lbi-tx-statvalue', c[0]));
                        w.appendChild(el('div', 'lbi-tx-statlabel', c[1]));
                        s.appendChild(w);
                        stats.appendChild(s);
                    });
                body.appendChild(stats);
                body.appendChild(heading(str.fbsummary, 'summary'));
                if (d.summary.length) {
                    body.appendChild(smallTable([str.question, str.type, str.responses, str.avgdist], d.summary.map(function(s) {
                        return [s.q, s.type, s.n, s.value];
                    })));
                } else {
                    body.appendChild(none(d.legacy ? fmt(str.legacyrating, d.legacy) : str.nofeedback));
                }
                body.appendChild(heading(str.individual, 'individual'));
                if (d.responses.length) {
                    body.appendChild(smallTable([str.learnerid, str.fbdate, str.source, str.responsescol, str.comments,
                        str.importref], d.responses.map(function(r) {
                        return [r.learnerid, r.date, {badge: str.learner}, {lines: r.lines.map(function(l) {
                            return [l.q, l.value];
                        })}, r.comments, r.ref];
                    })));
                } else {
                    body.appendChild(none(str.nofeedback));
                }
                return null;
            }).catch(function(ex) {
                body.innerHTML = '';
                body.appendChild(el('div', 'lbi-tx-alert is-error', ex.message));
            });
        });
    }

    return {
        /**
         * Initialise.
         */
        init: function() {
            root = document.querySelector('[data-region="lbi-trainerdata"]');
            if (!root) {
                return;
            }
            try {
                str = JSON.parse(q('[data-region="strings"]').textContent);
                trainers = JSON.parse(q('[data-region="trainers"]').textContent);
            } catch (e) {
                str = str || {};
            }
            bindModals();
            qa('[data-region="list"]').forEach(bindList);
            qa('[data-region="txform"]').forEach(function(f) {
                bindForm(f);
            });
            var sf = q('[data-region="sessionform"]');
            if (sf) {
                bindSessionForm(sf);
            }
            bindUpload();
            bindWizard();
            bindReports();
        }
    };
});
