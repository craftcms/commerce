# GraphQL storefront example templates

These templates do what the Twig example templates in `example-templates/` do for browsing products and managing the cart. The difference is that every change to the cart goes through Commerce's storefront GraphQL API, not the `commerce/cart/*` controller actions.

- **Products** are listed with Twig (`craft.products()`), with search and pagination. Their "Add to cart" forms send a `cartLinesAdd` mutation.
- **The cart page** loads the cart with the `currentCart` query. It renders the cart in the browser and re-renders it from every mutation's result. It covers:
  - quantities, notes, gift wrapping and removing lines (`cartLinesUpdate`, `cartLinesRemove`)
  - line and order adjustments, and the totals
  - a guest's email address (`cartEmailUpdate`)
  - a shipping estimate from a country and postal code (`cartAddressesUpdate` with `estimatedShippingAddress`)
  - the shipping method (`cartShippingMethodUpdate`), and a payment method to preselect on the hosted checkout (`cartGatewayUpdate`)
  - the coupon code (`cartCouponCodeUpdate`)
  - the cart notices, and dismissing them (`cartNoticesClear`)
- **Checkout** goes to Commerce's hosted checkout, which collects the addresses and payment. Unlike the Twig example templates, there are no checkout or payment templates.

## How the requests work

The templates post to `actions/commerce/storefront/graphql`, the session endpoint for the cart API. It works like the cart controller:

- It uses the session's cart, so these templates share a cart with the Twig example templates.
- It acts as the signed-in user, if there is one.
- It needs a CSRF token, which `_private/storefront-js.twig` sends in an `X-CSRF-Token` header.

The endpoint works whether or not the site has enabled GraphQL or set up any schemas.

Headless front ends use the same queries and mutations through Craft's `/api` endpoint instead. To do that, enable the **Carts** scopes on the public schema, and pass the cart `number` to each mutation.

`_private/storefront-js.twig` holds the whole GraphQL client: one function per mutation, each written out as a plain GraphQL document.

## Using them

Copy the `shop` folder into your site's `templates/` folder. You can rename the folder, because the templates work out their own folder name. Then visit `/shop`.

The product page is `shop/products/product?slug=…`, so it works without changing your product types' URI formats.
