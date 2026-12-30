=== Ariadne AI Assistant ===
Contributors: ariadnebot
Tags: ai chatbot, chatbot, woocommerce, customer support, live chat
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI chatbot that answers visitors from your own products and pages, shows WooCommerce order status and collects leads. One-click setup, no code.

== Description ==

Ariadne is an AI assistant for websites and online shops. It answers your visitors from your own products, pages and business details, in Greek, English and other languages, and collects leads and booking requests for you.

This plugin adds the Ariadne chat to your site and links it to your Ariadne account:

* **Connect with one click.** Press "Connect to Ariadne", log in or create an account, and you are back in WordPress with the assistant on your site.
* **Preview first.** On a new site only you and your team see the assistant, until you open it to everyone from the Ariadne dashboard.
* **Reads your WooCommerce shop.** Products, prices and the stock of each size, with no separate feed plugin.
* **Order status in the chat.** The customer types the order number and email, and your own shop answers.
* **Add to cart from the chat.** Product cards can have a button that puts the product in the visitor's cart.
* **Works with speed plugins.** The chat script loads async and asks common caching and optimisation plugins to leave it alone.
* **An off switch.** Hide the assistant at any time, without disconnecting.

The plugin is free and needs an Ariadne account. Ariadne is a paid service with a free trial: see [plans and prices](https://ariadnebot.com/pricing/).

== Installation ==

1. In WordPress go to Plugins › Add New Plugin and search for "Ariadne AI Assistant". Press "Install Now", then "Activate".
2. Go to Settings › Ariadne and press "Connect to Ariadne".
3. Log in or create an account, then press "Connect". You are back in WordPress and the assistant is on your site, but on a new site only you can see it.
4. Open the Ariadne dashboard to see what Ariadne found on your site and to try the assistant.
5. When everything is as you want it, press "Show it to everyone" on the dashboard's Overview.

Step-by-step help: [ariadnebot.com/help/wordpress](https://ariadnebot.com/help/wordpress/).

== Frequently Asked Questions ==

= Is it free? =

The plugin is. The assistant itself runs on Ariadne, a paid service with a free trial. [Plans and prices](https://ariadnebot.com/pricing/).

= Do I need WooCommerce? =

No. On a site without a shop the assistant answers from your pages and business details. The product, order and cart features need WooCommerce.

= Why don't my visitors see the assistant? =

A new site starts in preview mode. Open the Ariadne dashboard and press "Show it to everyone" on the Overview. Also check that "Show the assistant on my site" is ticked under Settings › Ariadne.

= I use a caching or speed plugin and the chat button does not show. =

Clear its cache. If the button still does not show, exclude `loader.js` from the plugin's JavaScript options (combine, defer, delay).

= Connect stops with an error. =

A security plugin may block the return to `wp-admin/admin-post.php`; allow it and try again. If Connect is not possible on your site, copy the site key from Settings › Site in the Ariadne dashboard and paste it under Settings › Ariadne › Advanced.

= Which products does Ariadne read? =

The published ones that visitors can see: name, description, picture, categories, attributes, price, SKU, barcode and whether each size is in stock. Never hidden, draft or password-protected products.

= Is the order status safe? =

The shop answers only when both the order number and the order's email are right, and shows only the status, the date and the tracking number. After a number of wrong tries it stops answering for a while. It is off until you turn it on in the Ariadne dashboard, and you can block it under Settings › Ariadne.

= My courier plugin keeps the tracking number elsewhere. =

The plugin reads the field that the common shipment tracking plugins share. A developer can add others with the `ariadne_order_tracking_numbers` filter, which gets the list of numbers and the order.

= What happens when I disconnect or delete the plugin? =

Disconnect removes the assistant from this site and forgets the site key. Deleting the plugin also removes its settings. Your Ariadne account and its data stay as they are.

== Screenshots ==

1. A visitor asks for a product and the assistant answers with cards from your shop.
2. The status of an order, answered by your own shop inside the chat.
3. Settings › Ariadne: connect with one click.
4. Once connected: the on/off switch and the shop options.

== External services ==

This plugin connects your site to Ariadne ([ariadnebot.com](https://ariadnebot.com/)), the service that runs the assistant. The plugin does nothing without it, and sends nothing before you press "Connect to Ariadne" or paste a site key.

* **When you press "Connect to Ariadne"**, your browser opens `ariadnebot.com/admin/connect/wordpress` with your site's address and title, the address of your `wp-admin/admin-post.php`, whether WooCommerce is active, and two random values for this connection only.
* **When you come back**, your server sends a one-time code and its matching random value to `api.ariadnebot.com`, and saves what it gets back: your public site key, the addresses of the chat, the API and your dashboard, and the site's name in Ariadne.
* **On every front-end page**, while connected and switched on, the visitor's browser loads the chat script from `ariadnebot.com/widget/` and the chat's settings from `api.ariadnebot.com`. As with any web request, these servers see the visitor's IP address and browser.
* **When a visitor uses the chat**, their browser sends `api.ariadnebot.com` the messages they type, the page they are on, their language, what they do in the chat (for example open it or click a product), what they enter in a chat form (for example an email address), and a photo if you turn photo search on and they choose one. AI models from the providers named in the privacy policy (OpenAI, Anthropic) write the answers. The conversation also stays in the visitor's browser for up to 24 hours.
* **On a WooCommerce shop**, from the moment you press "Connect to Ariadne" and while connected, Ariadne's servers read your published products from your site at `/?ariadne=products`, on a schedule.
* **When a customer checks an order in the chat**, the order number and email go from their browser to your own site only. Ariadne is told whether an order was found, not which one.

Ariadne's [Terms of service](https://ariadnebot.com/terms/) and [Privacy policy](https://ariadnebot.com/privacy/).

== Changelog ==

= 1.1.1 =
* The readme says more exactly what the plugin sends to Ariadne and when. No change in how the plugin works.

= 1.1.0 =
* WooCommerce: Ariadne reads your products, prices and the stock of each size through this plugin, with no separate feed plugin.
* WooCommerce: order status and an add to cart button in the chat. Turn them on in the Ariadne dashboard.

Older versions: see `changelog.txt`.
