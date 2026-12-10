import {t} from './i18n.js';
const config = JSON.parse(
  document.getElementById('checkout-config').textContent
);

export {config};

const MONEY = 'amount formatted';
const ADDRESS = `id title fullName firstName lastName organization addressLine1 addressLine2 addressLine3 locality administrativeArea postalCode countryCode`;

export const CART_FIELDS = `
  number email currency couponCode isCompleted totalQty requiresShipping requireShippingAddress requireBillingAddress storeName
  lineItems { id description sku qty options imageUrl price { ${MONEY} } salePrice { ${MONEY} } subtotal { ${MONEY} } total { ${MONEY} } }
  adjustments { type name description included amount { ${MONEY} } }
  itemSubtotal { ${MONEY} } totalDiscount { ${MONEY} } totalShippingCost { ${MONEY} } totalTax { ${MONEY} } totalTaxIncluded { ${MONEY} } total { ${MONEY} }
  outstandingBalance { ${MONEY} }
  canChangeQty canCheckout blockedReason partialPayments { percentage token amount { ${MONEY} } }
  shippingAddress { ${ADDRESS} } billingAddress { ${ADDRESS} } billingSameAsShipping
  shippingMethodHandle shippingMethods { handle name price { ${MONEY} } }
  gatewayId gateways { id handle name supportsPartialPayment moduleUrl addressTypes config }
`;

export class ExpiredError extends Error {}

/**
 * Sends a GraphQL operation to the checkout endpoint.
 */
export function gql(query, variables = {}) {
  return send(
    config.graphqlUrl,
    {Authorization: `Bearer ${config.token}`},
    query,
    variables
  );
}

/**
 * Sends a GraphQL operation to Commerce’s storefront endpoint as the signed-in customer, for Craft’s own
 * address book queries and mutations.
 */
export function storefront(query, variables = {}) {
  return send(
    config.storefrontUrl,
    {'X-CSRF-Token': config.csrf.token},
    query,
    variables
  );
}

async function send(url, headers, query, variables) {
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...headers,
    },
    body: JSON.stringify({query, variables}),
  });

  let json;
  try {
    json = await response.json();
  } catch {
    throw new Error(t('Something went wrong. Please try again.'));
  }

  if (json.errors?.length) {
    if (json.errors[0].extensions?.code === 'EXPIRED') {
      throw new ExpiredError(json.errors[0].message);
    }
    throw new Error(json.errors[0].message);
  }

  return json.data;
}

export {ADDRESS};
