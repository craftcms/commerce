# GraphQL storefront example templates

These templates do what the Twig example templates in `example-templates/` do for browsing products and managing the cart. The difference is that every change to the cart goes through Commerce's storefront GraphQL API, not the `commerce/cart/*` controller actions.

- **Products** are listed on the shop's home page, with search and pagination, and each has its own page. Both load products with GraphQL queries to Craft's public schema, not Twig. Their "Add to cart" forms send a `cartLinesAdd` mutation.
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

Products come from Craft's public schema at `actions/graphql/api` instead, with no cookies, so guests see guest prices and the results can be cached. Enable **View product type** for each product type on the public schema (**Settings** → **GraphQL** → **Schemas** → **Public Schema**). Until then, the product pages show an error saying so.

Headless front ends use the same queries and mutations through Craft's `/api` endpoint instead, passing the cart `number` to each mutation. `headless.html` shows how (see below).

`_private/storefront-js.twig` holds the whole GraphQL client: one function per mutation, each written out as a plain GraphQL document.

## Signing in

Craft's GraphQL API has no login mutation, so `shop/account` signs customers in and out, and registers them, by posting to Craft's `users/login`, `users/logout`, and `users/save-user` actions with `fetch()`. Once a customer is signed in, the storefront endpoint runs as them, so the cart page shows their own cart.

Registering needs **Allow public registration** turned on (**Settings** → **Users** → **Settings**). If the site also requires email verification, the page tells new customers to check their email before they sign in.

## Headless example

`headless.html` is a single static page that can be served from any domain. Set `CRAFT_URL` at the top of its script to your Craft site's URL.

- Products come from the public schema, with no token.
- A guest's cart uses the public schema's **Carts** components, found by the cart number the page keeps in local storage.
- **Sign in** uses Craft's OAuth server: the authorization code flow with PKCE. The page registers itself as an OAuth client the first time. Craft asks the customer to sign in and to authorize the page, then sends them back with a code, which the page exchanges for an access token. From then on, cart requests send that token, so they use the customer's own cart.
- **Checkout** sends the customer to `commerce/cart/load-cart`, which loads the cart into the Craft site's session and redirects to the store's **Load Cart Redirect URL**.

The page needs these on the Craft site:

1. OAuth signing keys, from `php craft oauth/generate-keys`.
2. The **Access the GraphQL API** permission for customers. Give it to a user group, and make that the default group for new registrations.
3. The `loginPath` config setting pointing to a login page, such as `shop/account`. Craft sends signed-out customers there partway through the OAuth flow, and the account page sends them back once they sign in.
4. The public schema's **View product type** and **Carts** permissions.
5. A **Load Cart Redirect URL** of `commerce/checkout`, so checkout goes to the hosted checkout.

Signing in from another domain also needs Craft's OAuth `register` and `token` endpoints to accept cross-origin requests, which Craft 5.13 doesn't do yet.

Craft allows OAuth redirects to any domain by default. To limit them to your storefront's domain, set `redirectDomains` in `config/oauth.php`.

Access tokens last an hour, and the page refreshes them with its refresh token. It keeps both in session storage, so they're gone when the tab closes. Any script on the page can read them, so don't load scripts you don't trust on a page that uses them.

Customers who sign in with OAuth still see guest prices, because products come from the public schema.

## Using them

Copy the `shop` folder into your site's `templates/` folder. You can rename the folder, because the templates work out their own folder name. Then visit `/shop`.

The product page is `shop/products/product?slug=…`, so it works without changing your product types' URI formats.
