import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const view = readFileSync(new URL('../public_html/app/views/settings.php', import.meta.url), 'utf8');
const invitationCodes = readFileSync(new URL('../public_html/app/core/InvitationCodes.php', import.meta.url), 'utf8');

function fixture() {
    const script = view.match(/\/\/ ---- Invitation email chips ----([\s\S]+?)\/\/ ---- Copy invite code ----/)?.[1];
    assert.ok(script, 'The invitation settings need a live recipient chip renderer');
    const listeners = new Map();
    const input = {
        value: '',
        setAttribute(name, value) { this[name] = value; },
        setCustomValidity(message) { this.validationMessage = message; },
        addEventListener(name, callback) { listeners.set(name, callback); },
    };
    const list = { replaceChildren(...chips) { this.chips = chips; } };
    const form = {
        dataset: {
            emailPattern: invitationCodes.match(/EMAIL_PATTERN = <<<'PATTERN'\r?\n([^\r\n]+)/)?.[1],
            emailMaxLength: '254',
            emailMaxRecipients: '5',
            emailInvalid: 'Check the addresses',
            emailTooMany: 'Up to five addresses',
            emailValidChip: 'Valid email {email}',
            emailInvalidChip: 'Invalid email {email}',
        },
        querySelector: selector => selector === '[name="invite_emails"]' ? input : list,
        addEventListener() {},
    };
    const document = {
        querySelector: () => form,
        createElement: tagName => ({ tagName, dataset: {}, setAttribute(name, value) { this[name] = value; } }),
    };
    runInNewContext(script, { document });
    return {
        input, list,
        type(value) {
            input.value = value;
            listeners.get('input')();
        },
    };
}

test('invite addresses render as valid and invalid chips while typing or pasting', () => {
    const { type, list, input } = fixture();
    type('alpha@example.test, missing-domain, beta@example.test, ALPHA@example.test');
    assert.deepEqual(list.chips.map(chip => [chip.tagName, chip.textContent, chip.dataset.inviteChip]), [
        ['li', 'alpha@example.test', 'valid'],
        ['li', 'missing-domain', 'invalid'],
        ['li', 'beta@example.test', 'valid'],
    ]);
    assert.equal(input.validationMessage, 'Check the addresses');
    assert.equal(list.chips[1]['aria-label'], 'Invalid email missing-domain');

    type('alpha@example.test, beta@example.test, ');
    assert.equal(input.validationMessage, '');
    assert.equal(list.chips.length, 2);

    type('alpha@example.test, <invalid>');
    assert.equal(list.chips[1].textContent, '<invalid>', 'Chip text must remain plain text');

    type('alpha@example.123');
    assert.equal(list.chips[0].dataset.inviteChip, 'invalid', 'Registration requires a valid domain suffix');
});

test('the invitation form reports when a pasted list exceeds the sending budget', () => {
    const { type, input } = fixture();
    type('a@example.test, b@example.test, c@example.test, d@example.test, e@example.test, f@example.test');
    assert.equal(input.validationMessage, 'Up to five addresses');
});
