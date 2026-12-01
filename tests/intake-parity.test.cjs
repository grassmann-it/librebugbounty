'use strict';

const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { createIntakeClassifier } = require('../public/js/intake.js');
const { liveIntakeText } = require('./fixtures/intake-live-3e81996.cjs');

const validation = readFileSync(join(__dirname, '../src/Service/ValidationService.php'), 'utf8');
const classifyIntakeText = createIntakeClassifier({
  maxUrlLength: Number(validation.match(/const MAX_URL_LENGTH = (\d+);/)[1]),
  hostnamePattern: new RegExp(validation.match(/const HOSTNAME_PATTERN = '([^']+)';/)[1], 'i'),
  allowIdn: true,
});

const url = 'https://example.test/path';
const other = 'http://other.example.test/path';
const nbspQuery = 'https://list.example.test/?q=one\u00a0two.example.test/review';
const commaQuery = 'https://compare.example.test/?sources=https://one.example.test/r5,https://two.example.test/r5';
const invalidAuthorities = [
  'http://internal:3000\\@allowed.example',
  'https://allowed.example:0/path',
  'https://allowed.example:80foo/path',
  'https://allowed.example:/path',
  'https://user@allowed.example/path',
  'https://allowed.example/\ta',
  'https://allowed .example/path',
  'https://.allowed.example/path',
  'https://0x7f.0.0.0x01/path',
  'https://faß.example/path',
];
const inputs = [
  '', ' ', '\t\r\n', '\u00a0', 'ordinary clipboard text', 'invalid URL',
  url, other, 'HtTpS://EXAMPLE.TEST/Exact?case=%2f#Exact', 'HTTPS://example.test',
  'https://example.test:65535/path', 'https://example.test:0/path', 'https://example.test:00080/path',
  'https://example.test:65536/path', 'https://example.test:99999/path', 'https://example.test:000080/path',
  'https://example.test:-1/path', 'https://example.test:+80/path', 'https://example.test:/path',
  'https://example.test:80x/path', 'https://example.test:80:80/path',
  'kontakt@example.test', 'user@host', 'user:password@example.test', 'reviewer@example.test/r5',
  'https://reviewer@example.test/previously-failed', 'https://user:pass@example.test/a',
  'https://@example.test/a', 'https://user%40company.test@example.test/a',
  '//user:pass@example.test/a', 'https://example.test/@team',
  'example.test/@team', 'https://example.test/?mail=user@example.test', 'https://example.test/#@team',
  'https://exa%6dple.test/path', 'https://example_test.test/path', 'https://-example.test/path',
  'https://example.test./path', 'https://.example.test/path', 'example.test.', 'https://☃.example.test/path',
  'https://bücher.example.test/path', 'https://Ｂ.example.test/path', 'https://exam\u200bple.test/path',
  'https://example。test/path', 'https://xn--bcher-kva.example.test/path', 'https://example.test/café/雪',
  '192.0.2.42/path', 'https://192.0.2.42/path', 'https://192.0.2.999/path', 'https://192.0.42/path',
  'https://0177.0.0.1/path', 'https://0x7f.0.0.1/path', 'http://2130706433/path',
  'https://192.0.2.42./path', 'https://255.255.255.255/path', 'https://256.0.0.1/path',
  'https://localhost/path', 'http://[::1]:443/path', 'http://[::1]:99999/path',
  'example.test/path', '//example.test/path', '/example.test/path', './example.test/path',
  'https:example.test/path', 'https:///example.test/path', 'www.example.test:65535/path',
  'Protokoll.xlsx', 'notes.txt', 'README.md', '.gitignore', 'dir/Protokoll.xlsx',
  'ftp://example.test/path', 'mailto:user@example.test', 'file:///tmp/document.txt',
  'https://example.test\\host', 'https://example.test/?literal=<tag>&raw=%2f', commaQuery,
  'https://example.test/item,https://other.test/item', 'https://example.test/a, http://other.test/b',
  nbspQuery, 'https://example.test/?q=one\u202ftwo.example.test/review',
  'https://example.test/?q=one\u2003two.example.test/review', 'https://example.test/?q=one\u0085two.example.test/review',
  'https://example.test/?q=one\ufefftwo.example.test/review', 'https://example.test/?q=one\u2028two.example.test/review',
  'https://example.test/?q=one\ttwo.example.test/review', 'https://example.test/?q=one two.example.test/review',
  'https://example.test/a\u0000b', 'https://example.test/a\u007fb', 'https://example.test/a\u000bb',
  ...invalidAuthorities,
  'https://' + 'a'.repeat(64) + '.example.test/', 'https://example.test/' + 'a'.repeat(4096),
  `  ${url}  `, `\t${url}\t`, `\u00a0${url}\u00a0`, `\ufeff${url}`, `\n${url}\r\n`,
  `${url}\n${other}`, `${url}\r\n${other}\rhttps://third.example.test/`,
  ` \t${url}\t \r\n \t${other}\t `, `${url}\n\u00a0\n${other}`,
  `${url}\nexample.test/bare`, `//example.test/relative\n${url}`, `${url}\ninvalid URL\n${other}`,
  `${url}\nhttps://user@example.test/path`, `${url}\nhttps://192.0.2.999/path`,
  `${url}\nhttps://example.test:99999/path`, `${url}\n${url}`,
  `${url} ${other}`, `${url}\t${other}`, `${url}\u00a0${other}`, `${url}\u2029${other}`,
  `${nbspQuery}\r\n${other}`, `${url}\n\u00a0${other}\u00a0`,
];

const urls = (items) => items.map((item) => item.url);
const sources = [
  ['Add click and Enter', 'form'],
  ['Ctrl+V in the URL field', 'field-paste'],
  ['Ctrl+V in the URL field with auto-submit off or a draft present', 'field-paste-review'],
  ['background Ctrl+V', 'background-paste'],
  ['Add click with an empty field', 'clipboard-fallback'],
  ['clipboard button', 'clipboard-button', 'field-paste'],
  ['drop', 'drop'],
  ['checklist approval per row', 'batch-release'],
  ['↻ and Resend on a failed outbox entry', 'retry'],
  ['↻ and Resend on a restored history entry', 'restored-retry'],
  ['Send with different config', 'configure'],
];

for (const [path, source, liveSource = source] of sources) {
  test(`${path} stays within Live for ${inputs.length} inputs`, () => {
    for (const input of inputs) {
      const { submit, review, reject } = classifyIntakeText(input, source);
      const live = liveIntakeText(input, liveSource);
      const remaining = [...live.submit];
      for (const submitted of submit) {
        // Encoding literal spaces after the host is the one rewrite that may submit directly.
        if (submitted.url !== submitted.value && submitted.url === submitted.value.replace(/ /g, '%20')) continue;
        assert.equal(submitted.url, submitted.value);
        const index = remaining.indexOf(submitted.url);
        assert.ok(index >= 0, `${JSON.stringify(input)} submitted ${JSON.stringify(submitted.url)} outside Live ${JSON.stringify(live.submit)}`);
        remaining.splice(index, 1);
      }
      assert.ok(submit.length + review.length + reject.length <= live.targets,
        `${JSON.stringify(input)} exceeded Live's ${live.targets} target(s)`);
    }
  });
}

test('keeps exact URLs and downgrades whole pastes that need review', () => {
  assert.deepEqual(urls(classifyIntakeText(commaQuery, 'background-paste').submit), [commaQuery]);
  assert.deepEqual(urls(classifyIntakeText(`${url}\r\n${other}`, 'field-paste').submit), [url, other]);
  assert.deepEqual(urls(classifyIntakeText(url, 'retry').submit), [url]);
  for (const source of ['field-paste', 'background-paste', 'clipboard-fallback', 'clipboard-button', 'drop']) {
    const pasted = classifyIntakeText(nbspQuery, source);
    assert.deepEqual(urls(pasted.review), [nbspQuery]);
    assert.deepEqual(pasted.submit, []);
  }
  assert.deepEqual(urls(classifyIntakeText(nbspQuery, 'batch-release').submit), [nbspQuery]);
  const mixed = classifyIntakeText(`example.test/example\n${url}`, 'field-paste');
  assert.deepEqual(urls(mixed.review), ['https://example.test/example', url]);
  assert.deepEqual(mixed.submit, []);
  for (const value of ['Protokoll.xlsx', '//example.test/path', 'https://example.test./path', 'https://☃.example.test/path']) {
    assert.equal(classifyIntakeText(value, 'background-paste').review.length, 1, value);
  }
  for (const value of ['https://reviewer@example.test/previously-failed', 'https://192.0.42/path', 'https://example.test:99999/path']) {
    for (const source of ['retry', 'form', 'batch-release', 'background-paste', 'field-paste']) {
      assert.equal(classifyIntakeText(value, source).reject.length, 1, `${source}: ${value}`);
    }
  }
});

test('rejects ambiguous URLs on entry, approval and retry', () => {
  for (const value of invalidAuthorities) {
    for (const source of ['form', 'field-paste', 'background-paste', 'batch-release', 'retry']) {
      const classified = classifyIntakeText(value, source);
      assert.deepEqual(classified.submit, [], source + ': ' + value);
      assert.deepEqual(classified.review, [], source + ': ' + value);
      assert.equal(classified.reject.length, 1, source + ': ' + value);
    }
  }
  const relative = classifyIntakeText('//allowed.example/path', 'form');
  assert.deepEqual(relative.submit, []);
  assert.deepEqual(urls(relative.review), ['https://allowed.example/path']);
});

test('encodes literal spaces of a decoded payload and submits the encoded URL', () => {
  const decoded = "https://shop.example.test/cgi-bin/v?view='-->'\"></title><img src=0 onerror=alert`OPENBUGBOUNTY`>";
  const encoded = "https://shop.example.test/cgi-bin/v?view='-->'\"></title><img%20src=0%20onerror=alert`OPENBUGBOUNTY`>";
  for (const source of ['form', 'field-paste', 'background-paste', 'clipboard-button', 'retry']) {
    assert.deepEqual(urls(classifyIntakeText(decoded, source).submit), [encoded], source);
  }
  for (const source of ['field-paste-review', 'batch-release']) {
    assert.deepEqual(urls(classifyIntakeText(decoded, source).review), [encoded], source);
  }
  assert.deepEqual(urls(classifyIntakeText(encoded, 'batch-release').submit), [encoded]);
  assert.equal(classifyIntakeText('example.test/a b', 'form').reject.length, 1);
  const sameLine = 'https://example.test/list-a, https://example.test/list-b';
  assert.deepEqual(urls(classifyIntakeText(sameLine, 'clipboard-button').review), [sameLine]);
  assert.equal(classifyIntakeText(sameLine, 'form').reject.length, 1);
  for (const value of ['https://a.test/x, //b.test/y', 'https://a.test/x b.test/y', 'https://a.test/x b.test./y', 'https://a.test/x B.TEST.', 'https://a.test/x b\u3002test/y', 'https://a.test/x (https://b.test/y)', 'https://a.test/x <b.test/y>', 'https://a.test/x (b.test)', 'https://a.test/x, b.test,c.test', 'https://a.test/x a;b.test', 'https://a.test/x "b.test",', 'https://a.test/x b.test', 'https://a.test/x ftp://b.test/']) {
    assert.equal(classifyIntakeText(value, 'form').reject.length, 1, value);
  }
  const payload = 'https://a.test/?q=<svg onload=alert(document.domain)>';
  assert.deepEqual(urls(classifyIntakeText(payload, 'form').submit), [payload.replace(' ', '%20')]);
});
