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
 * Report exports (PDF / CSV built on the server with title, applied filters and figures) and the
 * "Send over Email" popup: send now or on a schedule (daily / weekly / monthly at a chosen time).
 *
 * Pages tell this module what is on screen through root.lbiState (filters, set by the filters module) and
 * root.lbiView() (level / path of the page).
 *
 * @module     local_businessintelligence/reportmail
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/str', 'local_businessintelligence/filters'], function(Ajax, Str, Filters) {

    var STRINGS = ['rm_title', 'rm_compose', 'rm_schedules', 'rm_reporttitle', 'rm_subject', 'rm_recipients',
        'rm_recipients_ph', 'rm_recipients_hint', 'rm_message', 'rm_message_ph', 'rm_format', 'rm_pdf', 'rm_xlsx', 'rm_csv',
        'rm_filtered', 'rm_filtered_hint', 'rm_filtered_off', 'rm_schedule_toggle', 'rm_schedule_hint', 'rm_frequency',
        'rm_daily', 'rm_weekly', 'rm_monthly', 'rm_onday', 'rm_ondate', 'rm_attime', 'rm_lastday', 'rm_sendnow',
        'rm_schedulebtn', 'rm_updatebtn', 'rm_reset', 'rm_cancel', 'rm_editing', 'rm_canceledit', 'rm_noschedules',
        'rm_noschedules_hint', 'rm_next', 'rm_last', 'rm_paused', 'rm_active', 'rm_edit', 'rm_delete', 'rm_pause',
        'rm_resume', 'rm_confirmdelete', 'rm_yesdelete', 'rm_recipientscount', 'rm_sending', 'rm_saving',
        'rm_err_bademail1', 'rm_err_norecipient', 'rm_tz', 'rm_page', 'rm_block', 'rm_preview', 'rm_downloading',
        'rm_genericerror', 'rm_subject_default', 'rm_addrecipient', 'rm_removerecipient', 'rm_status', 'rm_newschedule',
        'rm_f_range', 'rm_f_department', 'rm_f_designation', 'rm_f_branch', 'rm_f_manager',
        'rm_f_competency', 'rm_f_all', 'rm_desc_daily', 'rm_desc_weekly', 'rm_desc_monthly', 'rm_desc_monthlylast', 'heading', 'report_learning', 'report_sessions',
        'report_learningpaths', 'report_trainer', 'report_skillgap', 'report_ojt', 'report_roleplay', 'report_outcome'];
    var WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    var str = {};
    var wd = [];
    var icons = {};
    var cfg = null;
    var loading = null;
    var docBound = false;

    /**
     * Settings and icons printed by the page (reportmail::ui_html()).
     *
     * @return {Object}
     */
    function config() {
        if (cfg) {
            return cfg;
        }
        var n = document.querySelector('[data-region="lbi-rm-config"]');
        cfg = {can: false, email: '', sesskey: (window.M && M.cfg && M.cfg.sesskey) || '', tz: '',
            exporturl: (window.M && M.cfg ? M.cfg.wwwroot : '') + '/local/businessintelligence/export.php'};
        if (n) {
            cfg.can = n.getAttribute('data-canemail') === '1';
            cfg.email = n.getAttribute('data-email') || '';
            cfg.sesskey = n.getAttribute('data-sesskey') || cfg.sesskey;
            cfg.tz = n.getAttribute('data-tz') || '';
            cfg.exporturl = n.getAttribute('data-exporturl') || cfg.exporturl;
            n.querySelectorAll('[data-icon]').forEach(function(i) {
                icons[i.getAttribute('data-icon')] = i.innerHTML;
            });
        }
        return cfg;
    }

    /**
     * Strings (once).
     *
     * @return {Promise}
     */
    function ready() {
        if (!loading) {
            config();
            var req = STRINGS.map(function(k) {
                return {key: k, component: 'local_businessintelligence'};
            }).concat(WEEKDAYS.map(function(k) {
                return {key: k, component: 'calendar'};
            }));
            loading = Str.get_strings(req).then(function(s) {
                STRINGS.forEach(function(k, i) {
                    str[k] = s[i];
                });
                wd = s.slice(STRINGS.length);
                return null;
            });
        }
        return loading;
    }

    /**
     * Element helper.
     *
     * @param {String} tag
     * @param {String} cls
     * @param {String} text
     * @return {HTMLElement}
     */
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) {
            n.className = cls;
        }
        if (text !== undefined && text !== null) {
            n.textContent = text;
        }
        return n;
    }

    /**
     * Element with a leading icon.
     *
     * @param {String} tag
     * @param {String} cls
     * @param {String} icon
     * @param {String} text
     * @return {HTMLElement}
     */
    function iel(tag, cls, icon, text) {
        var n = el(tag, cls);
        if (icon && icons[icon]) {
            n.insertAdjacentHTML('beforeend', icons[icon]);
        }
        if (text !== undefined) {
            n.appendChild(el('span', '', text));
        }
        return n;
    }

    /**
     * Replace {$a} / {$a->x} placeholders.
     *
     * @param {String} s
     * @param {*} a
     * @return {String}
     */
    function fmt(s, a) {
        s = String(s || '');
        if (a !== null && typeof a === 'object') {
            Object.keys(a).forEach(function(k) {
                s = s.split('{$a->' + k + '}').join(a[k]);
            });
            return s;
        }
        return s.split('{$a}').join(a);
    }

    /**
     * Current filters of a page.
     *
     * @param {HTMLElement} root
     * @return {Object}
     */
    function state(root) {
        var s = root.lbiState || Filters.DEFAULTS || {};
        var out = {};
        ['range', 'department', 'designation', 'branch', 'manager', 'competency', 'from', 'to'].forEach(function(k) {
            out[k] = s[k] === undefined ? '' : s[k];
        });
        return out;
    }

    /**
     * Current view (level / path) of a page.
     *
     * @param {HTMLElement} root
     * @param {String} source
     * @return {Object}
     */
    function view(root, source) {
        if (source !== 'page' || typeof root.lbiView !== 'function') {
            return {};
        }
        return root.lbiView() || {};
    }

    /**
     * Report name.
     *
     * @param {String} report
     * @return {String}
     */
    function reportName(report) {
        return report === 'dashboard' ? str.heading : (str['report_' + report] || report);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Downloads.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Download the report as PDF or CSV (generated on the server).
     *
     * @param {HTMLElement} root page root
     * @param {String} report
     * @param {String} format pdf|csv
     * @param {String} source block|page
     */
    function download(root, report, format, source) {
        var c = config();
        var v = view(root, source);
        var extra = {sesskey: c.sesskey, report: report, format: format, source: source};
        if (v.level) {
            extra.level = v.level;
            extra.dept = v.dept || '';
            extra.desig = v.desig || '';
        }
        if (v.path && v.path.length) {
            extra.path = JSON.stringify(v.path);
        }
        if (v.stype && v.stype !== 'all') {
            extra.stype = v.stype;
        }
        if (v.tkind && v.tkind !== 'all') {
            extra.tkind = v.tkind;
        }
        var url = c.exporturl + '?' + Filters.query(state(root), extra);
        var a = document.createElement('a');
        a.href = url;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        window.setTimeout(function() {
            a.remove();
        }, 500);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Popup.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Web service call.
     *
     * @param {String} action
     * @param {Object} payload
     * @return {Promise}
     */
    function call(action, payload) {
        return Ajax.call([{methodname: 'local_businessintelligence_report_mail',
            args: {action: action, payload: JSON.stringify(payload || {})}}])[0].then(function(r) {
            return JSON.parse(r.data);
        });
    }

    /**
     * 12-hour label of minutes after midnight.
     *
     * @param {Number} t
     * @return {String}
     */
    function timeLabel(t) {
        var h = Math.floor(t / 60);
        var m = t % 60;
        return ((h % 12) || 12) + ':' + (m < 10 ? '0' : '') + m + ' ' + (h < 12 ? 'AM' : 'PM');
    }

    /**
     * Open the popup.
     *
     * @param {HTMLElement} root page root
     * @param {String} report
     * @param {String} source block|page
     * @param {String} scope current level title ('' = none)
     */
    function open(root, report, source, scope) {
        ready().then(function() {
            build(root, report, source, scope || '');
            return null;
        }).catch(function() {
            return null;
        });
    }

    /**
     * Build and show the popup.
     *
     * @param {HTMLElement} root
     * @param {String} report
     * @param {String} source
     * @param {String} scope
     */
    function build(root, report, source, scope) {
        var host = root.closest('.lbi') || root;
        var old = host.querySelector('.lbi-rm-modal');
        if (old) {
            old.remove();
        }
        var lastFocus = document.activeElement;
        var name = reportName(report);
        var today = new Date();
        var dateLabel = today.toLocaleDateString(undefined, {day: 'numeric', month: 'short', year: 'numeric'});
        var defaults = {
            id: 0,
            title: name,
            subject: fmt(str.rm_subject_default, {title: name + (scope && source === 'page' && scope.indexOf(name) !== 0 ?
                ' · ' + scope : ''), date: dateLabel}),
            recipients: config().email ? [config().email] : [],
            message: '',
            format: 'pdf',
            usefilters: 1,
            schedule: false,
            frequency: 'weekly',
            weekday: 1,
            monthday: 1,
            timeofday: 540
        };
        var data = JSON.parse(JSON.stringify(defaults));

        var modal = el('div', 'lbi-tx-modal lbi-rm-modal');
        var dlg = el('div', 'lbi-tx-dialog is-lg lbi-rm');
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-modal', 'true');
        dlg.setAttribute('aria-labelledby', 'lbi-rm-title');
        modal.appendChild(dlg);

        // Head.
        var head = el('div', 'lbi-tx-mhead');
        var hl = el('div', 'lbi-rm-headtext');
        var h3 = iel('h3', 'lbi-rm-h3', 'mail', str.rm_title);
        h3.id = 'lbi-rm-title';
        hl.appendChild(h3);
        hl.appendChild(el('p', 'lbi-rm-headsub', name + (scope && source === 'page' && scope !== name ? ' · ' + scope : '')));
        head.appendChild(hl);
        var close = el('button', 'lbi-tx-close');
        close.type = 'button';
        close.setAttribute('aria-label', str.rm_cancel);
        close.innerHTML = icons.x || '×';
        head.appendChild(close);
        dlg.appendChild(head);

        // Tabs.
        var tabs = el('div', 'lbi-rm-tabs');
        tabs.setAttribute('role', 'tablist');
        var tCompose = iel('button', 'lbi-rm-tab', 'send', str.rm_compose);
        var tList = iel('button', 'lbi-rm-tab', 'calendar-clock', str.rm_schedules);
        var countBadge = el('span', 'lbi-rm-count', '');
        countBadge.hidden = true;
        tList.appendChild(countBadge);
        [tCompose, tList].forEach(function(t) {
            t.type = 'button';
            t.setAttribute('role', 'tab');
            tabs.appendChild(t);
        });
        dlg.appendChild(tabs);

        var body = el('div', 'lbi-tx-mbody lbi-rm-body');
        var compose = el('div', 'lbi-rm-pane');
        var listPane = el('div', 'lbi-rm-pane');
        body.appendChild(compose);
        body.appendChild(listPane);
        dlg.appendChild(body);

        var foot = el('div', 'lbi-tx-mactions lbi-rm-foot');
        dlg.appendChild(foot);

        var banner = el('div', 'lbi-rm-banner');
        banner.hidden = true;

        // ---- Compose form ----
        var editBar = el('div', 'lbi-rm-editbar');
        editBar.hidden = true;
        compose.appendChild(editBar);
        compose.appendChild(banner);

        var errors = {};
        /**
         * Field wrapper.
         *
         * @param {String} key
         * @param {String} label
         * @param {String} icon
         * @param {HTMLElement} control
         * @param {String} cls
         * @return {HTMLElement}
         */
        function field(key, label, icon, control, cls) {
            var w = el('div', 'lbi-rm-field' + (cls ? ' ' + cls : ''));
            var l = iel('label', 'lbi-rm-label', icon, label);
            if (control.id) {
                l.htmlFor = control.id;
            }
            w.appendChild(l);
            w.appendChild(control);
            var e = el('span', 'lbi-tx-msg is-error lbi-rm-error');
            e.hidden = true;
            w.appendChild(e);
            errors[key] = e;
            return w;
        }

        var uid = 'lbi-rm-' + Date.now();
        var grid = el('div', 'lbi-rm-grid');
        var iTitle = el('input', 'lbi-tx-input');
        iTitle.id = uid + '-title';
        iTitle.maxLength = 200;
        var iSubject = el('input', 'lbi-tx-input');
        iSubject.id = uid + '-subject';
        iSubject.maxLength = 250;
        grid.appendChild(field('title', str.rm_reporttitle, 'file-text', iTitle));
        grid.appendChild(field('subject', str.rm_subject, 'mail', iSubject));
        compose.appendChild(grid);

        // Recipients (chips).
        var chipBox = el('div', 'lbi-rm-chips');
        var chipInput = el('input', 'lbi-rm-chipinput');
        chipInput.id = uid + '-to';
        chipInput.type = 'email';
        chipInput.setAttribute('autocomplete', 'email');
        chipInput.placeholder = str.rm_recipients_ph;
        chipBox.appendChild(chipInput);
        var toField = field('recipients', str.rm_recipients, 'users', chipBox);
        toField.appendChild(el('span', 'lbi-rm-hint', str.rm_recipients_hint));
        compose.appendChild(toField);

        var iMsg = el('textarea', 'lbi-tx-input lbi-rm-textarea');
        iMsg.id = uid + '-msg';
        iMsg.rows = 3;
        iMsg.maxLength = 4000;
        iMsg.placeholder = str.rm_message_ph;
        compose.appendChild(field('message', str.rm_message, 'pencil', iMsg));

        // Format + filters.
        var row = el('div', 'lbi-rm-grid');
        var fmtSeg = el('div', 'lbi-pc-seg lbi-rm-seg');
        fmtSeg.setAttribute('role', 'radiogroup');
        var fmtBtns = {};
        var formats = [['pdf', 'file-text', str.rm_pdf], ['xlsx', 'file-spreadsheet', str.rm_xlsx], ['csv', 'download', str.rm_csv]];
        formats.forEach(function(f) {
            var b = iel('button', 'lbi-pc-segbtn', f[1], f[2]);
            b.type = 'button';
            b.setAttribute('role', 'radio');
            b.addEventListener('click', function() {
                data.format = f[0];
                paint();
            });
            fmtBtns[f[0]] = b;
            fmtSeg.appendChild(b);
        });
        row.appendChild(field('format', str.rm_format, 'download', fmtSeg));

        var filt = el('div', 'lbi-rm-filterbox');
        var sw = switchEl(str.rm_filtered, function(on) {
            data.usefilters = on ? 1 : 0;
            paint();
        });
        filt.appendChild(sw.wrap);
        var chipsView = el('div', 'lbi-rm-fchips');
        filt.appendChild(chipsView);
        row.appendChild(field('usefilters', str.rm_filtered_hint, 'sliders-horizontal', filt));
        compose.appendChild(row);

        // Schedule box.
        var sbox = el('div', 'lbi-rm-schedbox');
        var ssw = switchEl(str.rm_schedule_toggle, function(on) {
            data.schedule = on;
            paint();
        }, str.rm_schedule_hint);
        sbox.appendChild(ssw.wrap);
        var sfields = el('div', 'lbi-rm-schedfields');
        var freqSeg = el('div', 'lbi-pc-seg lbi-rm-seg');
        var freqBtns = {};
        [['daily', str.rm_daily], ['weekly', str.rm_weekly], ['monthly', str.rm_monthly]].forEach(function(f) {
            var b = iel('button', 'lbi-pc-segbtn', 'repeat', f[1]);
            b.type = 'button';
            b.setAttribute('role', 'radio');
            b.addEventListener('click', function() {
                data.frequency = f[0];
                paint();
            });
            freqBtns[f[0]] = b;
            freqSeg.appendChild(b);
        });
        sfields.appendChild(field('frequency', str.rm_frequency, 'repeat', freqSeg));

        var dayWrap = el('div', 'lbi-rm-days');
        var dayBtns = [];
        [1, 2, 3, 4, 5, 6, 0].forEach(function(d) {
            var b = el('button', 'lbi-rm-day', String(wd[d] || '').substr(0, 3));
            b.type = 'button';
            b.title = wd[d] || '';
            b.addEventListener('click', function() {
                data.weekday = d;
                paint();
            });
            dayBtns[d] = b;
            dayWrap.appendChild(b);
        });
        var dayField = field('weekday', str.rm_onday, 'calendar', dayWrap);
        sfields.appendChild(dayField);

        var mSel = el('select', 'lbi-tx-input');
        mSel.id = uid + '-mday';
        for (var md = 1; md <= 28; md++) {
            var o = el('option', '', String(md));
            o.value = String(md);
            mSel.appendChild(o);
        }
        var ol = el('option', '', str.rm_lastday);
        ol.value = '0';
        mSel.appendChild(ol);
        mSel.addEventListener('change', function() {
            data.monthday = parseInt(mSel.value, 10) || 0;
            paint();
        });
        var mField = field('monthday', str.rm_ondate, 'calendar', mSel);
        sfields.appendChild(mField);

        var tSel = el('select', 'lbi-tx-input');
        tSel.id = uid + '-time';
        for (var t = 0; t < 1440; t += 15) {
            var to = el('option', '', timeLabel(t));
            to.value = String(t);
            tSel.appendChild(to);
        }
        tSel.addEventListener('change', function() {
            data.timeofday = parseInt(tSel.value, 10) || 0;
            paint();
        });
        sfields.appendChild(field('timeofday', str.rm_attime, 'clock', tSel));
        var summary = iel('p', 'lbi-rm-schedsum', 'calendar-clock', '');
        sfields.appendChild(summary);
        sbox.appendChild(sfields);
        compose.appendChild(sbox);

        // Footer buttons.
        var bReset = iel('button', 'lbi-tx-btn is-outline lbi-rm-reset', 'rotate-ccw', str.rm_reset);
        var spacer = el('span', 'lbi-rm-spacer');
        var bSend = iel('button', 'lbi-tx-btn is-outline', 'send', str.rm_sendnow);
        var bSched = iel('button', 'lbi-tx-btn is-primary', 'calendar-clock', str.rm_schedulebtn);
        [bReset, bSend, bSched].forEach(function(b) {
            b.type = 'button';
        });
        foot.appendChild(bReset);
        foot.appendChild(spacer);
        foot.appendChild(bSend);
        foot.appendChild(bSched);

        /**
         * Switch control.
         *
         * @param {String} label
         * @param {Function} onchange
         * @param {String} hint
         * @return {Object} {wrap, input}
         */
        function switchEl(label, onchange, hint) {
            var wrap = el('label', 'lbi-pc-switch lbi-rm-switch');
            var input = el('input');
            input.type = 'checkbox';
            wrap.appendChild(input);
            var ui = el('span', 'lbi-pc-switchui');
            ui.setAttribute('aria-hidden', 'true');
            wrap.appendChild(ui);
            var txt = el('span');
            txt.appendChild(el('strong', '', label));
            if (hint) {
                txt.appendChild(el('span', 'lbi-pc-muted is-small', hint));
            }
            wrap.appendChild(txt);
            input.addEventListener('change', function() {
                onchange(input.checked);
            });
            return {wrap: wrap, input: input};
        }

        /**
         * Add recipient chips from text.
         *
         * @param {String} text
         * @return {Boolean} all valid
         */
        function addRecipients(text) {
            var bad = [];
            String(text || '').split(/[\s,;]+/).forEach(function(e) {
                e = e.trim().toLowerCase();
                if (!e) {
                    return;
                }
                if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e)) {
                    bad.push(e);
                    return;
                }
                if (data.recipients.indexOf(e) === -1) {
                    data.recipients.push(e);
                }
            });
            // Keep only what could not be added, so it can be corrected.
            chipInput.value = bad.join(', ');
            if (bad.length) {
                showError('recipients', fmt(str.rm_err_bademail1, bad.join(', ')));
            }
            paintChips();
            return !bad.length;
        }

        /**
         * Recipient chips.
         */
        function paintChips() {
            chipBox.querySelectorAll('.lbi-rm-chip').forEach(function(c) {
                c.remove();
            });
            data.recipients.forEach(function(e) {
                var c = el('span', 'lbi-rm-chip');
                c.appendChild(el('span', '', e));
                var x = el('button', 'lbi-rm-chipx');
                x.type = 'button';
                x.setAttribute('aria-label', fmt(str.rm_removerecipient, e));
                x.innerHTML = icons.x || '×';
                x.addEventListener('click', function() {
                    data.recipients = data.recipients.filter(function(r) {
                        return r !== e;
                    });
                    paintChips();
                    chipInput.focus();
                });
                c.appendChild(x);
                chipBox.insertBefore(c, chipInput);
            });
        }
        chipBox.addEventListener('click', function(e) {
            if (e.target === chipBox) {
                chipInput.focus();
            }
        });
        chipInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ',' || e.key === ';' || e.key === ' ') {
                if (chipInput.value.trim() !== '') {
                    e.preventDefault();
                    clearError('recipients');
                    addRecipients(chipInput.value);
                }
            } else if (e.key === 'Backspace' && chipInput.value === '' && data.recipients.length) {
                data.recipients.pop();
                paintChips();
            }
        });
        chipInput.addEventListener('blur', function() {
            if (chipInput.value.trim() !== '') {
                addRecipients(chipInput.value);
            }
        });
        chipInput.addEventListener('paste', function(e) {
            var t = (e.clipboardData || window.clipboardData).getData('text');
            if (/[\s,;]/.test(t)) {
                e.preventDefault();
                addRecipients(t);
            }
        });

        /**
         * Field error.
         *
         * @param {String} k
         * @param {String} msg
         */
        function showError(k, msg) {
            if (errors[k]) {
                errors[k].textContent = msg;
                errors[k].hidden = false;
                errors[k].parentNode.classList.add('has-error');
            }
        }

        /**
         * Clear one / all errors.
         *
         * @param {String} k
         */
        function clearError(k) {
            Object.keys(errors).forEach(function(key) {
                if (!k || k === key) {
                    errors[key].hidden = true;
                    errors[key].parentNode.classList.remove('has-error');
                }
            });
        }

        /**
         * Filter chips of the page.
         */
        function paintFilterChips() {
            chipsView.innerHTML = '';
            if (!data.usefilters) {
                chipsView.appendChild(el('span', 'lbi-rm-fnote', str.rm_filtered_off));
                return;
            }
            var st = state(root);
            root.querySelectorAll('[data-filter]').forEach(function(sel) {
                var key = sel.getAttribute('data-filter');
                var opt = sel.options ? sel.options[sel.selectedIndex] : null;
                var text = opt ? opt.text : '';
                if (key === 'range' && st.range === 'custom' && st.from && st.to) {
                    text = st.from + ' – ' + st.to;
                }
                if (key !== 'range' && (!opt || opt.value === '' || opt.value === '0')) {
                    return;
                }
                var c = el('span', 'lbi-rm-fchip');
                c.appendChild(el('span', '', (str['rm_f_' + key] || key) + ': '));
                c.appendChild(el('strong', '', text));
                chipsView.appendChild(c);
            });
            if (chipsView.children.length < 2) {
                chipsView.appendChild(el('span', 'lbi-rm-fchip is-all', str.rm_f_all));
            }
        }

        /**
         * Schedule summary text.
         *
         * @return {String}
         */
        function describe() {
            var time = timeLabel(data.timeofday);
            if (data.frequency === 'weekly') {
                return fmt(str.rm_desc_weekly, {day: wd[data.weekday], time: time});
            }
            if (data.frequency === 'monthly') {
                return data.monthday ? fmt(str.rm_desc_monthly, {day: data.monthday, time: time}) :
                    fmt(str.rm_desc_monthlylast, time);
            }
            return fmt(str.rm_desc_daily, time);
        }

        /**
         * Reflect data in the controls.
         */
        function paint() {
            Object.keys(fmtBtns).forEach(function(k) {
                fmtBtns[k].setAttribute('aria-selected', data.format === k ? 'true' : 'false');
                fmtBtns[k].setAttribute('aria-checked', data.format === k ? 'true' : 'false');
            });
            sw.input.checked = !!data.usefilters;
            paintFilterChips();
            ssw.input.checked = !!data.schedule;
            sfields.hidden = !data.schedule;
            sbox.classList.toggle('is-on', !!data.schedule);
            Object.keys(freqBtns).forEach(function(k) {
                freqBtns[k].setAttribute('aria-selected', data.frequency === k ? 'true' : 'false');
                freqBtns[k].setAttribute('aria-checked', data.frequency === k ? 'true' : 'false');
            });
            dayField.hidden = data.frequency !== 'weekly';
            mField.hidden = data.frequency !== 'monthly';
            dayBtns.forEach(function(b, d) {
                if (b) {
                    b.classList.toggle('is-active', data.weekday === d);
                    b.setAttribute('aria-pressed', data.weekday === d ? 'true' : 'false');
                }
            });
            mSel.value = String(data.monthday);
            tSel.value = String(data.timeofday);
            summary.lastChild.textContent = describe() + (config().tz ? ' · ' + fmt(str.rm_tz, config().tz) : '');
            bSched.hidden = !data.schedule;
            bSched.querySelector('span').textContent = data.id ? str.rm_updatebtn : str.rm_schedulebtn;
            bSend.className = 'lbi-tx-btn ' + (data.schedule ? 'is-outline' : 'is-primary');
            editBar.hidden = !data.id;
        }

        /**
         * Fill the controls from data.
         */
        function fill() {
            iTitle.value = data.title;
            iSubject.value = data.subject;
            iMsg.value = data.message;
            chipInput.value = '';
            paintChips();
            clearError();
            paint();
        }

        /**
         * Request payload.
         *
         * @return {Object}
         */
        function payload() {
            return {
                id: data.id,
                report: report,
                source: source,
                title: iTitle.value.trim(),
                subject: iSubject.value.trim(),
                message: iMsg.value,
                recipients: data.recipients.join(', '),
                format: data.format,
                usefilters: data.usefilters ? 1 : 0,
                filters: state(root),
                view: view(root, source),
                frequency: data.frequency,
                weekday: data.weekday,
                monthday: data.monthday,
                timeofday: data.timeofday
            };
        }

        /**
         * Banner message.
         *
         * @param {String} type success|error|info
         * @param {String} msg
         */
        function flash(type, msg) {
            banner.className = 'lbi-rm-banner is-' + type;
            banner.innerHTML = '';
            banner.insertAdjacentHTML('beforeend', icons[type === 'error' ? 'info' : 'circle-check'] || '');
            banner.appendChild(el('span', '', msg));
            banner.hidden = false;
        }

        /**
         * Submit (send now / schedule).
         *
         * @param {String} action send|schedule
         */
        function submit(action) {
            clearError();
            banner.hidden = true;
            if (chipInput.value.trim() !== '' && !addRecipients(chipInput.value)) {
                return;
            }
            if (!data.recipients.length) {
                showError('recipients', str.rm_err_norecipient);
                chipInput.focus();
                return;
            }
            var btn = action === 'send' ? bSend : bSched;
            var label = btn.querySelector('span').textContent;
            [bSend, bSched, bReset].forEach(function(b) {
                b.disabled = true;
            });
            btn.querySelector('span').textContent = action === 'send' ? str.rm_sending : str.rm_saving;
            btn.classList.add('is-busy');
            call(action, payload()).then(function(r) {
                if (!r.ok && r.errors) {
                    Object.keys(r.errors).forEach(function(k) {
                        showError(k, r.errors[k]);
                    });
                    return null;
                }
                if (!r.ok) {
                    flash('error', r.message || str.rm_genericerror);
                    return null;
                }
                if (action === 'schedule') {
                    renderList(r.schedules || []);
                    data = JSON.parse(JSON.stringify(defaults));
                    fill();
                    showTab('list');
                    flashList(r.message);
                } else {
                    flash('success', r.message);
                }
                return null;
            }).catch(function(e) {
                flash('error', (e && e.message) || str.rm_genericerror);
            }).then(function() {
                [bSend, bSched, bReset].forEach(function(b) {
                    b.disabled = false;
                });
                btn.querySelector('span').textContent = label;
                btn.classList.remove('is-busy');
                paint();
                return null;
            });
        }

        bSend.addEventListener('click', function() {
            submit('send');
        });
        bSched.addEventListener('click', function() {
            submit('schedule');
        });
        bReset.addEventListener('click', function() {
            data = JSON.parse(JSON.stringify(defaults));
            banner.hidden = true;
            fill();
        });

        // ---- Scheduled reports ----
        var listBanner = el('div', 'lbi-rm-banner is-success');
        listBanner.hidden = true;
        listPane.appendChild(listBanner);
        var listBox = el('div', 'lbi-rm-list');
        listPane.appendChild(listBox);

        /**
         * Success banner above the list.
         *
         * @param {String} msg
         */
        function flashList(msg) {
            listBanner.innerHTML = '';
            listBanner.insertAdjacentHTML('beforeend', icons['circle-check'] || '');
            listBanner.appendChild(el('span', '', msg));
            listBanner.hidden = !msg;
        }

        /**
         * Schedule list.
         *
         * @param {Array} list
         */
        function renderList(list) {
            listBox.innerHTML = '';
            countBadge.textContent = String(list.length);
            countBadge.hidden = !list.length;
            if (!list.length) {
                var empty = el('div', 'lbi-rm-empty');
                empty.insertAdjacentHTML('beforeend', icons['calendar-clock'] || '');
                empty.appendChild(el('strong', '', str.rm_noschedules));
                empty.appendChild(el('span', '', str.rm_noschedules_hint));
                var nb = iel('button', 'lbi-tx-btn is-primary', 'calendar-clock', str.rm_newschedule);
                nb.type = 'button';
                nb.addEventListener('click', function() {
                    data.schedule = true;
                    paint();
                    showTab('compose');
                });
                empty.appendChild(nb);
                listBox.appendChild(empty);
                return;
            }
            list.forEach(function(s) {
                var card = el('div', 'lbi-rm-item' + (s.enabled ? '' : ' is-paused') + (s.id === data.id ? ' is-editing' : ''));
                var top = el('div', 'lbi-rm-itemtop');
                var tw = el('div', 'lbi-rm-itemtitle');
                tw.appendChild(el('strong', '', s.title));
                tw.appendChild(el('span', 'lbi-rm-itemsub', s.reportname + ' · ' + fmt(str.rm_recipientscount, s.count)));
                top.appendChild(tw);
                var badges = el('div', 'lbi-rm-badges');
                badges.appendChild(el('span', 'lbi-rm-badge is-format', s.format.toUpperCase()));
                badges.appendChild(el('span', 'lbi-rm-badge ' + (s.enabled ? 'is-on' : 'is-off'),
                    s.enabled ? str.rm_active : str.rm_paused));
                top.appendChild(badges);
                card.appendChild(top);
                var meta = el('div', 'lbi-rm-meta');
                meta.appendChild(iel('span', '', 'repeat', s.describe));
                if (s.next) {
                    meta.appendChild(iel('span', '', 'calendar-clock', str.rm_next + ': ' + s.next));
                }
                if (s.last) {
                    var st = iel('span', s.failed ? 'is-failed' : '', 'history', str.rm_last + ': ' + s.last +
                        (s.status ? ' — ' + s.status.replace(/^!/, '') : ''));
                    meta.appendChild(st);
                }
                card.appendChild(meta);
                var acts = el('div', 'lbi-rm-itemacts');
                var bEdit = iel('button', 'lbi-tx-iconbtn', 'pencil');
                bEdit.title = str.rm_edit;
                bEdit.setAttribute('aria-label', str.rm_edit + ': ' + s.title);
                var bToggle = iel('button', 'lbi-tx-iconbtn', s.enabled ? 'pause' : 'play');
                bToggle.title = s.enabled ? str.rm_pause : str.rm_resume;
                bToggle.setAttribute('aria-label', bToggle.title + ': ' + s.title);
                var bDel = iel('button', 'lbi-tx-iconbtn is-danger', 'trash');
                bDel.title = str.rm_delete;
                bDel.setAttribute('aria-label', str.rm_delete + ': ' + s.title);
                [bEdit, bToggle, bDel].forEach(function(b) {
                    b.type = 'button';
                    acts.appendChild(b);
                });
                card.appendChild(acts);
                bEdit.addEventListener('click', function() {
                    data = {
                        id: s.id, title: s.title, subject: s.subject, recipients: s.recipients.split(/\s*,\s*/).filter(Boolean),
                        message: s.message, format: s.format, usefilters: s.usefilters, schedule: true,
                        frequency: s.frequency, weekday: s.weekday, monthday: s.monthday, timeofday: s.timeofday
                    };
                    editBar.innerHTML = '';
                    editBar.insertAdjacentHTML('beforeend', icons.pencil || '');
                    editBar.appendChild(el('span', '', fmt(str.rm_editing, s.title)));
                    var ce = el('button', 'lbi-tx-link', str.rm_canceledit);
                    ce.type = 'button';
                    ce.addEventListener('click', function() {
                        data = JSON.parse(JSON.stringify(defaults));
                        fill();
                    });
                    editBar.appendChild(ce);
                    fill();
                    showTab('compose');
                });
                bToggle.addEventListener('click', function() {
                    bToggle.disabled = true;
                    call('toggle', {id: s.id, enabled: s.enabled ? 0 : 1}).then(function(r) {
                        renderList(r.schedules || []);
                        return null;
                    }).catch(function() {
                        bToggle.disabled = false;
                    });
                });
                bDel.addEventListener('click', function() {
                    acts.innerHTML = '';
                    acts.classList.add('is-confirm');
                    acts.appendChild(el('span', 'lbi-rm-confirm', str.rm_confirmdelete));
                    var no = el('button', 'lbi-tx-btn is-outline', str.rm_cancel);
                    var yes = iel('button', 'lbi-tx-btn is-danger', 'trash', str.rm_yesdelete);
                    [no, yes].forEach(function(b) {
                        b.type = 'button';
                        acts.appendChild(b);
                    });
                    no.addEventListener('click', function() {
                        renderList(list);
                    });
                    yes.addEventListener('click', function() {
                        yes.disabled = true;
                        call('delete', {id: s.id}).then(function(r) {
                            if (data.id === s.id) {
                                data = JSON.parse(JSON.stringify(defaults));
                                fill();
                            }
                            renderList(r.schedules || []);
                            flashList(r.message);
                            return null;
                        }).catch(function() {
                            yes.disabled = false;
                        });
                    });
                    yes.focus();
                });
                listBox.appendChild(card);
            });
        }

        /**
         * Switch tab.
         *
         * @param {String} which compose|list
         */
        function showTab(which) {
            var c = which === 'compose';
            compose.hidden = !c;
            listPane.hidden = c;
            foot.hidden = !c;
            tCompose.setAttribute('aria-selected', c ? 'true' : 'false');
            tList.setAttribute('aria-selected', c ? 'false' : 'true');
            tCompose.classList.toggle('is-active', c);
            tList.classList.toggle('is-active', !c);
            if (c) {
                listBanner.hidden = true;
            }
        }
        tCompose.addEventListener('click', function() {
            showTab('compose');
        });
        tList.addEventListener('click', function() {
            showTab('list');
        });

        // ---- Open / close ----
        /**
         * Close.
         */
        function closeIt() {
            modal.remove();
            document.body.classList.remove('lbi-modal-open');
            document.removeEventListener('keydown', onKey);
            if (lastFocus && lastFocus.focus) {
                lastFocus.focus();
            }
        }

        /**
         * Escape closes.
         *
         * @param {KeyboardEvent} e
         */
        function onKey(e) {
            if (e.key === 'Escape') {
                closeIt();
            }
        }
        close.addEventListener('click', closeIt);
        modal.addEventListener('mousedown', function(e) {
            if (e.target === modal) {
                closeIt();
            }
        });
        document.addEventListener('keydown', onKey);

        host.appendChild(modal);
        document.body.classList.add('lbi-modal-open');
        fill();
        showTab('compose');
        renderList([]);
        listBox.innerHTML = '';
        listBox.appendChild(el('div', 'lbi-skel lbi-skel-row'));
        call('list', {}).then(function(r) {
            renderList(r.schedules || []);
            return null;
        }).catch(function() {
            renderList([]);
        });
        iTitle.focus();
    }

    // ------------------------------------------------------------------------------------------------------------
    // Dashboard card menus.
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Close every open card menu.
     *
     * @param {HTMLElement} except
     */
    function closeMenus(except) {
        document.querySelectorAll('.lbi-rm-menu').forEach(function(m) {
            if (m !== except && !m.hidden) {
                m.hidden = true;
                var b = m.parentNode.querySelector('[data-action="rm-menu"]');
                if (b) {
                    b.setAttribute('aria-expanded', 'false');
                }
                var card = m.closest('.lbi-report');
                if (card) {
                    card.classList.remove('lbi-rm-menuopen');
                }
            }
        });
    }

    /**
     * Wire the "⋮" menus of the dashboard cards.
     *
     * @param {HTMLElement} root dashboard root
     */
    function initDashboard(root) {
        config();
        root.querySelectorAll('[data-action="rm-menu"]').forEach(function(btn) {
            var menu = btn.parentNode.querySelector('.lbi-rm-menu');
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var show = menu.hidden;
                closeMenus(menu);
                menu.hidden = !show;
                btn.setAttribute('aria-expanded', show ? 'true' : 'false');
                btn.closest('.lbi-report').classList.toggle('lbi-rm-menuopen', show);
                if (show) {
                    var first = menu.querySelector('[role="menuitem"]');
                    if (first) {
                        first.focus();
                    }
                }
            });
            menu.addEventListener('keydown', function(e) {
                var items = Array.prototype.slice.call(menu.querySelectorAll('[role="menuitem"]'));
                var i = items.indexOf(document.activeElement);
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
                } else if (e.key === 'Escape') {
                    closeMenus();
                    btn.focus();
                }
            });
            menu.querySelectorAll('[data-rm]').forEach(function(item) {
                item.addEventListener('click', function() {
                    var report = btn.closest('[data-report]').getAttribute('data-report');
                    closeMenus();
                    var what = item.getAttribute('data-rm');
                    if (what === 'email') {
                        open(root, report, 'block', '');
                    } else {
                        download(root, report, what, 'block');
                    }
                });
            });
        });
        if (!docBound) {
            docBound = true;
            document.addEventListener('click', function(e) {
                if (!e.target.closest || !e.target.closest('.lbi-rm-menuwrap')) {
                    closeMenus();
                }
            });
        }
    }

    /**
     * Wire the Email buttons of a report page.
     *
     * @param {HTMLElement} root page root
     * @param {String} report
     * @param {Function} scope returns the current level title
     */
    function bindPage(root, report, scope) {
        config();
        root.querySelectorAll('[data-action="xlsx"]').forEach(function(b) {
            b.addEventListener('click', function() {
                download(root, report, 'xlsx', report === 'dashboard' ? 'block' : 'page');
            });
        });
        root.querySelectorAll('[data-action="email"]').forEach(function(b) {
            b.addEventListener('click', function() {
                open(root, report, report === 'dashboard' ? 'block' : 'page', scope ? scope() : '');
            });
        });
    }

    return {
        initDashboard: initDashboard,
        bindPage: bindPage,
        download: download,
        open: open
    };
});
