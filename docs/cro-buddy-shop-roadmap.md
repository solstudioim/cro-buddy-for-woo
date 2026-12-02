# CRO Buddy Shop submission roadmap

**CRO Buddy Shop** is a free child theme for [Purple](https://wordpress.org/themes/purple/). It gives WooCommerce merchants a starting point for storefront, product, cart, and checkout presentation. [CRO Buddy for WooCommerce](https://wordpress.org/plugins/cro-buddy/) is an optional companion.

| Milestone | What to deliver | How to verify |
| --- | --- | --- |
| Prepare the child theme | Start from the legacy ConvertSell child theme. Set the display name to **CRO Buddy Shop**, use the `cro-buddy-shop` folder and text domain, and declare `Template: purple`. Review every template override against the current WordPress.org release of Purple. | A fresh WordPress site installs the child ZIP with the official Purple parent. Verify how existing ConvertSell users can transfer Site Editor customizations to the new slug and document a rollback. |
| Remove the legacy installer | Remove the GitHub ZIP installer, its admin action, and setup copy that refers to ConvertSell Toolkit. Link to the WordPress.org plugin as an optional companion in setup documentation. | The theme activates and renders the shop, product, cart, and checkout without CRO Buddy. Repeat the key journeys with CRO Buddy installed and active. |
| Prepare the directory package | Add the required theme headers, readme, GPL-compatible license and asset credits, a real theme screenshot, and installation instructions. Run Theme Check on the exact ZIP and review the Theme Directory requirements. | The ZIP contains only the child theme. Verify keyboard navigation, mobile layouts, the Site Editor, and checkout on the supported WordPress, PHP, WooCommerce, and Purple versions. |
| Submit and verify | Submit the reviewed ZIP to WordPress.org, follow the theme review ticket, and publish companion links after approval. | Install the public directory copy on a fresh site and check the parent dependency, starter storefront, cart, and checkout. |

The current ConvertSell child theme contains an installer for a legacy GitHub release ZIP. Removing that installer and verifying both configurations are release blockers.

[Theme Directory requirements](https://make.wordpress.org/themes/handbook/review/required/) · [Theme Team FAQ on optional plugins](https://make.wordpress.org/themes/handbook/faq/#can-i-recommend-plugins-with-tgmpa) · [Submit a theme](https://wordpress.org/themes/upload/)
