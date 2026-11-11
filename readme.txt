=== KO – WooCommerce State Restrictions ===
Contributors: KO
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.6.6.19
Requires Plugins: woocommerce

A custom state-restrictions plugin with Buy With Prime support.

== Description ==
This plugin restricts standard WooCommerce purchasing flows (Add to Cart, Cart, Checkout) based on the customer's selected state. It also supports Buy With Prime (BWP) at the variation level, allowing Prime-eligible variations to show the BWP module even when the customer selects "Other".

== Prime Eligibility ==
Prime eligibility is controlled at the variation level (recommended), and is also available for simple products.

== Changelog ==
= 1.6.6.19 =
* Remove Mississippi from the approved states for direct website purchases.

= 1.6.6.13 =
* Fix: JavaScript error (setClasses undefined) that could break product-page logic.
