/**
 * Reads {if...} commands of a template as branches, for the branching view of <aa-code>.
 * No DOM here, so that tests/js can load it.
 *
 * Which commands branch, and how, says only the command catalog (AA\Stringexpand\Catalog, GET api/v1/expressions):
 * an entry is {params: [...], repeat?: [...], tail?: [...]} - the repeat group follows params, tail follows it.
 */

// The two parameter names every branching command shares; CatalogTest checks that the commands with else_text
// are exactly the conditions the engine expands lazily.
const ELSE = 'else_text';
const TEXT = 'text';

/**
 * @param {{params: string[], tail?: string[]}} cmd entry of the catalog
 * @returns {boolean} the command prints one of its branches
 */
export function isBranching(cmd) {
    return [...(cmd?.params ?? []), ...(cmd?.tail ?? [])].includes(ELSE);
}

/**
 * @param {{params: string[], repeat?: string[]}} cmd entry of a branching command
 * @returns {{head: string[], option: ?string[]}} head - the leading parameters; option - parameters of one option
 *          without its text, null when the command has a single option ({if1:cond:text:else})
 */
export function shapeOf(cmd) {
    const params = cmd.params ?? [];
    if (cmd.repeat) {
        return { head: [...params], option: cmd.repeat.filter((name) => name !== TEXT) };
    }
    const text = params.indexOf(TEXT);
    return { head: params.slice(0, (text < 0) ? params.length : text), option: null };
}
