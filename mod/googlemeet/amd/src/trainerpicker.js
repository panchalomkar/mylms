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
 * "Instructor Details" picker: Internal / External type and a searchable instructor dropdown.
 *
 * @module     mod_googlemeet/trainerpicker
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], function() {
    'use strict';

    var AVATAR = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' +
        '<circle cx="12" cy="8" r="4.2" fill="currentColor"></circle>' +
        '<path d="M4 21c0-4.4 3.6-7.5 8-7.5s8 3.1 8 7.5z" fill="currentColor"></path></svg>';
    var CHECK = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' +
        '<path d="m5 12.5 4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" ' +
        'stroke-linejoin="round"></path></svg>';

    /**
     * Element helper.
     *
     * @param {String} tag
     * @param {String} cls
     * @param {String} text
     * @return {HTMLElement}
     */
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) {
            e.className = cls;
        }
        if (text !== undefined && text !== null) {
            e.textContent = String(text);
        }
        return e;
    }

    /**
     * Wire one picker.
     *
     * @param {HTMLElement} wrap
     */
    function bind(wrap) {
        var tp = wrap.querySelector('[data-region="tp"]');
        var data = JSON.parse(tp.querySelector('[data-region="tp-data"]').textContent);
        var str = data.strings;
        var form = wrap.closest('form');
        var typeField = form.querySelector('input[name="' + data.typefield + '"]');
        var idsField = form.querySelector('input[name="' + data.idsfield + '"]');
        var search = tp.querySelector('[data-region="search"]');
        var panel = tp.querySelector('[data-region="panel"]');
        var list = tp.querySelector('[data-region="list"]');
        var group = tp.querySelector('[data-region="group"]');
        var selectedBox = tp.querySelector('[data-region="selected"]');
        var error = tp.querySelector('[data-region="error"]');
        var combo = tp.querySelector('[data-region="combo"]');
        var type = typeField.value === 'external' ? 'external' : 'internal';
        var chosen = {internal: [], external: []};
        chosen[type] = idsField.value.split(',').map(function(v) {
            return parseInt(v, 10);
        }).filter(function(v) {
            return v > 0;
        });
        var active = -1;
        var shown = [];

        var people = function() {
            return data[type] || [];
        };
        var find = function(id) {
            return people().filter(function(p) {
                return p.id === id;
            })[0];
        };
        var sync = function() {
            typeField.value = type;
            idsField.value = chosen[type].join(',');
            tp.setAttribute('data-type', type);
            var ev = document.createEvent('HTMLEvents');
            ev.initEvent('change', true, false);
            idsField.dispatchEvent(ev);
            if (window.jQuery) {
                window.jQuery(idsField).trigger('change');
            }
        };
        var renderSelected = function() {
            selectedBox.innerHTML = '';
            var picked = chosen[type].map(find).filter(Boolean);
            selectedBox.hidden = !picked.length;
            if (!picked.length) {
                return;
            }
            var icon = el('span', 'tp-selicon');
            icon.innerHTML = AVATAR;
            selectedBox.appendChild(icon);
            var body = el('div', 'tp-selbody');
            body.appendChild(el('div', 'tp-sellabel', str.tp_selected));
            var names = el('div', 'tp-selnames');
            picked.forEach(function(p) {
                var chip = el('span', 'tp-selname');
                chip.appendChild(el('span', '', p.name));
                if (picked.length > 1) {
                    var x = el('button', 'tp-selx', '×');
                    x.type = 'button';
                    x.setAttribute('aria-label', str.tp_remove + ' ' + p.name);
                    x.addEventListener('click', function() {
                        toggle(p.id);
                    });
                    chip.appendChild(x);
                }
                if (type === 'internal' && !p.enrolled) {
                    chip.appendChild(el('span', 'tp-badge', str.tp_notenrolled));
                }
                names.appendChild(chip);
            });
            body.appendChild(names);
            selectedBox.appendChild(body);
            var clear = el('button', 'tp-clear', '✕ ' + str.tp_clear);
            clear.type = 'button';
            clear.addEventListener('click', function() {
                chosen[type] = [];
                sync();
                renderSelected();
                renderList();
            });
            selectedBox.appendChild(clear);
        };
        var renderList = function() {
            var term = search.value.trim().toLowerCase();
            shown = people().filter(function(p) {
                return !term || (p.name + ' ' + p.email).toLowerCase().indexOf(term) !== -1;
            });
            group.innerHTML = '';
            var label = (type === 'internal' ? str.tp_internalgroup : str.tp_externalgroup).replace('{$a}', people().length);
            group.appendChild(el('span', '', label));
            list.innerHTML = '';
            if (!people().length) {
                var li0 = el('li', 'tp-empty', type === 'internal' ? str.tp_nointernal : str.tp_noexternal);
                if (type === 'external' && data.directoryurl) {
                    var a = el('a', 'tp-link', str.tp_adddirectory);
                    a.href = data.directoryurl;
                    a.target = '_blank';
                    li0.appendChild(document.createElement('br'));
                    li0.appendChild(a);
                }
                list.appendChild(li0);
                return;
            }
            if (!shown.length) {
                list.appendChild(el('li', 'tp-empty', str.tp_noresults));
                return;
            }
            shown.forEach(function(p, i) {
                var on = chosen[type].indexOf(p.id) !== -1;
                var li = el('li', 'tp-option' + (on ? ' is-selected' : '') + (i === active ? ' is-active' : ''));
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', on ? 'true' : 'false');
                li.id = wrap.id + '-opt-' + i;
                var av = el('span', 'tp-avatar');
                av.innerHTML = AVATAR;
                li.appendChild(av);
                var txt = el('span', 'tp-optbody');
                txt.appendChild(el('span', 'tp-optname', p.name));
                if (p.email) {
                    txt.appendChild(el('span', 'tp-optmail', p.email));
                }
                li.appendChild(txt);
                var ck = el('span', 'tp-check');
                ck.innerHTML = on ? CHECK : '';
                li.appendChild(ck);
                li.addEventListener('mousedown', function(e) {
                    e.preventDefault();
                    toggle(p.id);
                });
                list.appendChild(li);
            });
            if (active >= 0) {
                search.setAttribute('aria-activedescendant', wrap.id + '-opt-' + active);
            } else {
                search.removeAttribute('aria-activedescendant');
            }
        };
        var toggle = function(id) {
            var i = chosen[type].indexOf(id);
            if (i === -1) {
                chosen[type].push(id);
            } else {
                chosen[type].splice(i, 1);
            }
            error.hidden = true;
            combo.classList.remove('has-error');
            sync();
            renderSelected();
            renderList();
        };
        var open = function() {
            panel.hidden = false;
            combo.classList.add('is-open');
            search.setAttribute('aria-expanded', 'true');
            renderList();
        };
        var close = function() {
            panel.hidden = true;
            combo.classList.remove('is-open');
            search.setAttribute('aria-expanded', 'false');
            active = -1;
        };
        var setType = function(t) {
            type = t;
            tp.querySelectorAll('.tp-typebtn').forEach(function(b) {
                b.setAttribute('aria-checked', b.getAttribute('data-value') === t ? 'true' : 'false');
            });
            search.value = '';
            error.hidden = true;
            combo.classList.remove('has-error');
            sync();
            renderSelected();
            renderList();
        };
        tp.querySelectorAll('.tp-typebtn').forEach(function(b) {
            b.addEventListener('click', function() {
                setType(b.getAttribute('data-value'));
            });
            b.addEventListener('keydown', function(e) {
                if (e.key === 'ArrowRight' || e.key === 'ArrowLeft' || e.key === 'ArrowUp' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    var next = type === 'internal' ? 'external' : 'internal';
                    setType(next);
                    tp.querySelector('.tp-typebtn[data-value="' + next + '"]').focus();
                }
            });
        });
        search.addEventListener('focus', open);
        search.addEventListener('input', function() {
            active = 0;
            open();
        });
        search.addEventListener('blur', function() {
            window.setTimeout(close, 150);
        });
        search.addEventListener('keydown', function(e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (panel.hidden) {
                    open();
                }
                active = Math.max(0, Math.min(shown.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1)));
                renderList();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (shown[Math.max(0, active)]) {
                    toggle(shown[Math.max(0, active)].id);
                }
            } else if (e.key === 'Escape') {
                close();
            }
        });
        tp.querySelector('[data-region="toggle"]').addEventListener('mousedown', function(e) {
            e.preventDefault();
            if (panel.hidden) {
                search.focus();
            } else {
                close();
            }
        });
        form.addEventListener('submit', function(e) {
            // Only the save buttons need an instructor (not Cancel, "Add a new date" and similar).
            var b = e.submitter;
            if (b && !/^submitbutton/.test(b.name || '')) {
                return;
            }
            if (!chosen[type].length) {
                e.preventDefault();
                e.stopImmediatePropagation();
                error.textContent = str.tp_required;
                error.hidden = false;
                combo.classList.add('has-error');
                tp.scrollIntoView({behavior: 'smooth', block: 'center'});
                search.focus();
            }
        }, true);
        sync();
        renderSelected();
        renderList();
    }

    return {
        /**
         * Initialise.
         *
         * @param {String} id wrapper id
         */
        init: function(id) {
            var wrap = document.getElementById(id);
            if (wrap && !wrap.getAttribute('data-bound')) {
                wrap.setAttribute('data-bound', '1');
                bind(wrap);
            }
        }
    };
});
