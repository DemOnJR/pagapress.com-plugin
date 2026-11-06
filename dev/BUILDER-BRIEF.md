# Brief for module builders (read fully before writing code)

You are building one or more modules of **PagaPress**, a WooCommerce plugin at `D:\Desktop\Wordpress\pagapress\`.

1. Read first: `SPEC.md` (principles P1–P10 and contracts are binding), every file in `includes/` (Plugin, Settings, Install, Templates, Context, Ajax, Events, Assets, Modules/ModuleInterface + AbstractModule, Admin/Admin + Fields), `assets/js/core/pagapress.js`, `assets/css/core/pagapress.css`, `tests/bootstrap.php`, `tests/unit/SettingsTest.php`.
   Background on WHY (user complaints you are fixing): `D:\Desktop\Wordpress\checkoutwc-research\research\00-SYNTHESIS.md`.
2. **Write only inside your own paths**: `includes/Modules/<YourModule>/`, `assets/js/<id>/`, `assets/css/<id>/`, `templates/<id>/`, `tests/unit/<YourModule>*Test.php`, and `docs/modules/<id>.md` (user + developer doc for your module, list every hook you expose). Never edit core files or other modules. If you need a core change, describe it precisely in your final report instead (the lead will apply it). Never touch `D:\Desktop\Wordpress\translate-plugin\`.
3. Each module = class `PagaPress\Modules\<Folder>\Module` extending `PagaPress\Modules\AbstractModule` (file `includes/Modules/<Folder>/Module.php`); it is already listed in `Plugin::module_classes()`. Put pure logic (rules, calculations, formatting, parsing) in separate classes with **no WordPress calls** (or only ones stubbed in tests/bootstrap.php — you may NOT edit bootstrap; inject dependencies instead) and cover them with unit tests in `tests/unit/`.
4. Quality bar — production WordPress code:
   - Escape all output, sanitize all input, nonces (`PagaPress\Ajax::verify()` for front endpoints; `check_admin_referer` / REST permission `manage_woocommerce` for admin), capability checks, `$wpdb->prepare`, i18n with text domain `pagapress`.
   - HPOS-safe: orders only through `wc_get_order()` / `$order->get_meta()/update_meta_data()/save()`.
   - **P1 compatibility-first**: never `remove_all_actions`, never unhook others, never replace Woo's checkout submit (`wc-ajax=checkout`), keep all standard Woo hooks firing. Cart changes use `WC()->cart` APIs, then the JS calls `PagaPress.refreshCheckout()`.
   - Block checkout: use `pagapress_store_api_update` action (fired by core's Store API callback, see Ajax.php) for cart changes from the Checkout block; JS `PagaPress.refreshCheckout({action:'...', ...})`. Use `PagaPress\Context::is_block_checkout()`.
   - Accessibility (WCAG 2.2 AA): real labels, `aria-live` via `PagaPress.announce()`, dialogs with `role="dialog" aria-modal="true"` + `PagaPress.trapFocus()` + Esc to close, visible focus, 44px targets, reduced motion.
   - Performance: enqueue only on pages that need it (`PagaPress\Context::page_type()`), vanilla JS (jQuery only to listen to Woo's own jQuery events), no autoloaded large options, indexes on custom tables.
   - Track events with `PagaPress\Events::track()` (names in SPEC §2); store attribution in order meta (SPEC §2).
   - Templates via `PagaPress\Templates::render('<id>/<name>', $vars)` so themes can override.
   - Expose `pagapress_<id>_*` filters/actions at sensible extension points.
5. Verify (no local PHP; use Docker, images already pulled):
   `MSYS_NO_PATHCONV=1 docker run --rm -v "D:/Desktop/Wordpress/pagapress:/app" -w /app wordpress:cli-php8.3 sh -c 'for f in $(find includes templates tests -name "*.php"); do php -l $f | grep -v "No syntax"; done; php tests/run.php'`
   Also `node --check` every JS file you write. All must pass.
   A live WP+Woo stack may be running at http://127.0.0.1:8089 (compose project `pagapress-dev`, in `dev/`); you may use `docker compose -f D:/Desktop/Wordpress/pagapress/dev/docker-compose.yml exec -T cli wp ...` to smoke-test (e.g. `wp eval`), but do not reinstall or reconfigure the stack, and other builders share it.
6. Final report (≤ 25 lines): files written, features done, hooks exposed, what is NOT done / known limitations, any core changes you need.
