# CRO Buddy Shop submission roadmap

**CRO Buddy Shop** is a free child theme for [Purple](https://wordpress.org/themes/purple/). It gives WooCommerce merchants a starting point for storefront, product, cart, and checkout presentation. [CRO Buddy for WooCommerce](https://wordpress.org/plugins/cro-buddy/) is an optional companion.

## Source and releases

Keep the plugin and theme in the [CRO Buddy for Woo repository](https://github.com/solstudioim/cro-buddy-for-woo) as sibling packages. Each has its own version, changelog, ZIP, and release tag.

| Package | GitHub source | WordPress.org release |
| --- | --- | --- |
| CRO Buddy for WooCommerce | `cro-buddy/` and `plugin/v<version>` tags | Sync only the plugin files to Plugin Directory SVN. Keep the main plugin header and `Stable tag` aligned with the version tag. |
| CRO Buddy Shop | `cro-buddy-shop/` and `theme/v<version>` tags | Submit a theme-only ZIP for review. Release updates independently using the version in `style.css` and the Theme Directory ZIP or theme SVN workflow. |

Build each ZIP from its package directory. Changes to one package can trigger shared compatibility checks, and publishing is a separate action for each package.

## Theme Directory submission

| Milestone | What to deliver | How to verify |
| --- | --- | --- |
| Build the first child theme | Create **CRO Buddy Shop** in the `cro-buddy-shop` folder with its own text domain and `Template: purple`. Start with the official Purple parent and add only the storefront styles, patterns, and template overrides the design needs. | A fresh WordPress site installs the child ZIP with the official Purple parent. Check that overridden templates still work in the Site Editor. |
| Verify the optional pairing | Link to CRO Buddy’s WordPress.org listing from the setup documentation. Keep the conversion features in the plugin. | The theme activates and renders the shop, product, cart, and checkout with Purple and WooCommerce. Repeat the key journeys with CRO Buddy active, including sticky Add to cart on a mobile product page and custom checkout content. |
| Prepare the directory package | Add the required theme headers, readme, GPL-compatible license and asset credits, a real theme screenshot, and installation instructions. Run Theme Check on the exact ZIP and review the Theme Directory requirements. | The ZIP contains only the child theme. Verify keyboard navigation, mobile layouts, the Site Editor, and checkout on the supported WordPress, PHP, WooCommerce, and Purple versions. |
| Submit and verify | Submit the reviewed ZIP to WordPress.org, follow the theme review ticket, and publish companion links after approval. | Install the public directory copy on a fresh site and check the parent dependency, starter storefront, cart, and checkout. |

[Plugin SVN handbook](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/) · [Theme update handbook](https://developer.wordpress.org/themes/releasing-your-theme/updating-your-theme/) · [Theme Directory requirements](https://make.wordpress.org/themes/handbook/review/required/) · [Theme Team FAQ on optional plugins](https://make.wordpress.org/themes/handbook/faq/#can-i-recommend-plugins-with-tgmpa) · [Submit a theme](https://wordpress.org/themes/upload/)
