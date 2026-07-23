# Alibaba → WooCommerce Importer

Import products from Alibaba into a WooCommerce store in one click — title, price
(with markup), gallery images, and a full specifications table. Ships as two parts
that work together:

- **`chrome-extension/`** — a Chrome extension that scrapes the open Alibaba product
  page and sends the data to your site.
- **`wordpress-plugin/`** — a WordPress/WooCommerce plugin that exposes a secure REST
  endpoint, creates the product, downloads the images to your Media Library, and
  embeds them in the description.

## How it works

```
Alibaba product page  ->  Chrome extension (scrape)  ->  REST API  ->  WooCommerce product
```

1. The extension reads the product's title, price, gallery images, and key attributes.
2. It POSTs them to the plugin's endpoint (`/wp-json/alibaba-importer/v1/import`)
   authenticated with a per-site API key.
3. The plugin creates a WooCommerce product, applies your price markup, sideloads the
   images, and builds a specifications table.

## Features

- One-click import from any Alibaba product page
- Title, price, and full specifications table
- All gallery product images (filters out logos, icons, and badges)
- Price markup applied automatically (set once, e.g. x2.5)
- Images downloaded to your Media Library and embedded in the description
- Default category assignment
- Manual Import tab for products where auto-scrape isn't wanted
- Secure API-key authentication

## Installation

### WordPress plugin

1. In `wordpress-plugin/`, zip the `alibaba-importer` folder.
2. WordPress admin -> Plugins -> Add New -> Upload Plugin -> choose the zip -> Install -> Activate.
3. Go to WooCommerce -> Alibaba Importer -> Settings to set your price markup and default category.
4. Open the Chrome Extension tab and copy your API Key and site URL.

Requires WooCommerce 7.0+, WordPress 6.2+, PHP 7.4+.

### Chrome extension

1. Go to `chrome://extensions/` and turn on Developer mode (top right).
2. Click Load unpacked and select the `chrome-extension/` folder.
3. Open the extension's Settings and paste your WordPress site URL and API Key.
4. Click Connection Test to confirm it's linked.

## Usage

1. Open any product page on `alibaba.com`.
2. Click the extension's WP icon in the toolbar.
3. Review the auto-filled title, price, and images, then click Import.
4. The product appears in WooCommerce (as a draft by default — review, then publish).

## Known limitation

Alibaba lazy-loads each seller's custom "Description" block (extra marketing text and
images) inside obfuscated, per-product containers. That section is not captured
automatically — the gallery images and specifications table are. If you need the
seller's custom description, copy it into the product after import.

## License

MIT — see [LICENSE](LICENSE).

## Disclaimer

This is an independent tool and is not affiliated with, endorsed by, or sponsored by
Alibaba or WooCommerce/Automattic. You are responsible for ensuring you have the right
to list and resell any products you import and for complying with each marketplace's
and supplier's terms.
