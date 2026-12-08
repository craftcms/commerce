import {config} from './api.js';

/**
 * Sends the customer on once a payment has finished with them: to the gateway’s redirect (POSTing any data it needs),
 * or to the order’s return URL.
 *
 * @param {{redirect: ?string, redirectData: ?string}} result A `startPayment` or `completePayment` payload
 */
export function followRedirect(result) {
  const data = result.redirectData ? JSON.parse(result.redirectData) : {};

  if (result.redirect && Object.keys(data).length) {
    const form = Object.assign(document.createElement('form'), {
      method: 'POST',
      action: result.redirect,
    });
    for (const [name, value] of Object.entries(data)) {
      form.appendChild(
        Object.assign(document.createElement('input'), {
          type: 'hidden',
          name,
          value,
        })
      );
    }
    document.body.appendChild(form);
    form.submit();
    return;
  }

  window.location.href = result.redirect || config.returnUrl || config.homeUrl;
}
