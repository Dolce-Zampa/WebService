# Harness quote API (DZ-241)

Status: **preparation only; release blocked by DZ-239 / DZ-243**. There is no
approved tariff, sizing chart, rounding rule or expected-price example yet.
Consequently this change issues no amount, token or purchasable quote. An active
harness cannot be added or finalized at its catalogue price.

This branch depends on DZ-240 / WebService PR #83. Deploy the module version
1.1.5 and this API together: older module versions do not provide the fresh
`requires_harness_quote` cart flag used before payment creation. Clear product
detail caches when enabling a harness so the storefront displays its current
configuration. Quote validation itself does not use a product cache.

## Available request

`POST /api/products/{id_product}/harness-quote`

The body contains `color` (one configured hexadecimal color) and `measurements`
with exactly four JSON numbers: `neck`, `torso`, `chest`, `length`. Numeric strings,
booleans, null, non-finite numbers, missing values and extra measurement keys are
rejected. The configured min/max are inclusive and step starts at min.

The API calls the authenticated native module controller `harnessquote` with
`id_product`, which reads the current product/shop activation and JSON. Inactive,
missing and unavailable products cannot be quoted. Products with combinations
are unavailable because the current quote request has no combination identity.
No colour surcharge is calculated (DZ-239).

The public API uses its existing envelope:

```json
{
  "success": false,
  "data": {
    "error": "Pricing is not configured for this harness.",
    "code": "harness_pricing_unavailable"
  }
}
```

Errors are `422 invalid_harness_configuration`,
`404 harness_product_unavailable`, `409 harness_quote_invalid` (cart addition
without a quote), and `503 harness_pricing_unavailable`. Only fixed public errors
are mapped from the internal module; upstream messages are not returned. Public
quote responses have `Cache-Control: no-store`.

## Reserved contract for DZ-242

After the commercial rules and server-side binding are implemented, the agreed
success payload inside `data` is:

```text
quote: {
  token: string,
  amount: number,
  currency: string,
  expiresAt: ISO 8601 UTC timestamp,
  productId: number,
  color: lowercase configured hexadecimal color,
  measurements: { neck: number, torso: number, chest: number, length: number },
  unit: string,
  notes: string
}
```

This is a reserved interface, **not an implemented success path**. The API rejects
unexpected upstream success payloads until the tariff implementation is added.
Do not treat client `amount`, `price`, notes or an arbitrary `pricing` JSON object
as an approved tariff.

The existing cart body accepts `harness: { color, measurements, quoteToken }`.
It is forwarded unchanged to the module, which rechecks product activation before
guest/cart/address creation or `replace_products` removal. Any harness addition
currently fails closed, including ordinary payloads that omit harness metadata.
Quantity zero or a positive `op: down` still permits removing existing rows.
Negative quantities cannot bypass the guard.

Fresh cart responses flag active harness rows with `requires_harness_quote`.
Payment line construction, module order creation and the module's direct
validation controller block such existing rows while pricing is unavailable.
Other products and the legacy configurator retain their flow. Direct module
validation returns to checkout with an error through PrestaShop's native
`redirectWithNotifications` (available in the module's minimum supported 1.7.0.0).

The helper reserves the canonical readable notes format:

```text
Pettorina su misura — Colore: #fff; Collo: <value> <unit>; Torace: <value> <unit>; Petto: <value> <unit>; Lunghezza: <value> <unit>
```

## Open work before release

- Obtain the approved tariff, bounds/step, rounding, currency and expected-price
  examples from DZ-239 / DZ-243. Currency must come from environment configuration;
  tax treatment must match the final payable price (DZ-239 currently defers VAT).
- Implement that tariff only, issue a server-owned quote bound to product/shop,
  configuration revision, colour, four measurements, currency and expiry, and
  reject stale or altered references at cart addition.
- Apply and retain an immutable tariff snapshot and the verified price per
  customization. A cart/product-wide specific price cannot isolate two differently
  sized harnesses of the same product. The price mechanism must preserve distinct
  customization rows through cart, Stripe and order.
- Generate notes from the verified selection and persist them through
  `MlabFactoryCartNotes`, discarding browser-written harness notes. The formatter
  is present; persistence is deliberately unreachable while every quote is blocked.
- Prove the approved examples and equal cart/payment/order totals on PrestaShop,
  including mixed rows, discounts, tax and changes to an already quoted product.
- Decide how to handle already open payment sessions when activating a harness;
  this preparation blocks new sessions and order finalization but cannot withdraw
  an external checkout URL already issued. Other installed payment modules and
  external/manual order paths need the same integration review before rollout.

## Verification

Focused tests exercise malformed measurements, range/step checks, arbitrary price
rejection, missing quote metadata, zero/down removal, preflight before guest/cart
creation, per-shop fresh cart flags, metadata forwarding, and payment blocking.
Existing notes, cart metadata/customizations and order-session metadata checks are
included. No live PrestaShop, Stripe, database migration or browser integration is
used by these isolated checks. Their fixture sizes and pricing objects are
synthetic, not commercial defaults.

The module quote controller is invoked in isolated tests with a Product stub
that exposes the verified `hasAttributes()` method only. This catches unsupported
method calls before reaching validation or the tariff guard. The method is
present in the official [PrestaShop 1.7.0.0 Product API](https://github.com/PrestaShop/PrestaShop/blob/1.7.0.0/classes/Product.php#L2093)
and [8.2.x Product API](https://github.com/PrestaShop/PrestaShop/blob/8.2.x/classes/Product.php#L2780).
