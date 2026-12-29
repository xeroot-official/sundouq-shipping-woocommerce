=== Sundouq Shipping (API v2) ===
Contributors: xeroot-official
Requires at least: 6.0
Requires PHP: 7.4
Tested up to: 6.7
Requires Plugins: woocommerce
Stable tag: 1.3.4
License: GPLv2 or later

Sends WooCommerce orders to Sundouq's current fulfilment API with bearer-token authentication, and records every request and response on the order.

== Why this exists ==

The old integration posted orders to https://fulfillment.sundouq.group/OrdersApi/Receive with only X-Api-Key and X-Client-Id headers. Sundouq's live API is:

* POST https://fulfillmentapi.sundouq.group/api/Auth        (X-Api-Key + X-Client-Id + username/password) -> bearer token
* POST https://fulfillmentapi.sundouq.group/api/Order/Create (same two headers + Authorization: Bearer <token>)

Calls to the current API without a bearer token return 401, and the legacy endpoint answers with a .NET "Object reference not set to an instance of an object" error. This plugin speaks only to the current API.

== Installation ==

1. Plugins -> Add New -> Upload Plugin -> choose the zip -> Install Now.
2. Activate. If an older Sundouq plugin is active, it is switched off automatically (its files are kept, nothing is deleted). A notice lists what was switched off.
3. Go to WooCommerce -> Sundouq API and fill in:
   * API base URL: https://fulfillmentapi.sundouq.group
   * Store username and password: the store user's login on Sundouq (used only for /api/Auth)
   * Client ID: the value from Sundouq's API key page (sent as X-Client-Id)
   * API key: the value from the same page (sent as X-Api-Key)
   * Country code / name: SA / Saudi Arabia
   * Default StateId: 959 (الرياض / Riyadh). Only used when the order's city is not found in the city list.
4. Click "Test sign-in and read countries". It signs in and reads the country list (read-only, creates nothing).
5. Click "Refresh city list" so city names on orders resolve to Sundouq's numeric StateId.

== Sending ==

An order is sent when it moves to Processing. It can also be sent (or resent) from the order screen: Order actions -> "Send to Sundouq (API v2)".

The payload follows Sundouq's documented model exactly:

* ReferenceId: the WooCommerce order ID (must be new for each order)
* Products: SKU (the product's SKU, or DE-<product id> when the product has none), Quantity as an integer, SpecialPackaging false
* COD: true when the payment method is Cash on delivery, otherwise false; CodAmount is sent only for COD orders
* CustomerFullName, CustomerPhone, CustomerEmail
* Address: CountryCode, CountryName, StateId (integer), City, Street, FullAddress, Building, Apartment, Landmark, Latitude, Longitude, ZIPCode
* Note: the customer note

Both calls are written to the order notes: the sign-in result and the full response body of the create call, with the token and password removed. Nothing credential-shaped is written to the order or to the log.

If a required field is empty (name, phone, email, city, full address, products, StateId), the order is not posted; the order note names the missing fields instead.

== Testing without sending ==

Turn on "Dry run" in the settings. Orders then write the exact payload to the order note and nothing is posted. Turn it off to send for real.

== Per-order overrides ==

Custom fields on the order, when the address needs them:

* _sundouq_building
* _sundouq_apartment
* _sundouq_landmark
* _sundouq_latitude
* _sundouq_longitude
* _sundouq_state_id

Address line 2 is parsed for "Building 55 / Apt 3", "55/3" and Arabic equivalents; anything unparsed becomes the building.

== Filters ==

* sundouq_api_reference_id   - change the ReferenceId (default: order ID)
* sundouq_api_product_sku    - change a line item's SKU
* sundouq_api_order_payload  - change the final payload array

== Credentials in wp-config.php (optional) ==

Define any of these to keep the credentials out of the database:

  define( 'SUNDOUQ_API_USERNAME', '...' );
  define( 'SUNDOUQ_API_PASSWORD', '...' );
  define( 'SUNDOUQ_API_CLIENT_ID', '...' );
  define( 'SUNDOUQ_API_KEY', '...' );
  define( 'SUNDOUQ_API_BASE_URL', 'https://fulfillmentapi.sundouq.group' );

== Logs ==

Every call is recorded on the order. With "Also write to the WooCommerce log" on, the same lines go to WooCommerce -> Status -> Logs, source sundouq-api.

== Cancelling ==

The order screen action "Cancel on Sundouq" cancels the shipment at Sundouq for the ReferenceId the order was sent with. An order that moves to Cancelled or Refunded is cancelled there automatically. Both write the HTTP status and the full response to the order notes, with the token and password removed.

The call is POST {base}/api/Order/Cancel/{ReferenceId} with the usual X-Api-Key, X-Client-Id and Authorization headers and no body. Sundouq answers 409 when the shipment is already with the courier, and the note says so. An order that was never sent is left alone with a note saying there is nothing to cancel.

== Status and tracking ==

Sundouq pushes order updates to a webhook link instead of being polled. The address is on the settings page, under "Status from Sundouq":

  https://your-site/wp-json/sundouq-api/v1/webhook

In Sundouq's API key page add one link per event, all pointing at that address: Order status, Order cancelled, Order returned. Their request carries X-Api-Key and X-Client-Id; anything that does not match the saved settings is answered 401.

Each event is stored on the order and shows up in two places:

* an order note when the status changes;
* a "Shipment" card on the order page the customer sees in My Account, under the order details, with the status, its date, the tracking number linked to the carrier page, and the shipping label when there is one. The card follows the theme: same font, colours, corner radius and spacing as the rest of the site, and it stacks into one column on a phone.

Status numbers are 1 being prepared, 2 prepared, 3 on its way, 4 delivered, 6 cancelled, 8 returned. With "Change the WooCommerce status" on, delivering and delivered move the order to the statuses set on the settings page (delivered defaults to completed, cancelled always follows Sundouq).

If a link is missed, the order screen action "Check status at Sundouq" reads the order back by hand and applies whatever status it carries.

Their API sometimes answers with an error after it has already acted: a cancel that returned HTTP 500 with "Failed to update order." had in fact cancelled the order. So after any non-2xx the plugin reads the order back and believes that, not the status code. When the read-back confirms the action, the note says so and nothing is retried.

== Customer messages ==

With "Shipment email" on, every status change sends the customer one email with the new status, its date and the tracking number. It goes through WooCommerce's mailer, so the store's own SMTP settings apply, and the order remembers which step was already emailed so a step is never sent twice. The text follows the site language: Arabic on an Arabic site, English otherwise. Both the subject and the body pass through filters (`sundouq_api_email_subject`, `sundouq_api_email_body`) if you need your own wording.

WhatsApp is not sent by this plugin. It needs a separate provider with an approved message template, so treat it as a separate project.

== Who sees the shipment ==

Only the customer who owns the order. The status and the tracking number appear on that order's page in My Account and in the status email; there is no public tracking page and no shortcode, so no one else can look a shipment up.

== Shipments screen ==

WooCommerce -> Sundouq shipments lists every order sent to Sundouq with the shop status, the reference, the status Sundouq last reported, the tracking number and the last error, plus a Failures list with the reason for each failure. Shop managers only; no customer can reach it. The Send, Retry and Cancel buttons do the same as the order screen actions.

== One automatic retry ==

When a send fails, the plugin records the reason and schedules a single retry after the number of minutes set in the settings (15 by default, 0 turns it off). One retry only, never a loop, and never for an order that already exists at Sundouq: an order the read-back found is marked sent and the scheduled retry does nothing.

== Changelog ==

= 1.3.4 =
* The status email is written in the order's own language, with plain customer wording for each step ("On its way" / "في الطريق", not an internal name).
* The status email carries the status and the tracking number only: no page links at all, so a guest never lands on a page that asks them to sign in.

= 1.3.3 =
* No public tracking page: the shortcode, the page and its throttle are gone. The customer sees the shipment on their own order in My Account and in the status email only.
* The shipment block on the order page is now a card that follows the site: the theme's font, text and heading colours and primary colour, an 8px card with a light border, the status as a pill, and one column on a phone.
* The card shows "No status event yet" or "Cancelled at Sundouq" instead of a made-up status when Sundouq has not reported one.

= 1.3.2 =
* Wording: the tracking page says "تتبع الشحن" and the shipment line says "الشحن" instead of "الشيبمنت", and the shipments screen is called "شحنات صندوق".

= 1.3.1 =
* The shipments screen and the tracking page no longer guess a status when Sundouq has not reported one. They show "No status event yet", or "Cancelled at Sundouq" when the cancel is on record.

= 1.3.0 =
* Customer email with the status and the tracking number on every status change, through WooCommerce's mailer.
* Public tracking page: shortcode [sundouq_tracking], order number plus tracking code, status and dates only, throttled per IP.
* WooCommerce -> Sundouq shipments screen: every order sent, its status, failures with their reason, and Send / Retry / Cancel buttons. Shop managers only.
* One automatic retry after a failed send, scheduled as a single event, capped at one, never for an order that already exists at Sundouq.

= 1.2.2 =
* Same code as 1.2.1, published as it is: the plugin header now carries the public repository as Plugin URI and Xeroot as the author.

= 1.2.1 =
* Case-insensitive parsing of Sundouq's answers. The Order endpoints answer PascalCase ("Data", "IsSuccess") while /api/Auth answers camelCase, so the read-back and "Check status at Sundouq" were reading nothing from a read.
* The tracking number, tracking link, label link and courier link in the Create answer are now stored on the order, so the customer Shipment line appears without waiting for the first event.
* A cancel answered with an error now says so plainly when their read answer carries no status: the cancel cannot be confirmed through the API, so check the tracking page.

= 1.2.0 =
* Webhook receiver for order status, cancelled and returned events.
* Customer "Shipment" line in My Account, order notes on every status change, and status mapping to WooCommerce.
* "Check status at Sundouq" order action (read only).
* After any non-2xx from Sundouq the order is read back and the answer believed over the status code.

= 1.1.0 =
* Cancel: "Cancel on Sundouq" order action and automatic cancel on Cancelled / Refunded, with the status and body in the order note.

= 1.0.0 =
* First release. Current API with bearer auth, full address model, integer quantity, order notes for both calls, dry run, city list caching, legacy plugin switched off on activation.
