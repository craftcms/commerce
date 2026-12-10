import {config} from './api.js';

/**
 * Translates a message into the site’s language, using the translations the checkout page was rendered with, and
 * replaces `{name}` placeholders with `params`.
 *
 * @param {string} message The English message, as listed in `craft\commerce\services\Checkout::MESSAGES`
 * @param {Object<string, string|number>} params
 */
export function t(message, params = {}) {
  const translated = config.messages?.[message] ?? message;
  return translated.replace(/\{(\w+)\}/g, (match, name) =>
    name in params ? String(params[name]) : match
  );
}
