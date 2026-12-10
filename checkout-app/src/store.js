import {reactive, computed} from 'vue';
import {
  gql,
  storefront,
  config,
  CART_FIELDS,
  ADDRESS,
  ExpiredError,
} from './api.js';

export const state = reactive({
  loading: true,
  busy: 0,
  cart: null,
  countries: [],
  savedAddresses: [],
  errors: {},
  banner: null,
  expired: false,
});

export const isGuest = config.isGuest;

export const countryByCode = computed(() =>
  Object.fromEntries(state.countries.map((c) => [c.code, c]))
);

function setErrors(list) {
  const errors = {};
  for (const e of list || []) {
    (errors[e.field || '_'] ||= []).push(e.message);
  }
  state.errors = errors;
  return !list?.length;
}

async function wrap(fn) {
  state.busy++;
  state.banner = null;
  try {
    return await fn();
  } catch (e) {
    if (e instanceof ExpiredError) {
      state.expired = true;
    } else {
      state.banner = e.message;
    }
    return null;
  } finally {
    state.busy--;
  }
}

export async function load() {
  await wrap(async () => {
    const [data, addresses] = await Promise.all([
      gql(
        `{ cart { ${CART_FIELDS} } countries { code name usedFields requiredFields administrativeAreas { code name } } }`
      ),
      fetchAddresses(),
    ]);
    state.cart = data.cart;
    state.countries = data.countries;
    state.savedAddresses = addresses;
  });
  state.loading = false;
}

// The signed-in customer’s address book, from Craft’s own GraphQL API
async function fetchAddresses() {
  if (isGuest) return [];
  const data = await storefront(`{ currentUser { addresses { ${ADDRESS} } } }`);
  // Craft’s address IDs are GraphQL `ID`s, which come back as strings
  return (data.currentUser?.addresses ?? []).map((a) => ({
    ...a,
    id: Number(a.id),
  }));
}

/**
 * Runs a cart mutation. Resolves to `true` if it succeeded.
 */
async function mutate(name, args, argDefs, vars) {
  const result = await wrap(async () => {
    const data = await gql(
      `mutation${
        argDefs ? `(${argDefs})` : ''
      } { ${name}(${args}) { cart { ${CART_FIELDS} } errors { field message } } }`,
      vars
    );
    return data[name];
  });
  if (!result) return false;
  state.cart = result.cart;
  return setErrors(result.errors);
}

const TYPES = {
  id: 'Int!',
  qty: 'Int!',
  email: 'String!',
  code: 'String',
  handle: 'String!',
  shippingAddress: 'CheckoutAddressInput',
  billingAddress: 'CheckoutAddressInput',
  shippingAddressId: 'Int',
  billingAddressId: 'Int',
  billingSameAsShipping: 'Boolean',
  estimatedShippingAddress: 'CheckoutAddressInput',
};

// Only declares the variables that are actually passed, as GraphQL rejects unused ones
function run(name, vars) {
  const keys = Object.keys(vars);
  const defs = keys.map((k) => `$${k}: ${TYPES[k]}`).join(', ');
  const args = keys.map((k) => `${k}: $${k}`).join(', ');
  return mutate(name, args, defs, vars);
}

export const updateQty = (id, qty) => run('updateLineItem', {id, qty});
export const removeItem = (id) => run('removeLineItem', {id});
export const updateEmail = (email) => run('updateEmail', {email});
export const updateCoupon = (code) => run('updateCoupon', {code});
export const updateShippingMethod = (handle) =>
  run('updateShippingMethod', {handle});
export const updateGateway = (id) => run('updateGateway', {id});
export const updateAddresses = (vars) => run('updateAddresses', vars);

/**
 * Saves an address to the signed-in customer’s address book. Resolves to `true` if it succeeded.
 */
export async function saveAddress(address, id = null) {
  // Address-book entries need a label, which customers aren’t asked for at checkout
  const title =
    address.title?.trim() ||
    address.addressLine1 ||
    address.locality ||
    address.countryCode;
  const result = await wrap(async () => {
    const vars = {...address, title, id};
    // Only declares the variables that are actually passed, as GraphQL rejects unused ones
    const keys = Object.keys(vars).filter((k) =>
      k === 'id' ? id !== null : typeof vars[k] === 'string'
    );
    const defs = keys
      .map((k) => `$${k}: ${k === 'id' ? 'ID' : 'String'}`)
      .join(', ');
    const args = keys.map((k) => `${k}: $${k}`).join(', ');
    try {
      await storefront(
        `mutation(${defs}) { save_Address(${args}) { id } }`,
        vars
      );
    } catch (e) {
      // Craft joins an address’s validation errors with line breaks
      return {
        errors: e.message
          .split('\n')
          .map((message) => ({field: null, message})),
      };
    }
    return {errors: []};
  });
  if (!result) return false;
  if (!result.errors.length) {
    state.savedAddresses = (await wrap(fetchAddresses)) ?? state.savedAddresses;
  }
  return setErrors(result.errors);
}

/**
 * Deletes an address from the signed-in customer’s address book.
 */
export async function deleteAddress(id) {
  const deleted = await wrap(() =>
    storefront('mutation($id: Int!) { deleteAddress(id: $id) }', {id})
  );
  if (deleted) {
    state.savedAddresses = (await wrap(fetchAddresses)) ?? state.savedAddresses;
  }
}

export {config};

const PAYMENT = `status message redirect redirectData action transactionHash cart { ${CART_FIELDS} }`;

/**
 * Pays for the cart with its gateway. Resolves to the payment payload; failures resolve with a `FAILED` status.
 */
export async function startPayment({fields = {}, paymentAmount = null} = {}) {
  return payment(
    'startPayment',
    `mutation($fields: String, $paymentAmount: String, $returnUrl: String) { startPayment(fields: $fields, paymentAmount: $paymentAmount, returnUrl: $returnUrl) { ${PAYMENT} } }`,
    {
      fields: JSON.stringify(fields),
      paymentAmount,
      returnUrl: config.returnUrlHash,
    }
  );
}

/**
 * Finishes a payment once the gateway’s module has handled its action.
 */
export async function completePayment(transactionHash) {
  return payment(
    'completePayment',
    `mutation($hash: String!) { completePayment(transactionHash: $hash) { ${PAYMENT} } }`,
    {hash: transactionHash}
  );
}

async function payment(name, query, vars) {
  try {
    const result = (await gql(query, vars))[name];
    state.cart = result.cart;
    return result;
  } catch (e) {
    if (e instanceof ExpiredError) state.expired = true;
    return {status: 'FAILED', message: e.message};
  }
}
