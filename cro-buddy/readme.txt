=== CRO Buddy for WooCommerce ===
Contributors: solstudioim
Tags: woocommerce, checkout, upsell, funnels, a/b testing
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.13.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check your WooCommerce store for conversion opportunities, build funnels, run A/B tests, and track orders and revenue by variant.

== Description ==

Start with built-in checks for the storefront, product pages, cart and checkout.
Configure the improvements that fit your store, then test changes and compare orders
from the CRO Buddy menu in WordPress admin.

* **Check your store.** Review store and catalog checks, suggested improvements, and unpaid orders.
* **Improve the shopping experience.** Configure product guidance, browser-local wishlists, search, promotion notices, product reviews, checkout add-ons and optional offers. Preview your settings before applying them to a shopper journey.
* **Build custom funnels.** Connect a published WordPress page to a WooCommerce checkout with a base product and an optional upsell or downsell.
* **Run A/B tests.** Compare landing pages that share a checkout path, two complete funnels with the same base purchase, or two offer configurations on one funnel.
* **Measure conversions.** Compare routed visitors, attributed first paid orders and net order revenue by variant. Insights can report from WooCommerce, consented local activity or a connected Google Analytics property.

The storefront toolkit requires WordPress 7.1+, PHP 7.4+ and WooCommerce 11.1+.
Insights and live A/B measurement require PHP 8.0+. Test the shopper experience
with your active theme and extensions before enabling changes.

Offers and recent-purchase proof are off by default. Accepting an after-purchase
offer starts a separate checkout and order. Results depend on your store and traffic.

== Installation ==

1. Install and activate WooCommerce 11.1+ on WordPress 7.1+ and PHP 7.4+.
2. Install CRO Buddy from Plugins > Add New Plugin.
3. Activate the plugin, then open CRO Buddy in the WordPress admin menu.
4. Review the compatibility checks and settings before enabling optional offers.
5. Test product, wishlist, cart, checkout, and offer journeys with your active theme.

== Frequently Asked Questions ==

= Does it automatically install a theme or another plugin? =
No. Install WooCommerce separately. CRO Buddy does not install themes,
download executable code, or include a third-party background updater.

= Do version checks prove full compatibility? =
No. They check installed minimum versions locally. Verify your actual theme,
WooCommerce extensions, and shopper journeys before deploying changes.

= How are settings saved? =
Each section has an explicit save action; checkout add-ons use their own labeled
Save checkout features action. The offer enable/disable switch saves immediately
and restores the previous state if saving fails. Settings in other sections are retained.

= How do A/B campaign links work? =
Launch a draft and share its campaign link. Eligible visitors with statistics consent
are split between A and B and keep their assignment during the assignment window.
Visitors who decline statistics consent go to the control without being counted.
Live enrollment requires local tracking and a consent integration that provides
statistics consent through the WordPress Consent API.

= What does an A/B result measure? =
Routed visitors count assignments made by the campaign link. Results compare the first
attributed paid order per visitor and its net revenue after refunds. Revenue is shown
separately by currency.

= What happens to my data when I deactivate or delete the plugin? =
Settings and plugin-created content are retained. Wishlist items remain in the
shopper's browser storage until that storage is cleared. Deactivation stops plugin
features; deletion does not automatically remove settings or authored content.

== Screenshots ==

1. Start with built-in checks and improvement recommendations for your store.
2. Build a custom funnel with a landing page, base product and optional offers.
3. Choose an A/B test and review what to prepare and what shoppers see.
4. Compare routed visitors, first paid orders and net revenue by variant.

== Privacy ==

Local tracking is off by default. When enabled, CRO Buddy uses the site's statistics
consent integration before collecting local shopping events or assigning visitors to
live A/B tests. It stores pseudonymous identifiers and supported events in the site
database. Raw local event retention defaults to 30 days and can be set from 7 to 90
days.

Settings and checkout content are stored on the site. Wishlist selections stay in
the shopper's browser. WooCommerce cart sessions retain offer choices. Accepted
products, discounts and attribution may be stored with WooCommerce orders.

Recent-purchase proof reads processing/completed WooCommerce orders. Both this
feature and customer-name display are off by default. Merchants should review
their privacy obligations before enabling customer-name display. Review displays
use approved WooCommerce product reviews and offer an anonymous-author option.

== External services ==

Google Analytics is optional. Connecting an account uses Google OAuth and sends
credentials or tokens to Google's OAuth endpoints. Report requests send your
selected GA4 property and report filters to Google's Analytics APIs.

The separate setting to send supported events to Google is off by default. When
enabled, the shopper's browser loads the Google tag after statistics consent and
sends supported shopping events to your GA4 property. Events may include product
IDs, page paths, and purchase values, currencies and order references.

* Google Analytics terms: https://marketingplatform.google.com/about/analytics/terms/
* Google privacy policy: https://policies.google.com/privacy

== Development ==

The package includes readable PHP, JavaScript, and CSS source files; no JavaScript
build step is required to use the plugin.

== Copyright ==

CRO Buddy, Copyright (C) 2026 Sol J.
Distributed under the GNU General Public License, version 2 or later.

Listing screenshots use Purple product and pattern images by Automattic,
licensed CC0 1.0 Universal. Source and image credits:
https://themes.svn.wordpress.org/purple/1.1.0/readme.txt
https://creativecommons.org/publicdomain/zero/1.0/

== Changelog ==

= 0.13.0 =
* Add the CRO Buddy admin menu, store checks, shopper previews and operational reporting.
* Build custom checkout funnels and run landing-page, whole-funnel and offers-only A/B tests.
* Report attributed paid orders and refund-adjusted revenue by variant.
* Switch A/B setup tabs in place and load campaign results on demand.
* Add consent-aware local Insights, change history and optional GA4 reporting.


= 0.12.5 =
* Initial directory release of CRO Buddy for WooCommerce.
