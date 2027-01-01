=== SelloCloud ===
Contributors: techsellocloud
Tags: woocommerce, shipping, courier, logistics, order-tracking
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to SelloCloud for live multi-courier rates, pincode serviceability & EDD checks, one-click AWB labels, and automated order tracking.

== Description ==

**SelloCloud** is a cloud-based shipping, courier aggregation, and fulfillment platform for eCommerce merchants. This official WooCommerce integration connects your store directly to your SelloCloud account so you can display live multi-courier rates at checkout, check pincode delivery timelines on product pages, book shipments with one-click PDF labels, and keep customers updated with automated order tracking.

Whether you ship from a single warehouse or multiple pickup hubs across India, SelloCloud automates your WooCommerce shipping workflow without requiring manual API key copy-paste.

= Key Features =

* **One-Click Store Onboarding:** Connect your existing SelloCloud account (Password or WhatsApp OTP) or register a free merchant account directly from **WooCommerce > SelloCloud** — REST authorization and store-scoped credentials are configured automatically.
* **Live Multi-Courier Checkout Rates:** Display real-time courier rates and Estimated Delivery Days (EDD) at Cart and Checkout. Choose either **Priority Engine** (one recommended courier) or **All Serviceable Couriers** (let shoppers pick their preferred carrier).
* **Flat Rate & Fallback Protection:** Keep **Realtime Rates** on for live API quotes, or uncheck it to apply a fixed **Flat Rate** charge. An optional fallback shipping fee protects checkout if the network is temporarily unreachable.
* **Multi-Warehouse Pickup Support:** Sync active dispatch warehouses from SelloCloud and choose a specific pickup warehouse per WooCommerce Shipping Zone (or auto-detect the nearest hub).
* **Product-Page Pincode & EDD Checker:** Add a fast 6-digit pincode availability, EDD, and payment-mode checker below Add to Cart or anywhere on your site with `[scwoo_pincode_checker]`.
* **Mixed-Cart Free Shipping & COD Controls:** Mark individual products as **Free Shipping via SelloCloud** (or assign a shipping class containing "free"). In mixed carts, free item weight is excluded so shoppers pay only for paid items. Optionally set store-wide free-shipping thresholds and hide Cash on Delivery (COD) on prepaid-only pincodes.
* **One-Click AWB Booking, Labels & Bulk Dispatch:** Ship individual orders from the SelloCloud Order Metabox or dispatch multiple orders via the **Ship via SelloCloud** bulk action in **WooCommerce > Orders**. Download printable PDF shipping labels or cancel shipments directly inside WordPress.
* **Automated Order Tracking:** Show AWB numbers, courier names, and live scan milestones inside customer Order Details, order emails, and the public `[scwoo_track_order]` shortcode page.
* **Modern WooCommerce Ready:** Compatible with **High-Performance Order Storage (HPOS)**, **Cart & Checkout Blocks**, and the **Product Block Editor**, built for fast, reliable checkout performance.

= How It Works — Complete Step-by-Step Flow =

1. **Install & Activate the Plugin**
   Upload and activate **SelloCloud** in WordPress. On activation, the plugin only initializes safe default options with **API Data Consent** turned off — your existing WooCommerce Shipping Zones are never altered or shadowed.

2. **Connect Your SelloCloud Account**
   Open **WooCommerce > SelloCloud** and click **Connect** (or **Sign Up** for a free SelloCloud account). Sign in using Password or WhatsApp OTP, select your client account if managing multiple accounts, and approve the WooCommerce REST authorization prompt. SelloCloud automatically verifies the link, stores your **Client Key**, and syncs active pickup warehouses.

3. **Configure App & Checkout Options**
   On **WooCommerce > SelloCloud**, confirm **API Data Consent** is enabled and choose your storefront preferences:
   * **Checkout Courier Display:** Recommended Single Courier (Priority Engine) or All Serviceable Couriers.
   * **Product Pincode & EDD:** Show the delivery checker widget on single product pages.
   * **Auto-Select SelloCloud Rate:** Pre-select SelloCloud when multiple shipping methods exist.
   * **Pincode COD Restriction:** Hide COD automatically if the destination pincode is prepaid-only.
   Click **Save Changes**.

4. **Set Up WooCommerce Shipping Zones**
   Click **Rates** (or open **WooCommerce > Settings > Shipping**), edit your desired Shipping Zone, and add **SelloCloud Live Shipping**. Inside its settings, choose whether **Realtime Rates** or **Flat Rate** applies, select your **Source / Pickup Warehouse**, configure an optional **Free Shipping Minimum Order Amount**, set **Default Minimum Item Weight (Grams)**, and set a **Fallback Shipping Fee**.

5. **Shopper Product-Page & Checkout Experience**
   * On product pages, shoppers enter a 6-digit pincode to see estimated delivery dates, courier fee estimates, and availability instantly.
   * At Cart and Checkout (Classic or Block Checkout), SelloCloud calculates live shipping charges based on origin warehouse, destination pincode, chargeable weight (excluding free-shipping products in mixed carts), and payment mode (COD or Prepaid).

6. **Order Fulfillment, AWB & PDF Shipping Labels**
   When an order arrives in **WooCommerce > Orders**, open the order's **SelloCloud** metabox and click **Ship via SelloCloud** (or select multiple orders and use the **Ship via SelloCloud** bulk action). SelloCloud assigns a courier AWB, enables one-click **PDF Label Download**, and supports shipment cancellation right from WP Admin.

7. **Live Customer Tracking**
   Once booked, tracking details appear automatically inside the customer's **My Account > Orders** detail view and order emails. You can also create a dedicated tracking page using the `[scwoo_track_order]` shortcode so buyers can look up live scan events by Order ID or AWB number.

8. **Revoking Consent or Clean Uninstall**
   Unchecking **API Data Consent** in **WooCommerce > SelloCloud** immediately pauses all external API calls and clears cached rate/warehouse pools. Enabling **Clean Uninstall** under **Advanced Settings** removes all plugin options and zone instance settings if you delete the plugin.

= Available Shortcodes =

* `[scwoo_pincode_checker]` — Embeds the 6-digit pincode serviceability and EDD checker widget anywhere on your site.
* `[scwoo_track_order]` — Embeds a public Order ID / AWB shipment tracking lookup form displaying live carrier scan milestones.

== External Services ==

This plugin connects your WooCommerce store to SelloCloud logistics services operated by SelloCloud only after you explicitly connect your store or enable **API Data Consent**.

1. **SelloCloud Shipping Rate & Serviceability Service**
   * **When data is sent:** Triggered when a customer enters/updates their shipping postcode on Cart/Checkout, or submits a pincode check in the Product Pincode Checker widget.
   * **Data sent:** Your store URL, destination pincode, optional pickup warehouse pincode, calculated package weight (grams), payment mode (COD or Prepaid), and cart/product amount.
   * **Purpose:** Returns courier serviceability, estimated delivery days, and shipping charges.

2. **SelloCloud Warehouse Sync Service**
   * **When data is sent:** Triggered when an administrator explicitly clicks **Sync** or **Verify** in **WooCommerce > SelloCloud**.
   * **Data sent:** Your store URL and secure store authentication.
   * **Purpose:** Retrieves the merchant's active pickup warehouse names and pincodes.

3. **SelloCloud Store Authorization & Verification Service**
   * **When data is sent:** Triggered when an administrator explicitly clicks **Connect** or **Verify**.
   * **Data sent:** Your store URL, optional SelloCloud Client Key, and standard WooCommerce REST authorization parameters approved by the store administrator.
   * **Purpose:** Links your WooCommerce store with your SelloCloud account to synchronize orders, issue store-scoped credentials, and push AWB tracking updates.

4. **SelloCloud Fulfillment, Label & Live Tracking Services**
   * **When data is sent:** Triggered explicitly when an administrator ships/cancels an order or downloads a shipping label PDF from **WooCommerce > Orders**, or when a buyer/admin loads shipment tracking scans.
   * **Data sent:** Your store URL, secure store authentication, WooCommerce Order ID / AWB number, and optional pickup warehouse pincode.
   * **Purpose:** Books shipments in SelloCloud, streams PDF shipping labels, cancels bookings, and displays carrier scan events on the store.

* SelloCloud Terms of Service: https://www.sellocloud.com/view/termsCondition
* SelloCloud Privacy Policy: https://www.sellocloud.com/view/privacyPolicy

== Installation ==

1. Upload the `sellocloud` directory to `/wp-content/plugins/` or upload `sellocloud.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **WooCommerce > SelloCloud**, click **Connect** to link your SelloCloud account (or **Sign Up** for free), and review your preferences under **App Configuration**.
4. Go to **WooCommerce > Settings > Shipping**, add **SelloCloud Live Shipping** to your desired Shipping Zones, and confirm **API Data Consent** is enabled under **WooCommerce > SelloCloud** to activate live rates.
5. *(Optional)* Add `[scwoo_pincode_checker]` to custom product templates or `[scwoo_track_order]` to a dedicated Order Tracking page.

== Frequently Asked Questions ==

= Do I need a SelloCloud account to use this plugin? =
Yes, live courier rates, warehouse sync, and order AWB fulfillment require an active SelloCloud merchant account. The plugin itself has no locked features, trials, or paid add-ons.

= Does activating the plugin overwrite my existing shipping zones? =
No. On activation, SelloCloud leaves all existing WooCommerce Shipping Zones untouched and keeps external API calls disabled until you explicitly connect or check **API Data Consent**.

= How does mixed-cart Free Shipping work? =
If a shopper buys both a Free Shipping product and a paid-shipping product in the same order, SelloCloud excludes the free item's weight when calculating the checkout rate so the shopper pays shipping strictly for the non-free item(s).

= Does this plugin support WooCommerce HPOS (High-Performance Order Storage)? =
Yes. All order metadata, shipping item metadata, bulk actions, and admin order tracking metaboxes use official WooCommerce CRUD methods and declare full HPOS compatibility.

= Can customers check delivery availability before checkout? =
Yes. Enable **Product Pincode & EDD** in **WooCommerce > SelloCloud** or embed `[scwoo_pincode_checker]` anywhere on your site.

= How can customers track shipped orders? =
Once SelloCloud assigns an AWB number and pushes tracking updates to WooCommerce, the AWB card and tracking link appear automatically in the customer's Order Details page and order completion email, as well as via `[scwoo_track_order]`.

= What happens if I uncheck API Data Consent? =
All outbound requests to SelloCloud stop immediately and cached rate/warehouse pools are cleared.

== Screenshots ==

1. WooCommerce > SelloCloud account connection and compact app configuration screen.
2. WooCommerce Shipping Zone configuration with Realtime Rates, Flat Rate, Pickup Warehouse, Free Shipping threshold, and Fallback options.
3. Product Page Pincode & EDD Checker widget and product-level Free Shipping setting.
4. Checkout displaying live courier rates and Customer Order Details showing AWB tracking timeline.

== Changelog ==

= 1.0.0 =
* Initial WordPress.org release of SelloCloud for WooCommerce.
* Added 1-click SelloCloud onboarding, WooCommerce REST authorization, and connection verifier in WP Admin.
* Added live checkout shipping rates with Priority Mode, All Available Couriers Mode, Flat Rate toggle, and Fallback Fee protection.
* Added Product-Page Pincode Serviceability & EDD Checker (`[scwoo_pincode_checker]`) for instant delivery checks.
* Added Order Tracking display, Admin Order Metabox, bulk shipping action, PDF label download, cancellation, and `[scwoo_track_order]` shortcode.
* Added Product-level Free Shipping with mixed-cart weight exclusion, store-wide threshold, and pincode COD restriction support.
* Compatible with HPOS, Checkout Blocks, and WordPress.org privacy and security standards.
