// {formsaver} fills the form from a string of jQuery .serialize() by itself - what each kind of field takes from it.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// a classic script with global functions, not a module
const source = readFileSync(new URL('../../javascript/form-saver/form-saver.js', import.meta.url), 'utf8');
const FormSaverFill = new Function(`${source}; return FormSaverFill;`)();

const field = (nodeName, type, name, more = {}) => ({ nodeName, type, name, value: '', disabled: false, matches(selector) { return selector === ':disabled' && this.disabled; }, ...more });
const text = (name, value = '', more = {}) => field('INPUT', 'text', name, { value, ...more });
const box = (type, name, value, checked = false) => field('INPUT', type, name, { value, checked });
const select = (name, values, chosen = [], multiple = false) => {
    const options = values.map(value => ({ value, selected: chosen.includes(value) }));
    const element = field('SELECT', multiple ? 'select-multiple' : 'select-one', name, { options, multiple });
    // as in a browser: -1 leaves nothing chosen
    return Object.defineProperty(element, 'selectedIndex', { set: index => options.forEach((option, i) => { option.selected = i === index; }) });
};
const chosen = element => element.options.filter(option => option.selected).map(option => option.value);
const form = (...elements) => [{ elements }];

test('text fields of one name take the values in their order', () => {
    const [a1, a2, a3, other] = [text('a', 'old'), text('a', 'old'), text('a', 'old'), text('b', 'old')];
    FormSaverFill(form(a1, a2, a3, other), 'a=first&a=second');
    assert.deepEqual([a1.value, a2.value, a3.value, other.value], ['first', 'second', 'old', 'old']);
});

test('a plus is a space, an encoded plus stays, AA field names and Czech text come back', () => {
    const name = 'aa[n1_4578616d706c65][headline________][]';
    const [headline, sum] = [text(name), text('sum')];
    FormSaverFill(form(headline, sum), `${encodeURIComponent(name)}=${encodeURIComponent('Příliš žluťoučký kůň & x=y').replace(/%20/g, '+')}&sum=1%2B1+%3D+2`);
    assert.equal(headline.value, 'Příliš žluťoučký kůň & x=y');
    assert.equal(sum.value, '1+1 = 2');
});

test('checkboxes and radios are switched on by value, never off', () => {
    const [g1, g2, g3, r1, r2] = [box('checkbox', 'g[]', '1'), box('checkbox', 'g[]', '2', true), box('checkbox', 'g[]', '3'), box('radio', 'r', 'x'), box('radio', 'r', 'y')];
    FormSaverFill(form(g1, g2, g3, r1, r2), 'g%5B%5D=1&g%5B%5D=3&r=y');
    assert.deepEqual([g1.checked, g2.checked, g3.checked, r1.checked, r2.checked], [true, true, true, false, true]);
    assert.equal(g1.value, '1');
});

test('a multiple select is cleared before its options are chosen, a single one keeps an unknown value out', () => {
    const [multi, single] = [select('m[]', ['1', '2', '3'], ['1'], true), select('s', ['', '1', '2'], ['1'])];
    FormSaverFill(form(multi, single), 'm%5B%5D=2&m%5B%5D=3&s=9');
    assert.deepEqual(chosen(multi), ['2', '3']);
    assert.deepEqual(chosen(single), ['1']);
});

test('disabled fields, files and fields the string does not name are left alone', () => {
    const [off, on, file, fieldset, untouched] = [text('a', 'old', { disabled: true }), text('a', 'old'), field('INPUT', 'file', 'f'), field('FIELDSET', 'fieldset', 'a', { value: 'old' }), text('z', 'old')];
    FormSaverFill(form(off, on, file, fieldset, untouched), 'a=new&f=x.txt&unknown=1');
    assert.deepEqual([off.value, on.value, file.value, fieldset.value, untouched.value], ['old', 'new', '', 'old', 'old']);
});

test('names of Object methods, an empty string and a piece without "=" do no harm', () => {
    const [ctor, a] = [text('constructor'), text('a', 'old')];
    FormSaverFill(form(ctor, a), 'constructor=C&toString=T');
    assert.equal(ctor.value, 'C');
    FormSaverFill(form(ctor, a), '');
    FormSaverFill(form(ctor, a), 'novalue&&a=x');
    assert.equal(a.value, 'x');
    FormSaverFill([], 'a=1');
});

test('fields of several forms are filled as one row', () => {
    const [first, second] = [text('a', 'old'), text('a', 'old')];
    FormSaverFill([...form(first), ...form(second)], 'a=1&a=2');
    assert.deepEqual([first.value, second.value], ['1', '2']);
});
