import {config} from './api.js';
import {t} from './i18n.js';
import {
  state,
  startPayment,
  completePayment,
  updateEmail,
  updateAddresses,
  updateShippingMethod,
  updateGateway,
} from './store.js';

/**
 * Hosts gateways’ checkout modules (see `CheckoutGatewayInterface`). A module is an ES module whose default export has
 * `mount(element, context)` and, optionally, `mountExpress(element, context)`.
 */

const modules = new Map();

export function loadModule(url) {
  if (!modules.has(url)) {
    modules.set(
      url,
      import(/* @vite-ignore */ url).then((m) => m.default ?? m)
    );
  }
  return modules.get(url);
}

function css(name, fallback) {
  return (
    getComputedStyle(document.documentElement).getPropertyValue(name).trim() ||
    fallback
  );
}

/**
 * The checkout’s look, for gateways that style their own widgets, such as Stripe Elements.
 */
function theme() {
  const scheme = config.theme.colorScheme;
  return {
    ...config.theme,
    brandColor: css('--checkout-brand', '#4f46e5'),
    radius: css('--checkout-radius', '0.5rem'),
    fontFamily: getComputedStyle(document.body).fontFamily,
    dark:
      scheme === 'dark' ||
      (scheme === 'auto' &&
        window.matchMedia('(prefers-color-scheme: dark)').matches),
  };
}

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text != null) node.textContent = text;
  return node;
}

const TONES = {
  info: 'rounded-lg bg-zinc-50 px-4 py-4 text-sm text-zinc-600',
  warning: 'rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800',
};

/**
 * Builds pieces of a payment form in the checkout’s style, so gateways don’t need their own CSS.
 */
export const ui = {
  /** A text input. Its value is read back with `ui.values()`. */
  field({
    name,
    label,
    value = '',
    type = 'text',
    autocomplete,
    inputmode,
    span = 1,
  }) {
    const input = el('input', `field${span === 2 ? ' col-span-2' : ''}`);
    Object.assign(input, {name, type, value, placeholder: label});
    input.setAttribute('aria-label', label);
    if (autocomplete) input.autocomplete = autocomplete;
    if (inputmode) input.inputMode = inputmode;
    return input;
  },
  /** A two-column grid of fields. */
  grid(children) {
    const grid = el('div', 'grid grid-cols-2 gap-3');
    grid.append(...children);
    return grid;
  },
  /** A short note, such as a test-mode warning. `tone` is `info` or `warning`. */
  note(text, tone = 'info') {
    return el('p', TONES[tone] ?? TONES.info, text);
  },
  /** An error message. */
  alert(text) {
    const node = el(
      'p',
      'rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700',
      text
    );
    node.setAttribute('role', 'alert');
    return node;
  },
  /** A placeholder shown while a gateway’s widget loads. Remove it when the widget is ready. */
  skeleton() {
    const node = el('div', 'h-24 animate-pulse rounded-lg bg-zinc-100');
    node.setAttribute('aria-hidden', 'true');
    return node;
  },
  /** The values of the named inputs within an element. */
  values(root) {
    return Object.fromEntries(
      [...root.querySelectorAll('input[name], select[name]')].map((i) => [
        i.name,
        i.value,
      ])
    );
  },
};

function base(gateway, amount) {
  return {
    gateway: {id: gateway.id, handle: gateway.handle, name: gateway.name},
    config: JSON.parse(gateway.config || '{}'),
    cart: state.cart,
    amount,
    theme: theme(),
    ui,
    t,
    completePayment,
  };
}

/**
 * The context a gateway’s `mount()` gets.
 *
 * @param {object} gateway
 * @param {{amount: object, paymentAmount: ?string}} payment The amount to pay, and a partial payment’s token
 */
export function paymentContext(gateway, {amount, paymentAmount}) {
  return {
    ...base(gateway, amount),
    startPayment: (fields = {}) => startPayment({fields, paymentAmount}),
  };
}

/**
 * The context a gateway’s `mountAddress()` gets (see `CheckoutAddressGatewayInterface`).
 *
 * @param {object} gateway
 * @param {{type: string, address: ?object, onChange: function}} options
 */
export function addressContext(gateway, {type, address, onChange}) {
  return {
    gateway: {id: gateway.id, handle: gateway.handle, name: gateway.name},
    config: JSON.parse(gateway.config || '{}'),
    type,
    address,
    countries: state.countries.map((c) => c.code),
    onChange,
    theme: theme(),
    ui,
    t,
  };
}

// Resolves to the cart after a change, with its errors
const cartResult = async (ok) => ({
  cart: state.cart,
  errors: ok ? [] : Object.values(state.errors).flat(),
});

/**
 * The context a gateway’s `mountExpress()` gets. Express payments happen in the gateway’s own sheet, so the module
 * fills in the cart’s details itself before paying.
 */
export function expressContext(gateway) {
  return {
    ...base(gateway, state.cart.outstandingBalance),
    cartApi: {
      setEmail: async (email) => cartResult(await updateEmail(email)),
      setAddresses: async (vars) => cartResult(await updateAddresses(vars)),
      setShippingMethod: async (handle) =>
        cartResult(await updateShippingMethod(handle)),
    },
    startPayment: async (fields = {}) => {
      if (state.cart.gatewayId !== gateway.id) {
        if (!(await updateGateway(gateway.id))) {
          return {
            status: 'FAILED',
            message: Object.values(state.errors).flat()[0],
          };
        }
      }
      return startPayment({fields});
    },
  };
}
