/** Fills the fields of the forms (an array of them) from a string made by jQuery .serialize().
 *  Fields are found by name: text fields of one name take the values in their order, a checkbox,
 *  radio or option is switched on where its value is among them. Nothing is switched off here -
 *  reset the form first.
 */
function FormSaverFill(forms, data) {
    var TYPES = {
        checked:  ' radio checkbox ',
        selected: ' option select-one select-multiple ',
        value:    ' button color date datetime datetime-local email hidden month number password range reset search submit tel text textarea time url week '
    };
    var has = Object.prototype.hasOwnProperty;
    var values = {}, fields = {}, names = [], pairs, pair, name, i;

    pairs = data.split('&');
    for (i = 0; i < pairs.length; i++) {
        pair = pairs[i].split('=');
        if (pair.length < 2) {
            continue;
        }
        name = decodeURIComponent(pair[0].replace(/\+/g, '%20'));
        if (!has.call(values, name)) {
            values[name] = [];
            names.push(name);
        }
        values[name].push(decodeURIComponent(pair[1].replace(/\+/g, '%20')));
    }
    forms.forEach(function (form) {
        var el, j;
        for (j = 0; j < form.elements.length; j++) {
            el = form.elements[j];
            if (/^(input|select|textarea|button)$/i.test(el.nodeName) && !(el.matches || el.msMatchesSelector).call(el, ':disabled')) {
                if (!has.call(fields, el.name)) {
                    fields[el.name] = [];
                }
                fields[el.name].push(el);
            }
        }
    });
    names.forEach(function (name) {
        (has.call(fields, name) ? fields[name] : []).forEach(function (el, elIndex) {
            var type = ' ' + (el.type || el.nodeName).toLowerCase() + ' ';
            var prop = TYPES.checked.indexOf(type) > -1 ? 'checked' : (TYPES.selected.indexOf(type) > -1 ? 'selected' : '');

            values[name].forEach(function (value, valueIndex) {
                var targets, j;
                if (prop) {
                    targets = el.options || [el];
                    if (el.multiple && valueIndex === 0) {
                        el.selectedIndex = -1;
                    }
                    for (j = 0; j < targets.length; j++) {
                        if (targets[j].value === value) {
                            targets[j][prop] = true;
                        }
                    }
                } else if (TYPES.value.indexOf(type) > -1 && elIndex === valueIndex) {
                    el.value = value;
                }
            });
        });
    });
}

function buildSearchesList(searches, searchesList, form, container, text) {
    searchesList.empty();

    if (searches.length) {
        searchesList.append( $('<div class=aa-form-saver__lbl>'+text+'</div>') );
    }

    var btn_counter=0;

    // Loops over each previous search to create a list shown to the user.
    // Each item of the list shown will display as a mnemonic name the
    // value of the main field, and a sublist containing all the fields
    // of the form displayed only when the user hovers or focuses on
    // the mnemonic name.
    // Every time the user clicks, or press ENTER or SPACE on an item
    // of the list, the form is autofilled using the selected set of values.
    for (var i = 0; i < searches.length; i++) {
        // Converts each item in the list retrieved from the local storage
        // into a JSON-parsable string and then convert it into its
        // equivalent object.
        var params = JSON.parse('{"' +
            decodeURIComponent(
                searches[i]
                    .replace(/&/g, '","')
                    .replace(/=/g, '":"')
                    .replace(/\+/g, ' ')
            ) +
            '"}'
        );

        // Just find the first value
        var firstinput;
        for (firstinput in params) {
            break;
        }

        // Adds the sublist to the main list and add the event handler
        // for the click and the keypress events
        (function(searchData) {
            var btn_text = params[firstinput];
            if (btn_text.length == 0) {
                btn_text = '-'+(++btn_counter)+'-';
            } else if (btn_text.length > 16) {
                btn_text = btn_text.substring(0,16)+'…';
            }
            searchesList.append(
                $('<span tabindex=0 class=aa-form-saver__btn>')
                    .text(btn_text)
                    .on('click keypress', function(event) {
                        if (event.type !== 'keypress' || event.key === 'Enter' || event.key === ' ') {
                            if (container == '') {
                                form.trigger('reset');
                            } else {
                                // reset the sub form
                                $(container+' input:checkbox').prop( "checked", false );
                                $(container+' select:selected').prop( "selected", false );
                            }
                            FormSaverFill(form.get(), searchData);
                        }
                    })
            );
        })(searches[i]);
    }
}

function FormSaver(search_id, container, text) {
    var searchesList = $('#aa-fs-' + search_id);
    var form = $((container == '') ? ('#aa-fs-' + search_id) : container).closest('form');
    var searches = window.localStorage.getItem('aafs_' + search_id);

    searches = (searches === null) ? [] : JSON.parse(searches);
    buildSearchesList(searches, searchesList, form, container, text);

    form.submit(function (event) {
        // The last performed search is at the top of the list.
        // Besides, the demo avoid storing the same
        // search multiple times, so the code searches for duplicates and
        // removes them. Finally, the demo stores a maximum of 10 searches per user.
        var currentSearch = container == '' ? form.serialize() : $(container + ' input, ' + container + ' select, ' + container + ' textarea').serialize();
        searches.unshift(currentSearch);
        // Removes the duplicates
        for (var i = 1; i < searches.length; i++) {
            if (searches[0] === searches[i]) {
                searches.splice(i, 1);
            }
        }

        // Stores only the last 5 searches
        if (i === searches.length && searches.length > 5) {
            searches.pop();
        }

        // Stores the new list into the local storage
        window.localStorage.setItem('aafs_' + search_id, JSON.stringify(searches));

        buildSearchesList(searches, searchesList, form, container, text);
    });
}