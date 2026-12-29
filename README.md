# Sundouq Shipping for WooCommerce (API v2)

A WooCommerce plugin that sends your orders to **Sundouq** (Sundouq Logistics, Saudi Arabia) through their current fulfilment API, and receives the shipment status and tracking number back from them.

It replaces the old `sundouq-integration` plugin, which posts to an endpoint Sundouq no longer accepts.

- Sends an order to Sundouq when it moves to **Processing** (or by hand from the order screen).
- Signs in with the store's username and password, keeps the bearer token, and renews it by itself.
- Writes the HTTP status and the full answer of every call to the order notes, with the token, password and API key removed.
- Cancels the shipment at Sundouq when the order is cancelled or refunded.
- Receives status updates and the tracking number by webhook, and shows a shipment card to the customer on their order in **My Account → Orders**, styled with the theme's own font and colours.
- Emails the customer the status and the tracking number as the shipment moves.
- A **WooCommerce → Sundouq shipments** screen listing every order sent, its status, its failures and Send / Retry / Cancel buttons.
- One automatic retry after a failed send, scheduled once and never repeated.
- Dry-run mode: write the exact payload to the order note and send nothing.

Requires WordPress 6.0+, PHP 7.4+ and WooCommerce.

## Why this plugin exists

The old integration posted to `https://fulfillment.sundouq.group/OrdersApi/Receive` with only the `X-Api-Key` and `X-Client-Id` headers. Sundouq's live API is:

| Call | Address |
| --- | --- |
| Sign in | `POST https://fulfillmentapi.sundouq.group/api/Auth` |
| Create an order | `POST https://fulfillmentapi.sundouq.group/api/Order/Create` |
| Read an order | `GET https://fulfillmentapi.sundouq.group/api/Order/{ReferenceId}` |
| Cancel an order | `POST https://fulfillmentapi.sundouq.group/api/Order/Cancel/{ReferenceId}` |

Every call needs `X-Api-Key`, `X-Client-Id` and `Authorization: Bearer <token>`. Calls without the bearer token are answered 401, and the legacy endpoint answers with a .NET "Object reference not set to an instance of an object" error. This plugin speaks only to the current API.

## Installation

1. **Plugins → Add New → Upload Plugin**, choose `sundouq-api-<version>.zip`, **Install Now**.
2. **Activate**. If an older Sundouq plugin is active it is switched off automatically; its files are kept and nothing is deleted. A notice lists what was switched off.
3. Open **WooCommerce → Sundouq API** and fill in the settings (below).
4. Press **Test sign-in and read countries**. It signs in and reads the country list. Nothing is created.
5. Press **Refresh city list** so the cities on your orders resolve to Sundouq's numeric `StateId`.

## Where the settings are

**WooCommerce → Sundouq API**. One page holds everything: credentials, the address defaults, the status mapping, the sending behaviour, the webhook address, and two check buttons.

### What every setting does

| Setting | What it is | What to put there |
| --- | --- | --- |
| **API base URL** | The host every call goes to. | `https://fulfillmentapi.sundouq.group`. The legacy `fulfillment.sundouq.group` host is not used. |
| **Store username** | The store user's login on Sundouq, used only for `/api/Auth`. | The email Sundouq gave the store account. |
| **Store password** | The password of that store user. | Leave the box empty to keep the saved password. It is never shown again after saving. |
| **Client ID** | Sent as the `X-Client-Id` header. | From Sundouq's API key page. |
| **API key** | Sent as the `X-Api-Key` header. | From the same page. If the old plugin already had both, they are copied here when this plugin is activated. |
| **Country** | Country code and country name sent inside the address block of every order. | `SA` / `Saudi Arabia` unless the store ships from elsewhere. |
| **Default StateId** | Used only when the order's city is not found in Sundouq's city list. | `959` = الرياض / Riyadh, `960` = Jeddah. Any number from the city list works. |
| **Change the WooCommerce status when Sundouq reports a new step** | Turns the status mapping on. | On, if you want the shop to follow the shipment. |
| **Status for delivering** | The WooCommerce status to move to when Sundouq says the order is on its way. | A status slug without the `wc-` prefix, for example `on-delivery`. Leave empty to only write a note. |
| **Status for delivered** | The status to move to when Sundouq says the customer received the order. | For example `completed` (the default). |
| **Send automatically when an order moves to Processing** | Sends the order by itself. | On. |
| **Dry run** | Writes the payload to the order note and sends nothing. | Off in normal use; on while testing a new shop. |
| **Also write to the WooCommerce log** | Copies every note line to **WooCommerce → Status → Logs**, source `sundouq-api`. | On while setting up, off later if the log gets noisy. |
| **Shipment email** | Emails the customer the status and the tracking number on every status change, once per step. | On. The text follows the site language; WhatsApp is not part of this plugin. |
| **Retry a failed send** | Minutes to wait before the single automatic retry of a failed send. | `15`. `0` turns the retry off. |

Cancelled always follows Sundouq: when they report a cancellation, the WooCommerce order is set to `cancelled` whatever the two mapping fields say.

### The two check buttons

- **Test sign-in and read countries** signs in and reads their country list. It answers with the HTTP status and the body. It creates nothing.
- **Refresh city list** downloads Sundouq's city list for the configured country and stores it. The list is used to turn the city written on the order into their numeric `StateId`. The page shows how many cities are stored and when they were fetched; refresh it when they add cities.

## Getting the credentials from Sundouq

1. Ask Sundouq to switch on the **developer option** for your store. Without it the developer portal has no API key page.
2. Open **https://dev.sundouq.group** and sign in with the store's user.
3. Open **API key and account**. The **API key** and the **Client ID** are there. Both go into the plugin settings.
4. The **store username** and **password** are the login you use for Sundouq's own system (`https://fulfillment.sundouq.group`). They are only used once per session, to obtain the bearer token.

Keep the key and the password out of the repository. See **Credentials in wp-config.php** below if you would rather keep them out of the database too.

## How an order is sent

An order is sent when it moves to **Processing**, or when you pick **Send to Sundouq (API v2)** in the order's action list. The payload follows Sundouq's documented model:

- **ReferenceId** – the WooCommerce order ID. It must be new for every order; it is what their webhook sends back.
- **Products** – the SKU of each line (or `DE-<product id>` when the product has no SKU) and the quantity as an integer.
- **COD / CodAmount** – `true` and the order total when the payment method is cash on delivery, otherwise `false` and no amount.
- **CustomerFullName / CustomerPhone / CustomerEmail** – taken from the shipping address, falling back to the billing address.
- **Address** – country, `StateId`, city, street, full address, building, apartment, landmark, latitude, longitude, postcode.
- **Note** – the customer note on the order.

If a required field is empty (name, phone, email, city, full address, products, `StateId`), nothing is posted and the order note names the missing fields.

An order Sundouq has accepted is never sent again automatically. The manual action can resend it.

## What the plugin writes on the order

Every call leaves an order note, and the notes are the first place to look when something looks wrong:

- the sign-in result (or "Using the saved Sundouq token; no new sign-in was needed");
- `POST /api/Order/Create (ReferenceId …): HTTP 201. Response: { … }` with the whole answer;
- `POST /api/Order/Cancel/…: HTTP n. Response: { … }`;
- `GET /api/Order/…: HTTP n. …` for a manual status check;
- a note whenever Sundouq reports a new status, and when the WooCommerce status is moved because of it;
- a note when a cancel is refused, quoting Sundouq's own message.

The token, the password and the API key are stripped from everything written to the order and to the log.

The order also stores a few hidden fields: the reference it was sent with, the tracking number, the tracking link, the label link, the courier link, the last status number and name, the time of the last change, and the last answer. They are internal; you never need to type them.

## Order actions

The order screen's **Order actions** list holds three entries:

| Action | What it does |
| --- | --- |
| **Send to Sundouq (API v2)** | Sends the order now, even if it was already sent. |
| **Cancel on Sundouq** | Cancels the shipment there for the reference the order was sent with. |
| **Check status at Sundouq** | Read only. Reads the order back from Sundouq and applies whatever status their answer carries. Use it when a webhook was missed. |

Moving an order to **Cancelled** or **Refunded** cancels the shipment at Sundouq automatically. An order that was never sent is left alone, with a note saying there is nothing to cancel.

## Statuses

| Number | Sundouq name | Shown to the customer as | WooCommerce status (when mapping is on) |
| --- | --- | --- | --- |
| 1 | `in_progress` | Being prepared | unchanged |
| 2 | `completed` | Prepared | unchanged |
| 3 | `delivering` | On its way | the status in **Status for delivering** |
| 4 | `delivered` | Delivered | the status in **Status for delivered** (`completed` by default) |
| 6 | `cancelled` | Cancelled | `cancelled`, always |
| 8 | `Return` | Returned to warehouse | unchanged |

A finished order (`completed`, `cancelled`, `refunded`) is never moved backwards by a late event.

## Status and tracking by webhook

Sundouq pushes the updates; the plugin does not poll. The settings page shows the address to give them, under **Status from Sundouq**:

```
https://your-site.com/wp-json/sundouq-api/v1/webhook
```

In the developer portal (**dev.sundouq.group → Webhook links → Add a link**) add **three** links, all with that same address, one per event:

1. **Order status** – every step of an order except cancel and return.
2. **Order cancelled**.
3. **Order returned**.

Their request carries your `X-Api-Key` and `X-Client-Id`. Anything that does not match the saved settings is answered 401. Answering 200 tells them the event was taken; an event is sent once and is not repeated, so use **Check status at Sundouq** if one is missed.

Each event writes an order note and updates the shipment line on the customer's order page: the status and its date, the tracking number linked to the carrier page, the shipping label when there is one, and the courier's own tracking page.

## Customer messages

With **Shipment email** on (the default), every status change sends the customer one email with the new status, its date and the tracking number. It goes through WooCommerce's mailer, so the store's own SMTP settings apply, and the order remembers which step was already emailed so a step is never sent twice. The text follows the site language: Arabic on an Arabic site, English otherwise. Both the subject and the body pass through `sundouq_api_email_subject` and `sundouq_api_email_body` if you need your own wording.

WhatsApp is not sent by this plugin. It needs a separate provider with an approved message template, so treat that as a separate project.

## Who sees the shipment

Only the customer who owns the order. The status and the tracking number appear on that order's page in **My Account → Orders**, in a card under the order details, and in the status email. There is no public tracking page and no shortcode, so nobody else can look a shipment up.

## Shipments screen

**WooCommerce → Sundouq shipments** lists every order sent to Sundouq, newest first, with the shop status, the reference, the status Sundouq last reported, the tracking number and the last error. Under it, a **Failures** table lists the orders whose last send failed, with the reason Sundouq gave. Shop managers only; no customer can reach it.

The buttons do the same as the order screen actions:

| Button | Shown when | What it does |
| --- | --- | --- |
| **Send** | The order was never sent | Posts the order to Sundouq |
| **Retry** | The order has a recorded failure | Clears the failure, resets the retry counter and posts the order again |
| **Cancel** | The order was sent and is not cancelled | Cancels the shipment at Sundouq |

## One automatic retry

When a send fails, the plugin records the reason and schedules a single retry after the number of minutes in the settings (15 by default; 0 turns it off). It is one scheduled event, not a loop: the counter allows exactly one retry. An order that the read-back found at Sundouq is marked as sent, so its scheduled retry does nothing. The retry writes its own order note, and a failure after the retry stays visible on the shipments screen until someone acts on it.

## Cancelling

**Cancel on Sundouq** calls `POST /api/Order/Cancel/{ReferenceId}` with the usual headers and no body. Sundouq answers 409 when the shipment is already with the courier, and the note quotes their message.

## Dry run

With **Dry run** on, an order that moves to Processing writes the exact JSON payload to its order note and posts nothing. The button name in the note makes it obvious that nothing was sent. Turn it off to send for real.

## Reading the order notes

Open the order and read the **Order notes** panel, newest first. Each Sundouq note starts with `[Sundouq]`. The pattern is always the same: what was called, the HTTP status, and their answer, body and all. A successful create reads `HTTP 201 … "Order created successfully."` and carries the tracking number. A refused call carries their message in plain text.

With **Also write to the WooCommerce log** on, the same lines appear in **WooCommerce → Status → Logs**, source `sundouq-api`, which is easier to filter when there are many orders.

## Troubleshooting and vendor quirks

**An error answer does not always mean the action failed.** Sundouq can carry out the action and then answer with an error. A cancel that answered `HTTP 500 "Failed to update order."` had in fact cancelled the order on their side. So after any non-2xx the plugin reads the order back and believes the order, not the status code: if it exists there, the order is marked as sent and is not retried, and if it is cancelled there the order is marked cancelled. Never "fix" a failed send by sending it again by hand without reading the note first.

**Their read endpoint carries no status field.** `GET /api/Order/{ReferenceId}` answers `HTTP 200 "Order fetched successfully."` with the tracking number, the reference, the products, the customer and the address, but no status. Status only arrives by webhook. That is why the three links have to be added, and why a status check writes "their answer carries no status field" in the note. It does still pick up the tracking number, which is what makes the customer's shipment line appear before the first event.

**409 on a cancel** means the shipment is already with the courier; it cannot be cancelled in their system any more.

**401 on any call** means the token was revoked early. The plugin renews the token once and repeats the call by itself; if it still fails, the store username or password is wrong.

**"City was not found in Sundouq's city list"** in an order note means the default `StateId` was used for that order. Correct the city on the order, or set `_sundouq_state_id` on it, then refresh the city list from the settings page.

**Nothing was sent and the note names missing fields.** Fill those fields on the order and use **Send to Sundouq (API v2)**.

**A test shop that must not ship anything:** turn **Dry run** on.

## Per-order overrides

When an address needs more than the checkout collected, set these custom fields on the order:

| Field | Meaning |
| --- | --- |
| `_sundouq_building` | Building number |
| `_sundouq_apartment` | Apartment or unit |
| `_sundouq_landmark` | A landmark the driver can find |
| `_sundouq_latitude` / `_sundouq_longitude` | Map coordinates |
| `_sundouq_state_id` | Sundouq's numeric state id for this order |

Address line 2 is parsed for `Building 55 / Apt 3`, `55/3` and the Arabic equivalents; whatever is not parsed becomes the building.

## Filters

| Filter | What it changes |
| --- | --- |
| `sundouq_api_reference_id` | The `ReferenceId` sent for an order (default: the order ID) |
| `sundouq_api_product_sku` | The SKU sent for a line item |
| `sundouq_api_order_payload` | The final payload array before it is posted |
| `sundouq_api_email_subject` | The subject of the shipment email |
| `sundouq_api_email_body` | The HTML body of the shipment email |

## Credentials in wp-config.php (optional)

Define any of these to keep the credentials out of the database:

```php
define( 'SUNDOUQ_API_USERNAME', '...' );
define( 'SUNDOUQ_API_PASSWORD', '...' );
define( 'SUNDOUQ_API_CLIENT_ID', '...' );
define( 'SUNDOUQ_API_KEY', '...' );
define( 'SUNDOUQ_API_BASE_URL', 'https://fulfillmentapi.sundouq.group' );
```

A value defined there wins over the one saved on the settings page.

## Changelog

**1.3.4**
- The status email is written in the order's own language, with plain customer wording for each step (Being prepared / Prepared / On its way / Delivered / Cancelled / Returned to warehouse, and the Arabic equivalents).
- The email carries the status, the tracking number and the time of the update, and nothing else: no page links at all, so a guest never lands on a page that asks them to sign in.

**1.3.3**
- No public tracking page: the shortcode, the page and its throttle are gone. The customer sees the shipment on their own order in My Account and in the status email only.
- The shipment block on the order page is now a card that follows the site: the theme's font, text and heading colours and primary colour, a light bordered card, the status as a pill, and one column on a phone.

**1.3.2**
- Wording: the shipment section says "الشحن" and the shipments screen is called "شحنات صندوق".

**1.3.1**
- The shipments screen and the tracking page no longer guess a status when Sundouq has not reported one. They show "No status event yet", or "Cancelled at Sundouq" when the cancel is on record.

**1.3.0**
- Customer email with the status and the tracking number on every status change, through WooCommerce's mailer.
- Public tracking page: shortcode `[sundouq_tracking]`, order number plus tracking code, status and dates only, throttled per IP.
- **WooCommerce → Sundouq shipments** screen: every order sent, its status, failures with their reason, and Send / Retry / Cancel buttons. Shop managers only.
- One automatic retry after a failed send, scheduled as a single event, capped at one, never for an order that already exists at Sundouq.

**1.2.1**
- Case-insensitive parsing of Sundouq's answers. The order endpoints answer PascalCase (`Data`, `IsSuccess`) while `/api/Auth` answers camelCase, so the read-back and the manual status check were reading nothing from a read.
- The tracking number, tracking link, label link and courier link in the create answer are now stored on the order, so the customer shipment line appears without waiting for the first event.
- A cancel answered with an error now says plainly when their read answer carries no status: the cancel cannot be confirmed through the API, so check the tracking page.

**1.2.0**
- Webhook receiver for order status, cancelled and returned events.
- Customer "Shipment" line in My Account, order notes on every status change, and status mapping to WooCommerce.
- "Check status at Sundouq" order action (read only).
- After any non-2xx from Sundouq the order is read back and the answer believed over the status code.

**1.1.0**
- Cancel: "Cancel on Sundouq" order action and automatic cancel on Cancelled / Refunded, with the status and body in the order note.

**1.0.0**
- First release. Current API with bearer auth, full address model, integer quantity, order notes for both calls, dry run, city list caching, legacy plugin switched off on activation.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

Sundouq and GROperator are the names of their owners. This plugin is not published by Sundouq; it talks to their documented API.
