'use strict';

// From public/js/intake.js at 3e81996. The adapter models type=url and
// evaluates the relevant handlers without a DOM or an outbox.
const validationInput = {
  set value(value) { this.validity = { valid: nativeUrl(value) }; },
};

function nativeUrl(value) {
  try {
    new URL(value);
    return true;
  } catch (_) {
    return false;
  }
}

function batchUrl(value) {
  const trimmed = value.trim();
  // A pasted bare domain is shorthand for HTTPS. Preserve the submitted
  // path, query and encoding, since the API compares exact URL strings.
  const url = /^[a-z][a-z0-9+.-]*:\/\//i.test(trimmed) ? trimmed : 'https://' + trimmed.replace(/^\/\//, '');
  validationInput.value = url;
  const authority = /^https?:\/\/([^/?#]+)/i.exec(url)?.[1];
  const host = authority?.split('@').pop().match(/^([^:\\%]+)(?::[0-9]+)?$/)?.[1]?.replace(/^\.+|\.+$/g, '');
  if (!host || !validationInput.validity.valid || Array.from(url).length > 4096) return '';
  try {
    const ascii = /[^\x00-\x7f]/.test(host) ? new URL('http://' + host).hostname : host;
    return /^(?=.{1,255}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(ascii) ? url : '';
  } catch (_) {
    return '';
  }
}

function isPastedHttpUrl(value) {
  if (!/^https?:\/\//i.test(value) || /[\s\\\u0000-\u001f\u007f]/u.test(value) || !batchUrl(value)) return false;
  try {
    new URL(value);
    return true;
  } catch (_) {
    return false;
  }
}

function backgroundPaste(value) {
  value = value.trim();
  if (!value || /\s/u.test(value)) return;
  // Recognize candidates only. Keep URL, query and payload verbatim; the
  // server remains responsible for URL validation and normalization.
  const explicitScheme = /^https?:\/\//i.test(value);
  const candidate = explicitScheme ? value.replace(/^https?:\/\//i, '') : value;
  const host = candidate.split(/[/?#]/, 1)[0];
  const label = '[\\p{L}\\p{N}](?:[\\p{L}\\p{N}-]*[\\p{L}\\p{N}])?';
  const hostname = explicitScheme ? `(?:${label}(?:\\.${label})*|\\[[0-9a-f:]+\\])` : `${label}(?:\\.${label})+`;
  if (!new RegExp(`^${hostname}(?::[0-9]+)?$`, 'iu').test(host)) return;
  return value;
}

function liveIntakeText(text, source) {
  const values = text.split(/\r\n?|\n/).map((value) => value.trim()).filter(Boolean);
  const singleTarget = Number(Boolean(text.trim()));
  switch (source) {
    case 'field-paste':
      return { submit: values.every(isPastedHttpUrl) ? values : [], targets: values.length };
    case 'field-paste-review':
    case 'clipboard-fallback':
    case 'clipboard-button':
    case 'drop':
      // Where no Live POST exists, use Live field paste for review boundaries.
      return { submit: [], targets: values.length };
    case 'background-paste': {
      const url = backgroundPaste(text);
      return { submit: url ? [url] : [], targets: singleTarget };
    }
    case 'batch-release': {
      const url = batchUrl(text);
      return { submit: url ? [url] : [], targets: singleTarget };
    }
    case 'retry':
      // Live directly requeues failed outbox entries through its menu.
      return { submit: text ? [text] : [], targets: singleTarget };
    case 'restored-retry':
    case 'configure':
      return { submit: [], targets: singleTarget };
    case 'form': {
      // Native URL fields strip newlines and surrounding ASCII whitespace.
      const value = text.replace(/[\r\n]/g, '').replace(/^[ \t\f]+|[ \t\f]+$/g, '');
      return { submit: nativeUrl(value) ? [value.trim()] : [], targets: singleTarget };
    }
    default:
      throw new Error('Unknown source: ' + source);
  }
}

module.exports = { liveIntakeText };
