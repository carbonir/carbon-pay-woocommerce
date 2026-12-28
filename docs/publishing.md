# Publishing on WordPress.org

Slug: **`carbon-pay-for-woocommerce`** (derived from the plugin name «Carbon Pay for WooCommerce»; the directory rejects slugs that only contain "woocommerce"). The text domain and the folder inside the release zip already use it.

## Done in the code

- [x] All bundled assets are GPL-compatible: Vazirmatn (SIL OFL 1.1, `assets/fonts/OFL.txt`) and Phosphor Icons (MIT). The commercial Ravi fonts were removed.
- [x] English plugin header and `readme.txt`, with an **External services** section describing what is sent to Carbon, when, and where.
- [x] Text domain matches the slug.
- [x] [Plugin Check](https://wordpress.org/plugins/plugin-check/) passes on the release build with no errors or warnings.
- [x] Release zip excludes tests, dev tooling, docs and vendor (`.gitattributes` export-ignore).

To re-run Plugin Check after changes:

```bash
../carbon-test-shop/shop.sh wp plugin install plugin-check --activate
bin/build-zip.sh && unzip -o dist/carbon-pay-for-woocommerce-*.zip -d /tmp/cpw && \
  podman cp /tmp/cpw/carbon-pay-for-woocommerce carbon-shop-wp:/var/www/html/wp-content/cpw-check
../carbon-test-shop/shop.sh wp plugin check /var/www/html/wp-content/cpw-check
```

## Still to do (people, not code)

1. [x] **Privacy policy.** The External services section of `readme.txt` links the terms (`/fa/terms-and-conditions`) and their privacy article (`#art8`, «حریم خصوصی و امنیت داده‌ها»). If a reviewer asks for a standalone privacy policy (carbon.ir has none yet), publish one and replace the `#art8` link.
2. [x] **WordPress.org account.** [`carbonir`](https://profiles.wordpress.org/carbonir/) is in `Contributors:` in `readme.txt`. Submit the plugin and answer the review emails from this account.
3. **Persian interface strings.** Payer- and admin-facing text is written directly in Persian, not wrapped in `__()`. That is allowed, but reviewers may ask for English source strings with a Persian translation. If they do, wrap the strings with the `carbon-pay-for-woocommerce` text domain and move the Persian text into the fa_IR translation.
4. **Persian listing.** After approval, translate the readme on translate.wordpress.org using `docs/readme-fa.txt`, and the plugin header (name, description), so Persian wp-admin shows «افزونه پرداخت کربن برای ووکامرس» again.
5. [x] **Submit.** The plugin was approved on 2026-11-03. 1.1.0, the first version there, went live on 2026-12-25: https://wordpress.org/plugins/carbon-pay-for-woocommerce/.

## Releasing a version

Needs `svn` and the SVN password of the `carbonir` account (set it at https://profiles.wordpress.org/me/profile/edit/group/3/?screen=svn-password; it is not the login password).

```bash
VERSION=1.1.1
REPO=$PWD                                   # this repository
SVN=$HOME/carbon-pay-svn

bin/build-zip.sh                            # builds the committed code
svn checkout https://plugins.svn.wordpress.org/carbon-pay-for-woocommerce "$SVN"
rm -rf /tmp/cpw && unzip -q "dist/carbon-pay-for-woocommerce-$VERSION.zip" -d /tmp/cpw
rsync -a --delete /tmp/cpw/carbon-pay-for-woocommerce/ "$SVN/trunk/"
cp .wordpress-org/*.png "$SVN/assets/"      # banners, icons, screenshots: never in trunk/

cd "$SVN"
svn add --force trunk assets
svn status | sed -n 's/^! *//p' | while IFS= read -r f; do svn delete "$f"; done   # files this version removed
svn propset svn:mime-type image/png assets/*.png
svn copy trunk "tags/$VERSION"
svn status                                  # look before you commit
svn commit -m "Release $VERSION" --username carbonir
```

- `Version`, `CARBON_PAY_VERSION` and `Stable tag` must equal the tag name. WordPress.org serves the tag that `trunk/readme.txt` names.
- Never change a published tag. Release a new version instead.
- Exception: screenshots and `readme.txt` need no new version. Copy the images to `assets/` and `readme.txt` to both `trunk/` and `tags/<stable tag>/`, then commit.
- Then push the commit and tag `v$VERSION` to GitHub, and update the guide on carbon.ir/blog (download, size, SHA-256).
