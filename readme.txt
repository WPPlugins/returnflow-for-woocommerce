=== ReturnFlow for WooCommerce ===
Contributors: returnflow
Tags: returns, woocommerce, rma, return portal, orders
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to ReturnFlow: orders, return button, return notes and graded second-chance products that ReturnFlow ships.

== Description ==

ReturnFlow for WooCommerce connects your store to [ReturnFlow](https://returnflow.nl), a returns platform. **A ReturnFlow account and API key are required**: without them the plugin does nothing.

The plugin does four things:

* **Send orders**: new and changed orders are sent to ReturnFlow (POST /orders), so return requests can be linked to an order.
* **Return portal**: a "Request a return" button on orders in the customer account and the shortcode `[returnflow_portal]`.
* **Order notes**: when ReturnFlow sends a webhook for a return request (return_request.created and return_request.status_changed) a note is added to the order.

* **Second chance (optional, off by default)**: sells graded returns that ReturnFlow keeps in its warehouse. The plugin creates one variable product per EAN ("<name> (second chance)") with one variation per condition (New, Like new, Good, Fair), keeps price and stock up to date every 15 minutes, shows an "Also available as second chance" block on your own product page (and the shortcode `[returnflow_second_chance]`), sends paid orders for those items to ReturnFlow, which ships them, and adds the tracking information to the WooCommerce order.

Other webhook events are received and passed to the action `returnflow_webhook_event`, but the plugin does not write a note for them because they do not contain an order number.

Translations are provided through translate.wordpress.org. The plugin is fully translatable (text domain `returnflow-for-woocommerce`).

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install the zip via Plugins, Add New.
2. Activate the plugin under Plugins. WooCommerce must be active.
3. Go to WooCommerce, ReturnFlow and enter your complete API key (scope orders:write) and your portal slug.
4. Click Test connection on the settings page.
5. Want order notes for return requests? Click Set up webhook automatically (the key then also needs the scope webhooks:manage) and then Send test event.
6. Want to sell second-chance products? Under Second chance turn the option on (the key needs offers:read, sales:write and sales:read), click Test connection and then Sync now. New products are drafts until you publish them, unless you chose to publish immediately.

== Frequently Asked Questions ==

= Do I need a ReturnFlow account? =

Yes. The plugin only works together with a ReturnFlow account and an API key created there. See https://returnflow.nl.

= Which data leaves my site? =

See the section External services below.

= Does it work with HPOS (high-performance order storage)? =

Yes. The plugin declares compatibility and only uses the WooCommerce order API.

= How does second chance work? =

ReturnFlow inspects returned items and gives them a grade (New, Like new, Good, Fair). With second chance on, the plugin turns the items ReturnFlow has in stock for you into variable products in your shop. When a customer pays for one, the plugin sends that order line with the shipping address to ReturnFlow, which ships the item from its warehouse. Tracking information is added to the order. Mixed orders work: only the second-chance lines go to ReturnFlow.

= Does second chance change my own products? =

No. The plugin only changes products it created itself (marked with the meta _returnflow_managed). It never deletes products: a grade that is sold out gets stock 0. If you change the price of a variation yourself, the plugin keeps your price.

= What happens to my second-chance products when I uninstall the plugin? =

The plugin removes its options, scheduled actions and transients. Products, variations, orders and order notes stay as they are.

= I used the older version of this plugin (folder returnflow-woocommerce). =

Deactivate the old plugin and activate this one. Your API key, webhook secret and portal settings are copied automatically.

== External services ==

This plugin connects to the ReturnFlow service (https://returnflow.nl) and cannot work without it. You need a ReturnFlow account. The service is provided by ReturnFlow.

**1. ReturnFlow customer API (default address: https://api.returnflow.nl/functions/v1/customer-api, can be changed on the settings page)**

Used to send orders and to set up the webhook. Every request carries your API key.

* When an order is placed at checkout, when its status changes and when a customer opens an order in the account (completed or processing orders), the plugin sends the order: order id, order number, order key, status, currency, total, creation date, billing e-mail address, billing and shipping postcode and country, and for each line item (maximum 200) the line id, name, SKU, quantity, unit price and EAN when present. The same unchanged order is not sent again within an hour.
* Second chance (only when you turn it on): every 15 minutes the plugin requests your offers (EAN, condition, price, quantity, product name, description and image addresses). Images are downloaded from the addresses in the offers once, when a product is created. When a customer has paid an order that contains second-chance items, the plugin sends those lines (EAN, condition, quantity, price per unit) with the shipping name, company, street, house number, postcode, city, country, the billing e-mail address, a phone number and the order number, so ReturnFlow can ship the items. It also asks for the status and tracking information of those orders, and can cancel the order when you cancel or fully refund it before shipment.
* When you click Test connection, the plugin requests the account information of your API key (customer name and scopes).
* When you click Set up webhook automatically or Send test event, the plugin sends the webhook address of your site (the REST URL returnflow/v1/webhook), the event names it wants and, when replacing an older webhook, the id of that webhook.

**2. ReturnFlow return portal (default address: https://returnflow.nl, can be changed on the settings page)**

* The "Request a return" button on an order and the shortcode `[returnflow_portal]` link to or embed (iframe) the portal of your shop. The address contains your portal slug, the order number and the billing e-mail address of the order in the query string. This data is sent to ReturnFlow when the customer opens the link or the page with the embedded portal.

Terms of service: https://returnflow.nl/legal/voorwaarden
Privacy policy: https://returnflow.nl/legal/privacy

The plugin also receives webhooks from ReturnFlow at `/wp-json/returnflow/v1/webhook`. Each request is verified with an HMAC-SHA256 signature and your webhook secret.

== Changelog ==

= 1.4.0 =
* New: second chance. Sell graded returns from the ReturnFlow warehouse in your own shop (off by default)
* Products and variations per EAN and condition, synced every 15 minutes with Action Scheduler, price and stock kept up to date
* Block "Also available as second chance" on your own product page and the shortcode [returnflow_second_chance]
* Paid orders with second-chance items are sent to ReturnFlow with the shipping address; tracking comes back as an order note and as a customer note that WooCommerce e-mails to the customer
* Cancelling or fully refunding an order before shipment, or refunding all its second-chance items, cancels the sales order at ReturnFlow; a cancellation by ReturnFlow and an item that is sold out are reported to the shop administrator
* Test connection also checks the scopes for second chance; the webhook setup also subscribes to sales_order.shipped and sales_order.cancelled
* Uninstall also removes scheduled actions; products and orders are left alone

= 1.3.1 =
* Translation files are no longer bundled: translations come from translate.wordpress.org
* Uninstall only removes the data of this plugin (returnflow_*); settings of the older plugin are no longer touched
* The migration only reads and copies the old settings and never deletes them
* Admin notices appear only on the Plugins screen, can be dismissed (remembered per user) and are limited to two situations
* No redirect and no notice after activation

= 1.3.0 =
* Prepared for the WordPress.org plugin directory: new slug returnflow-for-woocommerce and text domain
* New prefix returnflow_ for options, hooks and classes; settings of the old version are copied automatically
* Interface texts are English with a complete Dutch (nl_NL) translation
* Test connection now uses a nonce and a capability check
* Errors are written to the WooCommerce logs (source returnflow-for-woocommerce)
* Uninstall removes the options and transients of the plugin
* Warns when the old plugin is still active

= 1.2.0 =
* Set up the webhook with a button: the plugin registers the webhook and stores the secret
* Send test event button and a Last received line on the settings page
* Declared compatible with the WooCommerce order tables (HPOS)
* The same order is no longer sent several times in a row

= 1.1.0 =
* Webhooks now verify the ReturnFlow signature (X-RF-Signature, webhook secret)
* Only real events: return_request.created and return_request.status_changed
* Orders: price is now the price per unit
* Test connection uses GET /me and shows missing scopes
* The API key is no longer pre-filled

= 1.0.0 =
* First release

== Upgrade Notice ==

= 1.4.0 =
New optional feature: second chance. It is off by default. Set up the webhook again to also receive shipment events.

= 1.3.1 =
Uninstalling no longer removes settings of the older plugin. Translations now come from translate.wordpress.org.

= 1.3.0 =
New slug and prefix. Deactivate the old plugin "returnflow-woocommerce" and activate this one: your settings are copied automatically.
