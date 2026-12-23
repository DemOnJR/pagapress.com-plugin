# Paga public demo (demo.pagapress.com)

A WordPress Playground demo: the page at demo.pagapress.com frames playground.wordpress.net, which runs a private,
throwaway WordPress in each visitor's browser from `blueprint.json`. Nothing reaches our servers but requests for
these static files, and closing the tab resets the site. Visitors are logged in as admin of their own copy; the
blueprint sets DISALLOW_FILE_MODS / DISALLOW_FILE_EDIT and the mu-plugin hides installs, import/export and sends no mail.

| File | What |
|---|---|
| `blueprint.json` | the Playground steps: install WooCommerce from wordpress.org and the zip, write the mu-plugin, run the seed |
| `pagapress-demo.php` | the must-use plugin: `pagapress_demo_seed()` (the demo content and settings, run once) and the demo frame (notice, badge, hidden menus) |
| `products/` | the product pictures, drawn by `products/make.mjs` |
| `screenshots/` | the pictures of the WordPress.org page and the website: `run.sh` fills a throwaway shop and photographs it, `publish.py` makes the files |
| `index.html`, `demo.css` | the page at demo.pagapress.com |
| `nginx.conf`, `Dockerfile`, `Dockerfile.dockerignore` | the image: builds the release zip from this repo, serves it with the files above (CORS for Playground) |

Never in the release zip (`.distignore` lists `demo/`).

**Change the demo:** edit these files, merge to `main`, then on the VPS as root:

    git -C /root/src-pagapress-plugin pull --ff-only && /root/infra/apps/pagapress/deploy.sh demo

The same command ships a **new plugin version** to the demo (the zip is built from `main` inside the image). The
infra side (pod, hostname) is `apps/pagapress/` in DemOnJR/infra. To try a seed change before shipping it, run it on the
dev WordPress (`wp eval 'pagapress_demo_seed();'` after copying the file to its mu-plugins; infra README "Dev WordPress").
