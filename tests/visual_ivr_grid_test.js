const fs = require('fs');
const vm = require('vm');

const source = fs.readFileSync(require('path').join(__dirname, '..', 'assets', 'js', 'visual-ivr.js'), 'utf8');
const context = {
    console,
    document: { getElementById: () => null },
    navigator: {},
    confirm: () => true,
    prompt: () => null,
    Astera: {}
};
vm.createContext(context);
vm.runInContext(`${source}\nglobalThis.__visualIvr = AsteraVisualIvr;`, context);

const parse = (text) => JSON.parse(JSON.stringify(context.__visualIvr.parseClipboardGrid(text)));
const assert = (condition, message) => {
    if (!condition) throw new Error(message);
};

assert(
    JSON.stringify(parse('CustomerNo\tchannel\tnumber\t1001\tMüşteri no\nHasAccount\t_\tboolean\ttrue\tSonuç'))
        === JSON.stringify([
            ['CustomerNo', 'channel', 'number', '1001', 'Müşteri no'],
            ['HasAccount', '_', 'boolean', 'true', 'Sonuç']
        ]),
    'Tab/newline grid parsing failed'
);
assert(
    JSON.stringify(parse('"Customer\tNo"\t"line 1\nline 2"\n')) ===
        JSON.stringify([['Customer\tNo', 'line 1\nline 2']]),
    'Quoted clipboard cell parsing failed'
);
assert(parse('').length === 0, 'Empty clipboard should produce no rows');

console.log('Visual IVR grid tests: OK');
