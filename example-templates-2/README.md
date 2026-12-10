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

The templates post every query and mutation to Craft's GraphQL API at `actions/graphql/api`, with the session cookie and a CSRF token in an `X-CSRF-Token` header. Add the site's own domain to the `statefulDomains` config setting, such as `->statefulDomains(['shop.example.com'])`, so Craft runs those requests with the session. Then the API works like the cart controller:

- It uses the session's cart, so these templates share a cart with the Twig example templates.
- Signed-in customers with the **Access the authenticated GraphQL API** permission get their own schema: their cart, their address book, and products at their own catalog prices.
- Guests get the public schema. Enable its **Carts** permissions, and **View product type** for each product type (**Settings** → **GraphQL** → **Schemas** → **Public Schema**). Until then, the product pages show an error saying so.

Until the domain is in `statefulDomains`, the pages show a message saying so.

Headless front ends on another domain use the same API, passing the cart `number` to each mutation for guests. `headless.html` shows how (see below).

`_private/storefront-js.twig` holds the whole GraphQL client: one function per mutation, each written out as a plain GraphQL document.

## Signing in

Craft's GraphQL API has no login mutation, so `shop/account` signs customers in and out, and registers them, by posting to Craft's `users/login`, `users/logout`, and `users/save-user` actions with `fetch()`. Once a customer is signed in, the storefront endpoint runs as them, so the cart page shows their own cart.

Registering needs **Allow public registration** turned on (**Settings** → **Users** → **Settings**). If the site also requires email verification, the page tells new customers to check their email before they sign in.

## Headless example

`headless.html` is a single static page for a storefront on its own origin, such as `shop.example.com` for a Craft site on `cms.example.com`. Set `CRAFT_URL` at the top of its script to your Craft site's URL.

It signs customers in with Craft's session, the way Laravel Sanctum authenticates single-page apps. No tokens are kept in the browser.

- **Sign in** gets a CSRF token from `users/session-info` and posts to `users/login`. The browser keeps Craft's session cookie, because every request uses `credentials: 'include'`.
- GraphQL requests go to `actions/graphql/api` with that cookie and an `X-CSRF-Token` header. For a signed-in customer, they run as the customer: products at the customer's own catalog prices, and their own cart through `currentCart`.
- Guests use the public schema. Their cart is found by the cart number the page keeps in local storage.
- **Sign out** posts to `users/logout`.
- **Checkout** sends the customer to `commerce/cart/load-cart`, which loads the cart into the Craft site's session and redirects to the store's **Load Cart Redirect URL**.

The page needs these on the Craft site:

1. The page's domain in the `statefulDomains` config setting, such as `->statefulDomains(['shop.example.com'])`. Craft then sends that domain CORS headers that allow credentials, and runs its GraphQL requests as the signed-in user.
2. The page and Craft on the same registrable domain, such as two subdomains of `example.com`. Browsers don't send Craft's session cookie to other sites.
3. The **Access the authenticated GraphQL API** permission for customers. Give it to a user group, and make that the default group for new registrations.
4. The public schema's **View product type** and **Carts** permissions, for guests.
5. A **Load Cart Redirect URL** of `commerce/checkout`, so checkout goes to the hosted checkout.

For apps that run on other sites, such as a partner's app or a mobile app, use Craft's OAuth server instead.

## Using them

Copy the `shop` folder into your site's `templates/` folder. You can rename the folder, because the templates work out their own folder name. Then visit `/shop`.

The product page is `shop/products/product?slug=…`, so it works without changing your product types' URI formats.
