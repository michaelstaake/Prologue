import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { compileTranslations, syncTranslations } from './translations.mjs';

const header = 'msgid ""\nmsgstr ""\n"Content-Type: text/plain; charset=UTF-8\\n"\n\n';

function entry(key, source, translation = '', flag = '') {
    const comment = flag ? `#, ${flag}\n` : '';
    return `${comment}msgctxt "${key}"\nmsgid ${JSON.stringify(source)}\nmsgstr ${JSON.stringify(translation)}\n\n`;
}

function fixture(t, template, translations) {
    const source = mkdtempSync(join(tmpdir(), 'causette-gettext-test-'));
    t.after(() => rmSync(source, { recursive: true, force: true }));
    writeFileSync(join(source, 'languages.json'), JSON.stringify({ en: 'English', fr: 'Français' }));
    writeFileSync(join(source, 'causette.pot'), header + template);
    writeFileSync(join(source, 'fr.po'), header + translations);
    return source;
}

test('one file per language builds all runtime groups with English fallbacks', t => {
    const source = fixture(t,
        entry('ui.welcome', 'Welcome, {name}') + entry('ui.blank', 'Blank') + entry('ui.stale', 'New wording')
        + entry('ui.review', 'Review') + entry('mail.subject', 'Subject'),
        entry('ui.welcome', 'Welcome, {name}', '{name}, bienvenue !') + entry('ui.blank', 'Blank')
        + entry('ui.stale', 'Old wording', 'Ancienne phrase') + entry('ui.review', 'Review', 'À vérifier', 'fuzzy'));
    writeFileSync(join(source, 'languages.json'), JSON.stringify({ en: 'English', fr: 'Français', es: 'Español' }));
    writeFileSync(join(source, 'es.po'), header + entry('mail.subject', 'Subject', 'Asunto'));
    const compiled = compileTranslations(source);
    assert.match(compiled.get('languages.php'), /'fr' => 'Français'/);
    assert.match(compiled.get('languages.php'), /'es' => 'Español'/);
    assert.match(compiled.get('en/ui.php'), /'welcome' => 'Welcome, \{name\}'/);
    assert.match(compiled.get('fr/ui.php'), /'welcome' => '\{name\}, bienvenue !'/);
    assert.match(compiled.get('fr/ui.php'), /'blank' => 'Blank'/);
    assert.match(compiled.get('fr/ui.php'), /'stale' => 'New wording'/);
    assert.match(compiled.get('fr/ui.php'), /'review' => 'Review'/);
    assert.match(compiled.get('fr/mail.php'), /'subject' => 'Subject'/);
    assert.match(compiled.get('es/mail.php'), /'subject' => 'Asunto'/);
    assert.match(compiled.get('es/ui.php'), /'welcome' => 'Welcome, \{name\}'/);
});

test('catalog validation rejects modified placeholders, invalid paths and duplicate contexts', t => {
    const source = fixture(t, entry('ui.welcome', 'Welcome, {name}'), entry('ui.welcome', 'Welcome, {name}', 'Bienvenue'));
    assert.throws(() => compileTranslations(source), /fr\.po.*changed placeholders for ui\.welcome/);
    writeFileSync(join(source, 'causette.pot'), header + entry('../ui.welcome', 'Welcome'));
    assert.throws(() => compileTranslations(source), /invalid message context/);
    writeFileSync(join(source, 'causette.pot'), header + entry('ui.welcome', 'Welcome') + entry('ui.welcome', 'Hello'));
    assert.throws(() => compileTranslations(source), /one nonempty English msgid/);
});

test('a standard multiline edit deterministically regenerates the runtime catalog', t => {
    const source = fixture(t, entry('mail.body', 'Original'), entry('mail.body', 'Original', 'Réponse'));
    const runtime = join(source, 'runtime');
    assert.throws(() => syncTranslations(source, runtime, false), /Outdated generated translations/);
    syncTranslations(source, runtime, true);
    syncTranslations(source, runtime, false);

    const updated = header + 'msgctxt "mail.body"\nmsgid "Original"\nmsgstr ""\n'
        + '"L\'adresse $nom\\n"\n"est C:\\\\Test."\n';
    writeFileSync(join(source, 'fr.po'), updated);
    assert.throws(() => syncTranslations(source, runtime, false), /fr\/mail\.php/);
    syncTranslations(source, runtime, true);
    syncTranslations(source, runtime, false);
    const body = readFileSync(join(runtime, 'fr/mail.php'), 'utf8');
    assert.ok(body.includes("'body' => 'L\\'adresse $nom' . \"\\n\" . 'est C:\\\\Test.'"));
});
