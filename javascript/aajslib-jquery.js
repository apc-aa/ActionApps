/** AA Javascripts library usable on the public pages, just like:
 *
 *  <script src="https://actionapps.org/apc-aa/javascript/jquery.min.js"></script>
 *  <script src="https://actionapps.org/apc-aa/javascript/aajslib-jquery.php"></script>
 *  (replace "https://actionapps.org/apc-aa" with your server and aa path
 *
 *  @package UserOutput
 *  @version $Id$
 *  @author Honza Malik <honza.malik@ecn.cz>
 *  @copyright Econnect, Honza Malik, December 2006
 */
/*
Copyright (C) 2002 Association for Progressive Communications
https://www.apc.org/

    This program is free software; you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation; either version 2 of the License, or
    (at your option) any later version.

    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with this program (LICENSE); if not, write to the Free Software
    Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
*/

"use strict";

/** Common part of aajslib-* library - the one in vanilla JS
 *
 *  @package UserOutput
 *  @version $Id$
 *  @author Honza Malik <honza.malik@ecn.cz>
 *  @copyright Ecn Studio, Honza Malik, 2023-07-12
 */

// AA__LEGACY is not a variable: build.sh writes true (aa-jslib@1, the build with
// Prototype) or false in its place. In aa-jslib@1 a few functions behave as they always did
// in that version - its pages count on it. The minifier of aa-jslib@2/@3 drops the branches of aa-jslib@1.

// polyfills - will be removed when the incompatible browsers are not supported by its creator
if (window.NodeList && !NodeList.prototype.forEach) { NodeList.prototype.forEach = Array.prototype.forEach; }
/** shortcut to parent.querySelector() */
if (typeof AA_$ !== 'function')  { var AA_$ = (s, el = document) => el.querySelector(s); }
/** shortcut to parent.querySelectorAll() */
if (typeof AA_$$ !== 'function') { var AA_$$ = (s, el = document) => Array.from(el.querySelectorAll(s)); }
if (typeof AA_$N !== 'function') { var AA_$N = (s, el = document) => el.getElementsByName(s)?.[0] ?? null; }
if (typeof AA_$V !== 'function') { var AA_$V = (s, el = document) => {
    if (!(el = typeof s === 'string' ? (AA_$(s, el) || AA_$N(s, el)) : s)) return null;
    if (el.type === 'checkbox') return el.checked;
    if (el.type === 'radio') return AA_$( `[name="${el.name}"]:checked`, el.form || document )?.value ?? null;
    if (el.multiple) return [...el.selectedOptions].map(o => o.value);
    return el.value ?? null;
};}

if (typeof window.AA_GetConf === 'undefined') {
    window.AA_GetConf = function(prop) {
        if (typeof AA_GetConf.aa_install_path === 'undefined') {
            var src = document.querySelector('script[src*="javascript/aajslib"]').getAttribute('src');
            AA_GetConf.aa_install_path = src.replace(/javascript\/aajslib.*$/, '');
        }
        switch (prop) {
            case 'path':
                return AA_GetConf.aa_install_path;
            case 'loader':
                return '<img src="' + AA_GetConf.aa_install_path + 'images/loader.gif" width=16 height=16 class=aa-loader>';
            case 'lang':
                return document.documentElement.lang.substring(0,2);
        }
    }
}

/** Opens the form of form_url below the link, or closes it when it is open */
function AA_AjaxInsert(a_obj, form_url) {
    a_obj = AA__el(a_obj);
    if (!a_obj) {
        return;
    }
    // templates call AA_AjaxInsert(this, ...) on an <a> with no id
    if (!a_obj.id) {
        a_obj.id = 'aa_el_' + AA_NewId();
    }
    const new_div_id = a_obj.id + '_ins';
    const open       = AA__el(new_div_id);
    // in aa-jslib@1 the icon was the loader picture with another file, so it has its class too
    a_obj.innerHTML  = '<img src="' + AA_GetConf('path') + 'images/icon_' + (open ? 'new' : 'close') + '.gif" width=16 height=16' + (false ? ' class="aa-loader"' : '') + '>';
    if (open) {
        open.remove();
    } else {
        const new_div = document.createElement('div');
        new_div.id = new_div_id;
        a_obj.parentNode.insertBefore(new_div, a_obj.nextSibling);
        AA_Ajax(new_div, form_url);
    }
}

/** Serializes the named form controls inside `root` into a query string.
 *  FormData is no help here - AA serializes controls sitting in a <div>/<fieldset>,
 *  not in a <form>. Skips what jQuery's .serialize() skips: unnamed and disabled
 *  controls, buttons, file inputs and unchecked boxes.
 *  @param {HTMLElement} root
 *  @param {boolean} [submit]  add the first submit button, as Prototype's Form.serialize()
 *                             did - a script behind the form may wait for its name
 *  @returns {string} e.g. "aa%5Bn1%5D%5Bheadline%5D=Hi&slice_id=1234"
 */
function AA__Serialize(root, submit) {
    const params = new URLSearchParams();
    // browsers send CRLF for newlines on a real form submit - do the same, or textarea
    // content would reach the server one byte per line shorter than it used to
    const add = (name, value) => params.append(name, String(value).replace(/\r?\n/g, '\r\n'));
    const skip = submit ? ['file'] : ['button', 'image', 'reset', 'file'];
    AA_$$(submit ? 'input, select, textarea, button' : 'input, select, textarea', root).forEach(el => {
        if (!el.name || el.matches(':disabled') || skip.includes(el.type)) {
            return;
        }
        if (el.type === 'submit') {
            if (!submit) {
                return;
            }
            submit = false;   // only the first one
        }
        if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) {
            return;
        }
        if (el.tagName === 'SELECT') {
            // as jQuery: only enabled selected options, nothing for a select with none
            [...el.selectedOptions].filter(opt => !opt.matches(':disabled')).forEach(opt => add(el.name, opt.value));
            return;
        }
        add(el.name, el.value);
    });
    return params.toString();
}

/** Sends the "add new item" form opened by AA_AjaxInsert and puts the new item
 *  into the selectbox the form belongs to, then closes the form.
 *  The opening <a id="a<selectbox_id>"> sits right before the div AA_AjaxInsert
 *  created, so it is both the way back to the selectbox and the thing to click closed.
 *  @param {string} id  id of the fieldset holding the form (see AA_Form::getAjaxHtml)
 */
function AA_AjaxSendAddForm(id) {
    const form = document.getElementById(id);
    let   opener = form.parentElement.closest('div')?.previousElementSibling;
    while (opener && opener.tagName !== 'A') {
        opener = opener.previousElementSibling;
    }
    if (!opener) {
        return;
    }
    const selectbox = document.getElementById(opener.id.substring(1));   // <a> id is 'a' + selectbox id
    const code      = AA__Serialize(form);

    form.insertAdjacentHTML('beforeend', AA_GetConf('loader'));

    fetch(AA_GetConf('path') + 'filler.php', {
        method:      'POST',
        headers:     {'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json'},
        body:        code,
        credentials: 'same-origin'
    })
        .then(response => response.json())
        .then(data => {
            for (const key in data) {
                sb_SetValue(selectbox, 'new', data[key], key);   // key is the item id, value its label
            }
            AA_AjaxInsert(opener, '');   // the _ins div exists, so this closes the form
        })
        .catch(error => console.error('Error:', error));
}

/** calls AA responder with permissions of current user and displays returned
 *  html code into div_id
 *  Usage:
 *     FrmSelectEasy('from_slice', $slice_array, $from_slice, 'onchange="DisplayAaResponse(\'fieldselection\', \'Get_Fields\', {slice_id:this.value})"');
 *     echo '<div id="fieldselection"></div>';
*/
function DisplayAaResponse(div_id, method, params) {
    AA_AjaxCss('#'+CSS.escape(div_id), AA_GetConf('path') + 'central/responder.php?command='+ method, params);
}

/* text - string or url (begins with '/')
 * type - err | ok | info | [text]
 */
function AA_Message(text, type) {
    var attrs = {'id': 'aa-message-box', 'onclick': "this.style.display='none'"};
    switch(type) {
        case 'err':  attrs['class'] = 'aa-err';  break;
        case 'ok':   attrs['class'] = 'aa-ok';   break;
        case 'info': attrs['class'] = 'aa-info'; break;
        default:     attrs['class'] = 'aa-text';
            type = 'text';
    }
    if (text.charAt(0)==='/') {
        AA__systemDiv('aa-message-box', attrs, '<div id="aa-message-box-in"></div>');
        AA_Ajax('aa-message-box-in', text);
    } else {
        AA__systemDiv('aa-message-box', attrs, text.length ? '<div id="aa-message-box-in">'+text+'</div>' : '');
    }
    if (type !== 'text') {
        setTimeout(function() { AA__hide(document.getElementById('aa-message-box')); }, 3000);
    }
}

function AA_Toolbar(text) {
    AA__systemDiv('aa-bottom-toolbar', {'id': 'aa-bottom-toolbar'}, text);
}

/** If condition, call callback directly. Otherwise - load js script from url and execute callback after the script is loaded */
/** Loads an external script once.
 *  @param condition truthy = treat as already loaded; 'load_once' = look for the same src in the DOM
 *  @param callback  run when loaded - AA_IsLoaded counts down to fire the queued run-code
 *  @param url       script src
 *  @param sync      true = script.async = false, keeping insertion order (CodeMirror 5 addons need it)
 *  @param opts      optional {type: 'module', integrity: 'sha256-...'}
 */
function AA_LoadJs(condition, callback, url, sync, opts) {
    if (condition && ((condition!=='load_once') || (url && document.querySelector('script[src="'+url+'"]')))) {
        if (callback) {
            callback();
        }
        return;
    }
    const options = opts || {};
    const script  = document.createElement('script');
    // type=module also fires onload after the whole module graph has executed,
    // so the AA_IsLoaded countdown keeps working for ESM libraries.
    script.type = (options.type === 'module') ? 'module' : 'text/javascript';
    if (sync) {
        script.async = false;
    }
    if (options.integrity) {
        script.integrity   = options.integrity;
        script.crossOrigin = 'anonymous';
    }
    script.onload = function () {
        if (callback) {
            callback();
        }
    };
    // Without this a script that 404s or fails its SRI check would stall the
    // AA_IsLoaded countdown for good and the queued run-code would never fire.
    script.onerror = function () {
        console.error('AA_LoadJs: failed to load ' + url);
        if (callback) {
            callback();
        }
    };
    script.src = url;
    document.head.append(script);
}

/** internal AA function for function call after all the scripts are loaded */
function AA_IsLoaded() {
    if (AA_IsLoaded.cnt) {
        --AA_IsLoaded.cnt; // count to zero
    }
    if (!AA_IsLoaded.cnt && AA_IsLoaded.callback) {
        AA_IsLoaded.callback();
        AA_IsLoaded.callback = undefined;       // run it just once
    }
}

/** Sets the html of the element and runs the scripts in it.
 *  @returns {Promise} resolved after the scripts were run */
function AA_InnerHtmlWithScripts(el, html) {
    return Promise.resolve(AA__fill([el], html, 'run'));
}

function AA_LoadCss(url) {
    var link = document.querySelector('link[href="'+url+'"]');
    if (url && !link) {
        link  = document.createElement('link');
        link.rel  = 'stylesheet';
        link.href = url;
        document.getElementsByTagName('head')[0].append(link);
    }
    return link;
}
/* function to check the computed value of a style element */
function AA_GetStyle(id, name) {
    return window.getComputedStyle(document.getElementById(id))?.getPropertyValue(name) ?? null;
}

// used in window.addEventListener("beforeunload", AA_WindowUnloadQ)
function AA_WindowUnloadQ(e) {
    e.preventDefault();
    // The text is not displayed in most modern browsers, but the value must be set;
    e.returnValue = "Changes are not saved. Do you really want to exit this page?";
}

/** Live widgets whose last save would be lost on leaving the page: sent without
 *  keepalive (no room left for it) or failed. */
if (!window.AA__LiveUnsaved) {
    window.AA__LiveUnsaved = new Set();
}
/** number of the newest save per widget - only its answer may set the widget's state */
if (!window.AA__LiveSeq) {
    window.AA__LiveSeq = new Map();
}
/** keepalive bytes on their way - browsers give all keepalive requests of a page 64 kB together */
if (typeof window.AA__LiveKeepalive !== 'number') {
    window.AA__LiveKeepalive = 0;
}

/** Asks before leaving a page with an unsaved live edit. Registered on first use:
 *  Firefox keeps no page with a beforeunload listener in its back/forward cache. */
function AA_LiveGuard() {
    if (window.AA__LiveGuarded) {
        return;
    }
    window.AA__LiveGuarded = true;
    window.addEventListener('beforeunload', e => {
        // an editor keeps the last edit until focus leaves it - send it now
        AA_$$('aa-code, aa-richtext').forEach(el => el.flush?.());
        // a widget an AJAX refresh replaced has nothing left to lose
        if ([...window.AA__LiveUnsaved].some(id => document.getElementById('widget-' + id))) {
            AA_WindowUnloadQ(e);
        }
    });
}

/** Saves one live widget - all controls in #widget-<base_id> - through filler.php.
 *  keepalive lets the save finish when the click that ended the edit leaves the page.
 *  @param {string}   base_id
 *  @param {Element}  liveinput  the control that changed (validated first)
 *  @param {Function} fnc        called after a successful save
 */
function AA_SendWidgetLive(base_id, liveinput, fnc) {
    AA_LiveGuard();
    AA_StateChange(base_id, 'updating');
    if (typeof liveinput.checkValidity === 'function' && !liveinput.checkValidity()) {
        AA_StateChange(base_id, 'invalid');
        return;
    }
    const unsaved = window.AA__LiveUnsaved;
    const mine    = (window.AA__LiveSeq.get(base_id) ?? 0) + 1;
    window.AA__LiveSeq.set(base_id, mine);
    const body    = AA__Serialize(document.getElementById('widget-' + base_id)) + '&inline=1';
    const bytes   = new Blob([body]).size;
    // decided before sending: a rejected keepalive request is not sent again - while the
    // page is being left it may still arrive, and a second copy would save twice
    const keepalive = (window.AA__LiveKeepalive + bytes) <= 60000;
    if (keepalive) {
        window.AA__LiveKeepalive += bytes;
    } else {
        unsaved.add(base_id);
    }
    fetch(AA_GetConf('path') + 'filler.php', {
        method:  'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest'},
        body,
        keepalive,
    }).then(response => response.ok, () => false).then(ok => {
        if (keepalive) {
            window.AA__LiveKeepalive -= bytes;
        }
        if (window.AA__LiveSeq.get(base_id) !== mine) {
            return;                 // a newer save of this widget is on its way
        }
        if (!ok) {
            unsaved.add(base_id);
            AA_StateChange(base_id, 'dirty');
            return;
        }
        unsaved.delete(base_id);
        AA_StateChange(base_id, 'normal');
        if (typeof fnc === 'function') {
            fnc();                  // after the state: an error in it is its own, not a failed save
        }
    });
}

/** Saves every changed {editable} field of the page in one request (widgets/aa-editable.js).
 *  @param {string} [msg]  the confirmation, translated by the page
 */
function AA_SaveEditors(msg) {
    const params = new URLSearchParams({ inline: '1' });
    const saved  = [];
    AA_$$('[contenteditable][data-aa-field]').forEach((el) => {
        if (!el.aaEditor?.isDirty()) {
            return;
        }
        const field = `aa[u${el.dataset.aaId}][${el.dataset.aaField}]`;
        // a plain-text field goes as text without the HTML flag - if its editor gives the text (an older
        // aa-editable.js does not), anything else as HTML: the value and its flag always match
        const text = (el.dataset.aaHtml === '0') && (typeof el.aaEditor.getText === 'function');
        params.append(`${field}[${el.dataset.aaIndex ?? 0}]`, text ? el.aaEditor.getText() : el.aaEditor.getContent());
        params.append(`${field}[flag]`, text ? '0' : '1');
        saved.push(el.aaEditor);
    });
    fetch(AA_GetConf('path') + 'filler.php', { method: 'POST', body: params, headers: { Accept: 'application/json' } })
        .then(response => response.json())
        .then(() => {
            saved.forEach(editor => editor.markSaved());
            AA_Toolbar('');
            window.removeEventListener('beforeunload', AA_WindowUnloadQ);
            // a page from before the translated text gives none, a click listener an event
            AA_Message(((typeof msg === 'string') && msg) ? msg : 'Changes saved');
        });
}

function AA_SiteUpdate(item, field, value, action) {
    if (['u','i','r'].indexOf(action) === -1) {
        action = 'u';
    }
    var params = {};
    params['aa['+action+item+']['+field+'][0]'] = value;
    AA__doChange(params);
}

/* template not implemented, field and values pairs could be multiple field, value, field, value, ... */
function AA_SiteNewitem(slice, template, field, value) {
    let params = {};
    for (var i = 2, len = arguments.length; i < len; i+=2) {
        if (len > i+1) {
            params['aa[n1_'+slice+']['+arguments[i]+'][0]'] = arguments[i+1];
        }
    }
    AA__doChange(params);
}
function AA_SiteEdit(item, cmdvar) {
    AA__doChange({[cmdvar]:item,'aaedit':cmdvar}, 'get');
}
function AA_SiteSendForm(form) {
    AA__doChange(new FormData(form));
    return false;
}

function AA__SiteUpdateParts(data) {
    // CKEditors (and CodeMirrors, ..) are now loaded automatically - no need to do any extra work here HM 2021-09-21
    for (let i in data) {
        if (i === 'message') {
            document.querySelectorAll('article.aa-updating[data-aa-part]').forEach(function(elem) {
                elem.classList.remove('aa-updating');
            });
            AA_Message(data[i], 'err');
        } else {
            document.querySelectorAll("[data-aa-part='" + i + "']").forEach(function(elem) {
                if (elem.getAttribute('data-aa-part-update') === 'add') {
                    elem.innerHTML += data[i];  // or innerHTML? (as was in prototype version)
                } else {
                    elem.outerHTML = data[i];
                }
            });
        }
    }
}

function AA__doChange(params, type) {
    const headers = {'X-Requested-With': 'xmlhttprequest'};
    const base_url = window.location.href.split('#')[0];
    if (type === 'get') {
        const url = base_url + '?' + new URLSearchParams(params).toString();
        fetch(url, { method: 'GET', credentials: 'same-origin', headers: headers })
            .then(response => response.json())
            .then(data => AA__SiteUpdateParts(data))
            .catch(error => console.error('Error:', error));
    } else if (params instanceof FormData) {
        fetch(base_url, { method: 'POST', body: params, credentials: 'same-origin', headers: headers })
            .then(response => response.json())
            .then(data => AA__SiteUpdateParts(data))
            .catch(error => console.error('Error:', error));
    } else {
        const formData = new URLSearchParams();
        for (let key in params) {
            formData.append(key, params[key]);
        }
        fetch(base_url, { method: 'POST', headers: { ...headers, 'Content-Type': 'application/x-www-form-urlencoded' }, body: formData.toString(), credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => AA__SiteUpdateParts(data))
            .catch(error => console.error('Error:', error));
    }
}

/** Translate `text` from one language to another.
 *
 *  Tries the service straight from the page first, so the load and the rate limit
 *  stay spread across users' own IPs. Falls back to AA's endpoint, which is the
 *  only way to survive a content blocker on one machine, to see the real HTTP
 *  status (error responses carry no CORS header, so here they are opaque) and to
 *  log that it happened.
 *
 *  Rejects rather than resolving with an empty string - callers write the result
 *  straight into a field and would wipe it.
 *
 *  @param {string} text  text to translate
 *  @param {string} from  source language code, e.g. 'cs'
 *  @param {string} to    target language code, e.g. 'uk'
 *  @returns {Promise<string>} the translated text
 */
async function AA_Translate(text, from, to) {
    if (typeof text !== 'string' || text.trim() === '') {
        throw new Error('Nothing to translate');
    }
    const direct = await AA__TranslateDirect(text, from, to);
    return direct !== null ? direct : AA__TranslateViaAa(text, from, to);
}

/** Direct call to the translation service. Returns null on any failure - never
 *  throws - so AA_Translate() can just try the server instead. POST, not GET:
 *  over GET the text hits a ~16 kB URL limit.
 *  @returns {Promise<string|null>} */
async function AA__TranslateDirect(text, from, to) {
    const url = 'https://translate.googleapis.com/translate_a/single?client=gtx&dt=t'
              + '&sl=' + encodeURIComponent(from) + '&tl=' + encodeURIComponent(to);
    try {
        const response = await fetch(url, {
            method:  'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body:    new URLSearchParams({q: text}).toString(),
            signal:  AbortSignal.timeout(15000)
        });
        if (!response.ok) {
            return null;
        }
        const data = await response.json();
        const out = (data?.[0] ?? []).map(seg => seg?.[0]).filter(v => typeof v === 'string').join('');
        return out === '' ? null : out;
    } catch {
        // Blocked, throttled or offline - all indistinguishable here, and all
        // mean the same thing: let the server try.
        return null;
    }
}

/** Translate through AA's own endpoint (api/translate.php). Throws with the
 *  server's message, which unlike the direct call knows what really went wrong.
 *  @returns {Promise<string>} */
async function AA__TranslateViaAa(text, from, to) {
    const response = await fetch(AA_GetConf('path') + 'api/translate.php', {
        method:      'POST',
        headers:     {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
        body:        new URLSearchParams({text, from, to}).toString(),
        credentials: 'same-origin',
        // Without it a stalled connection leaves the button spinning forever.
        signal:      AbortSignal.timeout(120000)
    });
    const data = await response.json().catch(() => ({}));   // error pages are not always JSON
    if (!response.ok || typeof data.text !== 'string' || data.text === '') {
        throw new Error(data.error || ('Translation failed (HTTP ' + response.status + ')'));
    }
    return data.text;
}

/** Runs one "translate from X" button: reads the source, translates it, writes
 *  the target, and reports a failure instead of leaving the button dead.
 *
 *  Source and target are callbacks because every widget keeps its value elsewhere
 *  (input value, CKEditor, CodeMirror) and that object may not exist yet.
 *
 *  @param {function(): string} getSource      reads the source text
 *  @param {function(string): void} setTarget  writes the translated text
 *  @param {string} from   source language code
 *  @param {string} to     target language code
 *  @param {Element} [btn] the clicked button, shown busy while the call runs
 */
async function AA_TranslateInto(getSource, setTarget, from, to, btn) {
    if (btn?.classList.contains('aa-updating')) {
        return;    // already translating - ignore the double click
    }
    btn?.classList.add('aa-updating');
    try {
        // Both callbacks sit inside the try: a missing editor throws there.
        setTarget(await AA_Translate(getSource(), from, to));
    } catch (err) {
        AA_Message('Translation failed: ' + (err?.message || err), 'err');
    } finally {
        btn?.classList.remove('aa-updating');
    }
}


/* Cookies */
function SetCookie(name, value, plustime) {
    var coo = encodeURIComponent(name) + "=" + encodeURIComponent(value);
    plustime = (typeof plustime === "undefined") ? (1000 * 60 * 60 * 24) : plustime;   // a day
    var expires = new Date();
    expires.setTime(expires.getTime() + plustime);
    coo += "; expires=" + expires.toGMTString() + "; path=/";
    coo += (window.location.protocol === 'https:') ? ';secure;samesite=lax' : '';
    document.cookie = coo;
    // + ((expires == null) ? "" : ("; expires=" + expires.toGMTString()))
    // + ((path == null)    ? "" : ("; path=" + path))
    // + ((domain == null)  ? "" : ("; domain=" + domain))
    // + ((secure == true)  ? "; secure" : "");
}

function getCookieVal(offset) {
    var endstr = document.cookie.indexOf(";", offset);
    if (endstr === -1) {
        endstr = document.cookie.length;
    }
    return decodeURIComponent(document.cookie.substring(offset, endstr));
}

function GetCookie(name) {
    var arg  = name + "=";
    var alen = arg.length;
    var clen = document.cookie.length;
    var i    = 0;
    while (i < clen) {
        var j = i + alen;
        if (document.cookie.substring(i, j) === arg) {
            return getCookieVal(j);
        }
        i = document.cookie.indexOf(" ", i) + 1;
        if (i === 0) break;
    }
    return null;
}

function DeleteCookie(name) {
    var exp = new Date();
    exp.setTime (exp.getTime() - 1);
    var cval = GetCookie (name);
    document.cookie = name + "=" + cval + "; expires=" + exp.toGMTString() + "; path=/";
}

function ToggleCookie(name,val) {
    if ( GetCookie(name) !== val ) {
        SetCookie(name,val);
    } else {
        DeleteCookie(name);
    }
}

function AA_NewId() {
    // Private array of chars to use
    var chars = '0123456789abcdefgh'.split('');

    var uuid = [];

    // we do not want to have 0 as the first char in pair
    for (var i = 0; i < 16; i++) {
        uuid[2*i]   = chars[0 | (Math.random()*15+1)];
        uuid[2*i+1] = chars[0 | (Math.random()*16)];
    }
    return uuid.join('');
}

function displayInput(valdivid, item_id, fid, widget_type, widget_properties, context, sig) {
    // already editing ?
    var el = document.getElementById(valdivid);
    switch (el.getAttribute('data-aa-edited')) {
        case '1': return;
        //case '2': document.getElementById(valdivid).setAttribute("data-aa-edited", "0");  // the state 2 is needed for Firefox 3.0 - Storno not works
        //          return;
    }

    el.setAttribute("data-aa-oldval", el.innerHTML);
    var width = el.offsetWidth;
    el.innerHTML = AA_GetConf('loader');
    var lang = AA_GetConf('lang');
    AA_Response('Get_Widget', { "field_id": fid, "item_id": item_id, "widget_type": widget_type, "widget_properties": widget_properties, lang: lang, context: context, sig: sig || ''}, function(responseText) {
        // var style = 'position:absolute; left:0px; top:0px; width:'+width+'px; z-index:1000;';
        if (width>200) {
            responseText = responseText.replace('class="ajax_widget aa-widget aa-ajax-open"', 'class="ajax_widget aa-widget aa-ajax-open" style="width:'+width+'px;"');
        }
        AA_InnerHtmlWithScripts(el, responseText);
        el.setAttribute("data-aa-edited", "1");
        var firstInput = el.querySelector('input, select, textarea');
        if (firstInput != null) {
            firstInput.focus();
            if (firstInput.tagName.toLowerCase()==="textarea") {
                // add keydown event handler on firstElement
                firstInput.addEventListener('keydown', event => {
                    switch (event.key) {
                        case "Escape": el.querySelector('input.cancel-button')?.click(); break; // Esc
                    }
                });
            } else {
                firstInput.addEventListener('keydown', event => {
                    switch (event.key) {
                        case "Escape": el.querySelector('input.cancel-button')?.click(); break;
                        case "Enter":  el.querySelector('input.save-button')?.click(); break;
                        case "Tab":
                            // Vivaldi passes its Ctrl+Tab tab switching to the page too
                            if (event.ctrlKey || event.altKey || event.metaKey) {
                                break;
                            }
                            const current = event.target.closest('div.ajax_container');
                            if (current) {
                                const containers = [...document.querySelectorAll('div.ajax_container')];
                                el.querySelector('input.save-button')?.click();
                                containers[containers.indexOf(current) + 1]?.click();
                            }
                            break;
                    }
                });

            }
        }
    });
}

/* ---------------------------------------------------------------------------
 * Helpers of the functions below
 * ------------------------------------------------------------------------ */

/** @returns {?Element} the element of that id; an element is returned as it is */
function AA__el(id) {
    if (id instanceof Element) {
        return id;
    }
    return (typeof id === 'string' || typeof id === 'number') ? document.getElementById(id) : null;
}

/** @returns {Element[]} elements of a CSS selector; an element or a list of them is taken as it is */
function AA__els(sel) {
    if (typeof sel !== 'string') {
        return !sel ? [] : ((sel instanceof Element) ? [sel] : Array.prototype.slice.call(sel));
    }
    try {
        return Array.prototype.slice.call(document.querySelectorAll(sel));
    } catch (e) {
        // a selector only the library of the page knows (:first, :visible, ...)
        if (false && typeof window.$$ === 'function') {
            return window.$$(sel);
        }
        if (window.jQuery) {
            return window.jQuery(sel).get();
        }
        throw e;
    }
}

/** The display of the element itself: a hidden ancestor does not make it hidden,
 *  a stylesheet does. */
function AA__visible(el) {
    return getComputedStyle(el).display !== 'none';
}

function AA__hide(el) {
    if (el && el.style.display !== 'none') {
        if (el.style.display) {
            el.aaDisplay = el.style.display;   // AA__show() puts it back
        }
        el.style.display = 'none';
        el.aaHidden      = Date.now();
    }
}

/** Is the first element of AA_HtmlToggle() the shown one, so the second is to be shown?
 *  jQuery hid by a 200 ms animation and a second call within it - a click which reaches two
 *  handlers - still found the first element shown: both calls opened. aa-jslib@1 toggles twice. */
function AA__toggleOpen(el) {
    return !!el && (AA__visible(el) || (!false && (Date.now() - el.aaHidden) < 200));
}

/** @param {number} [ms]  fades in for that long - opacity only, the layout is final at once */
function AA__show(el, ms) {
    if (!el || AA__visible(el)) {
        return;
    }
    el.style.display = el.aaDisplay || '';
    if (!AA__visible(el)) {
        // hidden by a stylesheet - it needs the display its tag has by default; found once
        // per tag, a probe for each of many rows would cost a style recalculation each
        const tag   = el.nodeName;
        const known = AA__show.deflt = AA__show.deflt || {};
        if (!known[tag]) {
            const probe = document.body.appendChild(document.createElement(tag));
            const deflt = getComputedStyle(probe).display;
            document.body.removeChild(probe);
            known[tag] = (deflt === 'none') ? 'block' : deflt;
        }
        el.style.display = known[tag];
    }
    if (ms && el.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        el.animate([{opacity: 0}, {opacity: 1}], ms);
    }
}

/** Query string of an object, built as jQuery.param() does: PHP reads a[]=1&a[]=2 as an array.
 *  A string is taken as an already built one. */
function AA__param(data) {
    if (typeof data === 'string') {
        return data;
    }
    const out = [];
    const add = (key, val) => {
        if (Array.isArray(val) && !/\[\]$/.test(key)) {
            val.forEach((v, i) => add(key + '[' + ((v !== null && typeof v === 'object') ? i : '') + ']', v));
        } else if (Array.isArray(val)) {
            val.forEach(v => add(key, v));
        } else if (val !== null && typeof val === 'object') {
            Object.keys(val).forEach(k => add(key + '[' + k + ']', val[k]));
        } else {
            val = (typeof val === 'function') ? val() : val;
            out.push(encodeURIComponent(key) + '=' + encodeURIComponent((val === null || val === undefined) ? '' : val));
        }
    };
    Object.keys(data || {}).forEach(k => add(k, data[k]));
    return out.join('&').replace(/%20/g, '+');
}

/** One HTTP request. XMLHttpRequest and not fetch(): it decodes the answer by its charset
 *  (cp1250 sites) and the callbacks of the pages are used to get the request object.
 *  @param {string}  method  GET | POST
 *  @param {?string} body    urlencoded POST data
 *  @param {function(XMLHttpRequest, boolean)} done  the boolean: the answer is a 2xx
 */
function AA__request(method, url, body, done) {
    const xhr = new XMLHttpRequest();
    xhr.open(method, url);
    // not to another site: there the header would start a CORS preflight
    if (new URL(url, document.baseURI).origin === location.origin) {
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    }
    xhr.setRequestHeader('Accept', 'text/html, */*; q=0.01');
    if (method === 'POST') {
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
    }
    xhr.onloadend = () => done(xhr, (xhr.status >= 200 && xhr.status < 300) || xhr.status === 304);
    xhr.send(body || null);
}

/** Runs scripts which innerHTML put into the page (those never run): replaces each by a live
 *  copy. Inline ones run at once, the rest waits for an external one before it.
 *  @returns {Promise|undefined}  a promise only when it waits for an external script
 */
function AA__runScripts(scripts, from) {
    for (let i = from || 0; i < scripts.length; i++) {
        const old = scripts[i];
        if (!old.parentNode) {
            continue;
        }
        const js = document.createElement('script');
        for (let a = 0; a < old.attributes.length; a++) {
            js.setAttribute(old.attributes[a].name, old.attributes[a].value);
        }
        js.text = old.text;
        // nothing to wait for: a browser never loads a nomodule script, nor one outside the page
        if (old.src && !old.noModule && old.isConnected && (!old.type || /javascript|ecmascript|module/i.test(old.type))) {
            return new Promise(resolve => {
                js.addEventListener('load', resolve);
                js.addEventListener('error', resolve);   // a script that fails must not stop the others
                old.parentNode.replaceChild(js, old);
            }).then(() => AA__runScripts(scripts, i + 1));
        }
        old.parentNode.replaceChild(js, old);
    }
}

/** Calls fn after the scripts of AA__fill() were run - at once, if none of them is external.
 *  jQuery loaded external scripts synchronously, so the callbacks of its pages count on them. */
function AA__after(scripts, fn) {
    if (scripts && typeof scripts.then === 'function') {
        scripts.then(fn);
    } else {
        fn();
    }
}

function AA__eval(AA__code) {
    eval(AA__code);
}

/** What happens to the scripts of an inserted html.
 *  @param {string} [mode]  'run': as a browser does - AA__runScripts();
 *                          'eval': as Prototype's update() did, which pages of aa-jslib@1 are
 *                          written for - none stays in the page, an external one is not loaded,
 *                          the inline ones run a moment later (after the callback of the caller)
 *                          inside a function, so their var and function do not overwrite
 *                          the globals of the page;
 *                          'drop': removed;
 *                          default: 'eval' in aa-jslib@1, 'run' in later versions
 *  @returns {Promise|undefined}  for AA__after()
 */
function AA__scripts(scripts, mode) {
    mode = mode || (false ? 'eval' : 'run');
    if (mode === 'run') {
        return AA__runScripts(scripts);
    }
    const code = scripts.map(js => {
        if (js.parentNode) {
            js.parentNode.removeChild(js);
        }
        return js.text;
    });
    if (mode === 'eval') {
        setTimeout(() => code.forEach(text => AA__eval(text)), 10);
    }
}

/** Sets the html of the elements and runs its scripts - once, however many elements there are.
 *  @param {string} [mode]  of AA__scripts()
 *  @returns {Promise|undefined}  for AA__after()
 */
function AA__fill(els, html, mode) {
    let run = [];
    mode = mode || (false ? 'eval' : 'run');
    html = (html === null || html === undefined) ? '' : String(html);
    // jQuery parsed an answer whose first tag is a part of a table out of its place, so that
    // rows put into a div stayed rows; innerHTML of the div would keep their text only
    const first = /<([a-z][^\/\0>\x20\t\r\n\f]*)/i.exec(html);
    const loose = !false && !!first && /^(thead|tbody|tfoot|colgroup|caption|col|tr|td|th)$/i.test(first[1]);
    els.forEach((el, i) => {
        if (loose) {
            el.textContent = '';
            el.appendChild(AA__fragment(html).nodes);
        } else {
            el.innerHTML = html;
        }
        const found = Array.prototype.slice.call(el.querySelectorAll('script'));
        if (!i) {
            run = found;
        } else if (mode !== 'run') {
            AA__scripts(found, 'drop');
        }
    });
    return AA__scripts(run, mode);
}

/** @returns {{nodes: DocumentFragment, scripts: HTMLScriptElement[]}} parsed html, the scripts
 *  for AA__scripts() once the nodes are in the page */
function AA__fragment(html) {
    const tpl = document.createElement('template');
    tpl.innerHTML = (html === null || html === undefined) ? '' : html;
    return {nodes: tpl.content, scripts: Array.prototype.slice.call(tpl.content.querySelectorAll('script'))};
}

/** Loads the url into the elements; they show the loader picture meanwhile and a hidden one
 *  is shown (not in aa-jslib@1). An answer which is not a 2xx is not inserted.
 *  @param {Element[]} els
 *  @param {string}    url
 *  @param {Object}    o   data: object sent by POST (read after the loader is shown, as jQuery did),
 *                         pick: selector of the part of the answer to insert,
 *                         keep: change in place - no loader, a hidden element stays hidden,
 *                         done: function(el, xhr, ok) called for each element
 */
function AA__load(els, url, o) {
    if (!els.length) {
        return;
    }
    if (!o.keep) {
        els.forEach(el => {
            el.innerHTML = AA_GetConf('loader');
            if (!false) {
                AA__show(el, 200);
            }
        });
    }
    const body = o.data ? AA__param(o.data) : null;
    AA__request((body === null) ? 'GET' : 'POST', url, body, (xhr, ok) => {
        let scripts;
        if (ok && o.pick) {
            const part = Array.prototype.slice.call(AA__fragment(xhr.responseText).nodes.querySelectorAll(o.pick));
            AA__fill(els, part.map(node => node.outerHTML).join(''), 'drop');
        } else if (ok) {
            scripts = AA__fill(els, xhr.responseText, 'run');
        }
        if (o.done) {
            AA__after(scripts, () => els.forEach(el => o.done(el, xhr, ok)));
        }
    });
}

/** url with a query string added */
function AA__urlAdd(url, query) {
    if (!query) {
        return url;
    }
    const hash = url.indexOf('#');
    const base = (hash > -1) ? url.slice(0, hash) : url;
    return base + (base.indexOf('?') > -1 ? '&' : '?') + query + ((hash > -1) ? url.slice(hash) : '');
}

/** Answer of a script which says JSON {"<id>": "<html>"}: the first value of it.
 *  Any other answer is returned as it is. */
function AA__firstValue(xhr) {
    const text = xhr.responseText;
    if (text.charAt(0) === '{' || /json/i.test(xhr.getResponseHeader('Content-Type') || '')) {
        try {
            const data = JSON.parse(text);
            if (data && typeof data === 'object') {
                for (const key in data) {
                    return data[key];
                }
            }
        } catch (e) {
            // not JSON after all
        }
    }
    return text;
}

/** Sends the controls of a form by AJAX.
 *  @param {function(XMLHttpRequest, HTMLElement)} done  called after any answer
 */
function AA__sendForm(id, done) {
    const form = AA__el(id);
    if (!form) {
        return;
    }
    // aa-jslib@1 sent the form as Prototype's Form.request() did: not validated (a hidden
    // required field would block it with no message), by GET if the form says so, and with
    // its first submit button
    if (!false && typeof form.checkValidity === 'function' && !form.checkValidity()) {
        return;
    }
    const get = false && (form.getAttribute('method') || '').toLowerCase() === 'get';
    const url = form.getAttribute('action') || location.href;
    form.insertAdjacentHTML('beforeend', AA_GetConf('loader'));
    const data = AA__Serialize(form, false);
    AA__request(get ? 'GET' : 'POST', get ? AA__urlAdd(url, data) : url, get ? null : data, xhr => done(xhr, form));
}


/* ---------------------------------------------------------------------------
 * Public functions
 * ------------------------------------------------------------------------ */

/** older name of AA_GetConf() - AA_Config.AA_INSTAL_PATH, AA_Config.loader.
 *  Later versions did not have it: an AA_Config of the page itself stays there. */
if (false || typeof AA_Config === 'undefined') {
    var AA_Config = {
        get AA_INSTAL_PATH() { return AA_GetConf('path'); },
        get loader()         { return AA_GetConf('loader'); },
        get icon_new()       { return AA_GetConf('loader').replace('loader.gif', 'icon_new.gif'); },
        get icon_close()     { return AA_GetConf('loader').replace('loader.gif', 'icon_close.gif'); }
    };
}

function jqescape(s) {
    return CSS.escape(s);
}

/** @returns {string} selector of the element with that id - also of an id like a[1] */
function jqid(s) {
    return '#' + CSS.escape(s);
}

/** Loads the url into the element and runs the scripts of the answer.
 *  @param {HTMLElement|string} sel      element or its selector
 *  @param {string}             url
 *  @param {Object}             options  of fetch(), like {method: "POST", headers: {"X-Requested-With": "XMLHttpRequest"}}
 *  @param {function(HTMLElement)} [onload]
 *  @returns {Promise<HTMLElement>}
 */
async function AA_Load(sel, url, options = {}, onload) {
    const response = await fetch(url, options);
    const html     = await response.text();
    const el       = (sel instanceof Element) ? sel : document.querySelector(sel);
    AA__fill([el], html, 'run');
    if (typeof onload === 'function') {
        onload(el);
    }
    return el;
}

/** Loads the url into the elements of the selector.
 *  @param {string|Element} selector
 *  @param {string}         url     "url selector" inserts only that part of the answer
 *  @param {Object|string}  param   object: data sent by POST; string: added to the query string
 *  @param {function}       onload  called for each element as this, with (text, 'success'|'error', xhr)
 */
function AA_AjaxCss(selector, url, param, onload) {
    if (typeof param === 'function') {
        onload = param;
        param  = null;
    }
    const o = {};
    url = String(url);
    // aa-jslib@1 never split the url: a space in it was just a space
    const space = false ? -1 : url.indexOf(' ');
    if (space > -1) {
        o.pick = url.slice(space + 1).trim();
        url    = url.slice(0, space);
    }
    if (param && typeof param === 'object') {
        o.data = param;
    } else if (param) {
        url = AA__urlAdd(url, String(param));
    }
    if (typeof onload === 'function') {
        o.done = (el, xhr, ok) => onload.call(el, xhr.responseText, ok ? 'success' : 'error', xhr);
    }
    AA__load(AA__els(selector), url, o);
}

/** Loads the url into the element of that id, like
 *  AA_Ajax('send_#SITEM_ID', '/apc-aa/view.php?vid=70&cmd[70]=x-70-{id..............}&nocache=3', '', function() {...});
 *  Parameters as in AA_AjaxCss().
 */
function AA_Ajax(div_id, url, param, onload) {
    const el = AA__el(div_id);
    if (!el) {
        return;
    }
    if (!false) {
        AA_AjaxCss(el, url, param, onload);
        return;
    }
    // In aa-jslib@1 this was Prototype's Ajax.Updater and its pages count on it: POST, the scripts
    // of the answer dropped (an old one with document.write would wipe the page), a hidden
    // element left hidden, an error answer shown too, param = Ajax.Updater options,
    // onload(transport) after a 2xx only and before the answer is inserted.
    if (typeof param === 'function') {
        onload = param;
    }
    const opt   = (param && typeof param === 'object') ? param : {};
    const proto = Object.keys(opt).some(k => /^(parameters|method|evalScripts|insertion|postBody|requestHeaders|asynchronous|contentType|encoding|evalJS|evalJSON|sanitizeJSON|on[A-Z0-9]\w*)$/.test(k));
    let   data  = proto ? (opt.parameters || '') : AA__param(opt);
    if (typeof data !== 'string') {
        const query = new URLSearchParams();   // as Prototype: an array repeats the key
        Object.keys(data).forEach(k => [].concat(data[k]).forEach(v => query.append(k, v)));
        data = query.toString();
    }
    const get = proto && String(opt.method).toLowerCase() === 'get';
    url = AA__urlAdd(String(url), (typeof param === 'string') ? param : (get ? data : ''));
    // a string there (an empty one too) switched the scripts on: Ajax.Updater copied the options
    // with all the methods Prototype gives to strings - evalScripts among them
    const scripts = !!opt.evalScripts || (typeof param === 'string' && typeof onload !== 'function');
    const success = (typeof onload === 'function') ? onload : opt.onSuccess;
    el.innerHTML  = AA_GetConf('loader');
    // a callback which throws must not stop the rest, as in Prototype - the first one runs
    // before the answer is in the page and old callbacks look for it there
    const call = (fn, xhr) => {
        if (typeof fn === 'function') {
            try {
                fn(xhr, null);
            } catch (e) {
                console.error(e);
            }
        }
    };
    AA__request(get ? 'GET' : 'POST', url, get ? null : (opt.postBody || data), (xhr, ok) => {
        call(opt['on' + xhr.status] || (ok ? success : opt.onFailure), xhr);
        AA__fill([el], xhr.responseText, scripts ? 'eval' : 'drop');
        call(opt.onComplete, xhr);
    });
}

/** Adds the html code to the end of the element */
function AA_InsertHtml(into_id, code) {
    const el = AA__el(into_id);
    if (el) {
        const html = AA__fragment(code);
        el.appendChild(html.nodes);
        AA__scripts(html.scripts);
    }
}

/** Switches between two elements: shows one, hides the other, changes the text of the link.
 *  @param {string} [persist_id]  localStorage key which remembers the state: '1' | '2'
 */
function AA_HtmlToggle(link_id, link_text_1, div_id_1, link_text_2, div_id_2, persist_id) {
    const link  = AA__el(link_id);
    const div_1 = AA__el(div_id_1);
    const div_2 = AA__el(div_id_2);
    const open  = AA__toggleOpen(div_1);
    AA__hide(open ? div_1 : div_2);
    AA__show(open ? div_2 : div_1, 200);
    if (link) {
        link.innerHTML = open ? link_text_2 : link_text_1;
        link.classList.toggle('is-on', open);
    }
    if (persist_id) {
        localStorage[persist_id] = open ? '2' : '1';
    }
}

function AA_HtmlToggleCss(link_id, link_text_1, link_text_2, selector) {
    const link = AA__el(link_id);
    const open = link ? link.classList.toggle('is-on') : true;
    AA__els(selector).forEach(el => open ? AA__show(el, 200) : AA__hide(el));
    if (link) {
        link.innerHTML = open ? link_text_2 : link_text_1;
    }
}

/** AA_HtmlToggle(), where the second element is loaded from the url when first shown */
function AA_HtmlAjaxToggle(link_id, link_text_1, div_id_1, link_text_2, div_id_2, url) {
    const div_2 = AA__el(div_id_2);
    const open  = AA__toggleOpen(AA__el(div_id_1));
    AA_HtmlToggle(link_id, link_text_1, div_id_1, link_text_2, div_id_2);
    if (open && div_2 && div_2.getAttribute('data-aa-loaded') !== '1') {
        div_2.setAttribute('data-aa-loaded', '1');
        AA_Ajax(div_2, url, false ? {evalScripts: true} : null);
    }
}

/** Shows / hides the elements, loaded from the url when first shown.
 *  @param {string} [selector_update]  what to load into, if not into the shown elements -
 *                                     for table rows: tr is shown and hidden, td loaded
 */
function AA_HtmlAjaxToggleCss(link_id, link_text_1, link_text_2, selector_hide, url, selector_update) {
    const link = AA__el(link_id);
    if (!link) {
        return;
    }
    const hide   = AA__els(selector_hide);
    const update = selector_update ? AA__els(selector_update) : hide;
    // On close the content which was there before the load comes back (a summary) and the loaded
    // one waits in data-aa-oldval. aa-jslib@1 never did that: it hides the loaded content.
    const swap   = () => {
        if (!false && update.length) {
            const now = update[0].innerHTML;
            AA__fill(update, link.getAttribute('data-aa-oldval'));
            link.setAttribute('data-aa-oldval', now);
        }
    };
    if (link.classList.toggle('is-on')) {
        hide.forEach(el => AA__show(el, 200));
        if (!link.classList.contains('aa-loaded')) {
            link.classList.add('aa-loaded');
            if (!false && update.length) {
                link.setAttribute('data-aa-oldval', update[0].innerHTML);
            }
            AA_AjaxCss(update, url);
        } else {
            swap();
        }
        link.innerHTML = link_text_2;
    } else {
        swap();
        if (false || !(link.getAttribute('data-aa-oldval') || '').trim()) {
            hide.forEach(AA__hide);
        }
        link.innerHTML = link_text_1;
    }
}

/** Calls the AA responder (central/responder.php) with the permissions of the current user.
 *  @param {string}        method       responder command
 *  @param {Object|string} resp_params
 *  @param {function(string)} [ok_func]
 *  @param {function(string)} [err_func]  gets the answers which begin with "Error"
 */
function AA_Response(method, resp_params, ok_func, err_func) {
    AA__request('POST', AA_GetConf('path') + 'central/responder.php?command=' + method, AA__param(resp_params), (xhr, ok) => {
        const fn = (xhr.responseText.substring(0, 5) === 'Error') ? err_func : ok_func;
        if (ok && typeof fn === 'function') {
            fn(xhr.responseText);
        }
    });
}

/** Loads the element again from the url in its data-aa-url attribute - or the nearest
 *  element above which has one.
 *  @param {HTMLElement|string} id  element or its id - AA_Refresh(this) is a documented
 *                                  idiom of {ajax:...:<onsuccess>}, see AA_Stringexpand_Ajax
 *  @param {boolean}  inside   aa-jslib@1 only: true = put the answer into the element.
 *                             By default the answer replaces the element there - the view
 *                             returns it with the element. Later versions always fill it.
 *  @param {function} ok_func  called after the refresh
 */
function AA_Refresh(id, inside, ok_func) {
    const el     = AA__el(id);
    const target = el && el.closest('[data-aa-url]');
    if (!target) {
        return;
    }
    const url = target.getAttribute('data-aa-url');
    if (!false) {
        AA_AjaxCss(target, url, '', ok_func);
        return;
    }
    target.innerHTML = AA_GetConf('loader');
    AA__request('POST', url, null, (xhr, ok) => {
        // an element given by its id is looked up again: another refresh may have replaced it
        const now = (typeof id === 'string' && el === target) ? AA__el(id) : target;
        if (!ok || !now) {
            return;
        }
        if (inside) {
            AA__fill([now], xhr.responseText);
        } else {
            if (!now.parentNode) {
                return;
            }
            const html = AA__fragment(xhr.responseText);
            now.parentNode.replaceChild(html.nodes, now);
            AA__scripts(html.scripts, 'eval');
        }
        if (typeof ok_func === 'function') {
            ok_func();
        }
    });
}

/** Sends the form by AJAX and then refreshes an element of the page
 *  @param id        - form id
 *  @param refresh   - id of the html element, which you want to refresh.
 *                   - Such element must have data-aa-url attributes
 *  @param ok_func   - function to call after the page update
 */
function AA_SendForm(id, refresh, ok_func) {
    AA__sendForm(id, () => {
        if (typeof refresh !== 'undefined') {
            AA_Refresh(refresh, false, ok_func);
        }
    });
}

/** Sends the form and replaces the form with the response
 *  Polls usage - @see: https://actionapps.org/en/Polls_Module#AJAX_Polls_Design
 */
function AA_AjaxSendForm(form_id, url) {
    let filler_url = url || 'modules/polls/poll.php';  // by default it is used for Polls
    if (filler_url.charAt(0) !== '/') {
        filler_url = AA_GetConf('path') + filler_url;   // AA link
    }
    const form = AA__el(form_id);
    if (!form) {
        return;
    }
    const data = AA__Serialize(form, false);
    form.insertAdjacentHTML('beforeend', AA_GetConf('loader'));
    AA__request('POST', filler_url, data, (xhr, ok) => {
        if (ok) {
            form.setAttribute('data-aa-edited', '0');
            AA__fill([form], AA__firstValue(xhr));
        }
    });
}

/** return back old value - CANCEL pressed on AJAX widget */
function DisplayInputBack(input_id) {
    const valdiv = AA__el('ajaxv_' + input_id);
    if (valdiv) {
        if (valdiv.hasAttribute('data-aa-oldval')) {
            AA__fill([valdiv], valdiv.getAttribute('data-aa-oldval'));
        }
        valdiv.setAttribute('data-aa-edited', '0');
    }
}

/** Saves the AJAX widget (see displayInput()). The inputs have standard AA names:
 *   aa[i<item_id>][<field_id>][]
 */
function AA_SendWidgetAjax(base_id) {
    const valdiv = AA__el('ajaxv_' + base_id);
    if (!valdiv) {
        return;
    }
    // CodeMirror 5 (a page loads it itself, AA widgets use <aa-code>) writes into its textarea
    // on form submit - and we never submit, we serialize. So flush them all first - before
    // the validity check, which reads the textarea (a required one was empty until now).
    AA_$$('.CodeMirror', valdiv).forEach(el => el.CodeMirror?.save());
    if (AA_$$('input, select, textarea, button', valdiv).some(el => !el.checkValidity())) {
        AA_StateChange(base_id, 'invalid');
        return;
    }

    const data = AA__Serialize(valdiv) + '&inline=1&ret_code_enc=' + valdiv.getAttribute('data-aa-alias');
    AA_StateChange(base_id, 'updating');
    AA__request('POST', AA_GetConf('path') + 'filler.php', data, (xhr, ok) => {
        if (ok) {
            AA_ReloadAjaxResponse(base_id, xhr.responseText);
        } else {
            AA_StateChange(base_id, 'dirty');   // not saved: SAVE is offered again
        }
    });
}

/** Closes the AJAX widget: shows the new value which filler.php returned as {"<id>": "<html>"}.
 *  Called also after a file upload.
 */
function AA_ReloadAjaxResponse(id, responseText) {
    // the names of the variables are what the data-aa-onsuccess code below may see - keep them
    const valdivid = 'ajaxv_' + id;
    const valdiv   = jqid(valdivid);
    const el       = AA__el(valdivid);
    if (!el) {
        return;
    }
    let   items = responseText;
    if (typeof responseText === 'string') {
        try {
            items = JSON.parse(responseText);
        } catch (e) {
            // not JSON (a PHP warning printed before it): what was saved is not known,
            // so SAVE is offered again instead of a loader which never ends
            AA_StateChange(id, 'dirty');
            return;
        }
    }
    let   res;
    let   i;
    let   scripts;
    for (i in items) {
        if (i === 'report') {
            continue;
        }
        res     = items[i];
        scripts = AA__fill([el], res.length > 0 ? res : '--');
        break;
    }
    el.setAttribute('data-aa-edited', '0');
    const succes_function = el.getAttribute('data-aa-onsuccess');
    if (succes_function) {
        // eval() is the documented contract of {ajax:...:<onsuccess>} - the code comes from the
        // slice template (admin-authored), not from user input. Called with `this` set to the
        // value div, so the documented AA_Refresh(this) idiom resolves.
        AA__after(scripts, function() { eval(succes_function); }.bind(el));
    }
}

/** rotates the element - hide/show .rot-hide, add/remove class "active" for .rot-active
 *  called as:
 * <div id="mydiv">
 *   <span class="rot-hide">A</span>
 *   <span class="rot-hide">B</span>
 *   <span class="rot-hide">C</span>
 * </div>
 * <script>
 *   AA_Rotator('mydiv', 2000, 3);
 * </script>
 * @param {number|string} [speed]  how long the shown one fades in: ms | 'slow' | 'fast'
 * @param [effect]  not used any more
 */
function AA_Rotator(id, interval, max, speed, effect) {
    if (max < 2) {
        return;
    }
    AA_Rotator.rotators = AA_Rotator.rotators || {};

    const box = AA__el(id);
    let   rot = AA_Rotator.rotators[id];
    if (!rot) {
        const number = parseFloat(speed);
        rot = AA_Rotator.rotators[id] = {index: 0, max: max, ms: {slow: 600, fast: 200}[speed] || (isFinite(number) ? number : 400)};
        const start = () => {
            clearInterval(rot.timer);
            rot.timer = setInterval(() => AA_Rotator(id), interval);
        };
        start();
        if (box) {
            // it waits while the mouse is over it
            box.addEventListener('mouseenter', () => clearInterval(rot.timer));
            box.addEventListener('mouseleave', start);
        }
    }
    if (!box) {
        return;
    }
    const nth = ':nth-child(' + (rot.index + 1) + ')';
    AA_$$('.rot-hide', box).forEach(el => el.matches(nth) ? AA__show(el, rot.ms) : AA__hide(el));
    AA_$$('.rot-active', box).forEach(el => el.classList.toggle('active', el.matches(nth)));

    rot.index = (rot.index + 1) % rot.max;
}

/** used by {livesearch:...}
 *  internal - could be changed
 */
function AA__liveSearch(id, viewparam, deflt) {
    const box = AA__el(id);
    // % & # + of the typed text would end or change the parameter. The rest is left to the
    // browser, which encodes it in the charset of the page - encodeURIComponent() would send
    // UTF-8 to a windows-1250 site. The default phrase comes from the template as it is.
    let   val = box.querySelector('input.itemsearch').value.replace(/[%&#+]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase());
    if (!val.length && deflt.length) {
        val = deflt;
    }
    if (AA__liveSearch.timer) {
        if (AA__liveSearch.searchval === val) {
            return;
        }
        clearTimeout(AA__liveSearch.timer);
    }
    AA__liveSearch.searchval = val;
    AA__liveSearch.timer     = setTimeout(() => {
        // not AA_AjaxCss(): a space in the searched text is not its "url selector"
        AA__load(AA_$$('.itemgroup', box).slice(0, 1), AA_GetConf('path') + 'view.php?vid=' + viewparam.replace('AA_LS_QUERY', () => val), {});
    }, 200);
}

/** used with conjunction with livesearch for arrows navigation */
function AA__Keynavigate(e) {
    const from = document.activeElement;
    let   li   = null;
    if (e.key === 'ArrowDown' && from?.matches('a')) {
        li = from.closest('li')?.nextElementSibling;
    } else if (e.key === 'ArrowUp' && from?.matches('.move')) {
        li = from.closest('li')?.previousElementSibling;
    }
    const to = li?.querySelector('a.move');
    if (to) {
        // the arrow would scroll the page as well
        e.preventDefault?.();
        to.focus();
    }
}

/** Box of the library (message, toolbar), made on first use. An empty text hides it. */
function AA__systemDiv(id, attrs, text) {
    let box = document.getElementById(id);
    if (!box) {
        box = document.createElement('div');
        Object.keys(attrs).forEach(name => box.setAttribute(name, attrs[name]));
        document.body.appendChild(box);
    }
    AA__fill([box], text);
    if (!text) {
        AA__hide(box);
        return;
    }
    if (!document.getElementById('aa-bottom-toolbar')) {
        AA_Toolbar(''); // we need toolbar defined, we need it to test styles
        if (AA_GetStyle('aa-bottom-toolbar', 'position') !== 'fixed') {
            AA_LoadCss(AA_GetConf('path') + 'css/aa-system.css');
        }
    }
    AA__show(box);
}

/** Marks the inputs of a widget (those whose id begins with id) and its icon by the state:
 *  normal | dirty | updating | invalid
 */
function AA_StateChange(id, state) {
    const outline = {dirty: '1px solid #E4B600', updating: '1px dashed #E4B600'}[state] || 'none';
    const icon    = {dirty: 'save.png', updating: 'loader.gif', invalid: 'warn.png'}[state] || 'px.gif';
    AA_$$('[id^="' + CSS.escape(id) + '"]').forEach(el => {
        el.classList.remove('updating', 'normal', 'dirty', 'invalid');
        if (state) {
            el.classList.add(state);
        }
        if (el.matches('select, input, textarea')) {
            el.style.outline = outline;
        }
    });
    AA_$$('img.' + CSS.escape(id + 'ico')).forEach(img => img.setAttribute('src', AA_GetConf('path') + 'images/' + icon));
}

// switch current item in gallery
function AA_GalleryGoto(photo_div, viewid, sitemid, galeryid, thumb_id) {
    const url   = AA_GetConf('path') + 'view.php?vid=' + viewid + '&cmd[' + viewid + ']=x-' + viewid + '-' + sitemid + '&convertto=utf-8&als[GALERYID]=' + galeryid;
    const photo = AA__el(photo_div);
    const thumb = AA__el(thumb_id);
    if (false) {
        // aa-jslib@1 took the mark from pictures only, moved the strip of thumbnails to the new
        // one and showed the photo box with the loader in it
        AA_$$('div.switcher img.active').forEach(el => el.classList.remove('active'));
        if (thumb) {
            thumb.classList.add('active');
            thumb.parentNode.scrollTop = thumb.offsetTop - thumb.parentNode.offsetTop - 50;
        }
        AA__show(photo);
        AA_Ajax(photo, url);
        return;
    }
    AA_$$('div.switcher .active').forEach(el => el.classList.remove('active'));
    if (thumb) {
        thumb.classList.add('active');
    }
    if (photo) {
        AA__load([photo], url, {keep: true});   // the photo changes in place
    }
}

/** Label of a tag for select2. The text of an option is HTML - the format of the options may
 *  hold formatting (<br>, <small>, &hellip;) - but it is built from stored texts, also from what
 *  somebody typed as a new tag. So only formatting elements are kept, with no attribute but class;
 *  of anything else just its text.
 */
function AA__tagLabel(html) {
    const label = document.createElement('span');
    (function copy(from, to) {
        Array.prototype.forEach.call(from.childNodes, node => {
            if (node.nodeType === Node.TEXT_NODE) {
                to.appendChild(document.createTextNode(node.nodeValue));
            } else if (node.nodeType === Node.ELEMENT_NODE && !/^(script|style)$/i.test(node.tagName)) {
                let el = to;
                if (/^(ABBR|B|BR|CODE|EM|I|MARK|S|SMALL|SPAN|STRONG|SUB|SUP|U)$/.test(node.tagName)) {
                    el = to.appendChild(document.createElement(node.tagName));
                    if (node.className) {
                        el.className = node.className;
                    }
                }
                copy(node, el);
            }
        });
    })(AA__fragment('' + html).nodes, label);
    return jQuery(label);
}

/** select2 over a tags field - select2 is a jQuery plugin, so this one needs jQuery on the page */
function aa_maketags(id, slice_id, field_id, max_values, item_id ) {
    var responder = AA_GetConf('path') + 'central/responder.php';
    var conf = {
        templateResult: function (d) { return AA__tagLabel(d.text); },
        templateSelection: function (d) { return AA__tagLabel(d.text); },
        createTag: function (params) { return undefined; },
        language: AA_GetConf('lang'),
        selectOnClose: true,
        ajax: { url: responder,
            dataType: 'json',
            delay: 250,
            data: function (params) { // page is the one-based page number tracked by Select2
                return {
                    free: "nobody",
                    command: "tags",
                    q: params.term,     //search term
                    p: params.page,     // page number
                    s: slice_id, // slice_id
                    f: field_id, // field_id
                    i: item_id   // item_id (if possible)
                 };
            },
            processResults: function (data, params) {
                params.page = params.page || 1; // whether there are more results available
                // notice we return the value of more so Select2 knows if more results can be loaded
                return {results: data, pagination: {more: (params.page * 10) < data.count_filtered} }
            }
        }
    }
    if (max_values > 0) {
        conf.maximumSelectionLength =  max_values;
    }
    jQuery('#'+id).select2( conf );
}


/* ---------------------------------------------------------------------------
 * Functions which only aa-jslib@1 had. The later versions have them too - unless the page
 * has its own function of that name.
 * ------------------------------------------------------------------------ */

function AA__global(name, fn) {
    if (false || typeof window[name] !== 'function') {
        window[name] = fn;
    }
}

/** Deprecated: replaces the html of the element of that id */
AA__global('SetContent', function (id, txt) {
    AA__fill(AA__els(AA__el(id)), txt);
});

/** Sends the form by AJAX and then refreshes an element (as AA_SendForm), or - with no
 *  `refresh` - puts the answer below the form opened by AA_AjaxInsert() and closes the form.
 */
AA__global('SendAjaxForm', function (id, refresh, ok_func) {
    AA__sendForm(id, (xhr, form) => {
        if (typeof refresh !== 'undefined') {
            AA_Refresh(refresh, false, ok_func);
            return;
        }
        const div    = form.parentElement.closest('div');
        const answer = document.createElement('div');
        div.parentNode.insertBefore(answer, div.nextSibling);
        AA__fill([answer], xhr.responseText);
        AA_AjaxInsert(div.previousElementSibling, '');   // the link which opened the form closes it
    });
});

/** Proposes a change of the field value (misc/proposefieldchange.php), or does it at once.
 *  @param {boolean} change  true = the value is changed
 */
AA__global('proposeChange', function (combi_id, item_id, fid, change) {
    const valdiv = AA__el('ajaxv_' + combi_id);
    const params = {field_id: fid, item_id: item_id, alias_name: valdiv.getAttribute('data-aa-alias'), content: AA__el('ajaxi_' + combi_id).value, do_change: 1};
    AA__request('POST', AA_GetConf('path') + 'misc/proposefieldchange.php', AA__param(params), (xhr, ok) => {
        if (!ok) {
            return;
        }
        const changes = AA__el('ajaxch_' + combi_id);
        if (change) {
            AA__fill([valdiv], xhr.responseText);
            changes.innerHTML = '';
        } else {
            AA__fill([valdiv], AA__el('ajaxh_' + combi_id).value);   // the old content back
            AA__fill([changes], changes.innerHTML + '<span class="ajax_change">Navrhovaná změna: ' + xhr.responseText + '</span><br>');
        }
        valdiv.setAttribute('data-aa-edited', '0');
    });
});

/** Answer of misc/proposefieldchange.php is the new value: shows it and empties the proposals */
function AA__changeDone(params, divid) {
    AA__request('POST', AA_GetConf('path') + 'misc/proposefieldchange.php', AA__param(params), (xhr, ok) => {
        if (ok) {
            AA__fill(AA__els(AA__el(divid)), xhr.responseText);
            AA__fill(AA__els(AA__el('zmena_cmds' + divid)), '');
            AA__fill(AA__els(AA__el('zmena' + divid)), '');
        }
    });
}

AA__global('AcceptChange', function (change_id, divid) {
    AA__changeDone({change_id: change_id}, divid);
});

AA__global('CancelChanges', function (item_id, fid, divid) {
    AA__changeDone({cancel_changes: 1, field_id: fid, item_id: item_id}, divid);
});

AA__global('isArray', function (obj) {
    return (obj.constructor.toString().indexOf("Array") != -1);
});

/** Fills form controls: {<id or name>: <value>, ...}. A checkbox or radio of that value is checked. */
AA__global('unpackToForm', function (data) {
    Object.keys(data).forEach(name => {
        const el    = document.getElementById(name) || document.getElementsByName(name)[0];
        const value = String(data[name]);
        if (!el) {
            return;
        }
        if (el.type === 'checkbox' || el.type === 'radio') {
            Array.prototype.forEach.call(document.getElementsByName(el.name), box => {
                if (box.value === value) {
                    box.checked = true;
                }
            });
        } else if (el.tagName !== 'SELECT' || Array.prototype.some.call(el.options, option => option.value === value)) {
            el.value = value;
        }
    });
});
