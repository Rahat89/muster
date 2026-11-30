# WordPress checklist

For plugins and themes. Each line is a question to answer with a file and line, not a box to tick.

## Who may do it

- **Every REST route has a real `permission_callback`.** `__return_true` is right only for data that is
  public on purpose. `is_user_logged_in` is not a permission: a subscriber is signed in.
- **Every AJAX action checks a capability** with `current_user_can()` inside the handler. `wp_ajax_` only
  means "signed in". `wp_ajax_nopriv_` means "anyone on the internet".
- **Every `admin_post_` and `admin_init` handler checks a capability.** `admin_init` also runs for
  `admin-ajax.php` and `admin-post.php`, for any signed-in user and in some cases for visitors.
- **`is_admin()` is not a permission.** It says which screen is loading, not who is asking.
- **The record belongs to the caller.** A handler that takes an id checks the owner, or uses a capability
  for that object (`current_user_can('edit_post', $id)`).
- **Options and settings changes** need `manage_options` or a narrower capability the plugin defines.

## Can the request be forged

- **Every change is covered by a nonce**, checked on the server: `check_admin_referer()`,
  `check_ajax_referer()`, or `wp_verify_nonce()` with its result used. REST requests authenticated by
  cookie need the `X-WP-Nonce` header.
- A nonce is not a permission. It needs the capability check as well.

## Input

- **Database:** every query with a value in it uses `$wpdb->prepare()` with placeholders, or the
  `insert` / `update` / `delete` helpers. Table and column names taken from input are checked against a
  fixed list. `esc_sql()` alone is not enough for a value outside quotes. `LIKE` values use
  `$wpdb->esc_like()`.
- **Sanitise on the way in** with the function for the type: `sanitize_text_field`, `sanitize_email`,
  `sanitize_key`, `absint`, `wp_kses_post`. `wp_unslash()` first for superglobals.
- **Never `unserialize()` or `maybe_unserialize()` on input.** Use JSON.
- **File paths:** nothing from a request reaches `include`, `require`, `file_get_contents`, `fopen`,
  `unlink` or a download handler without being checked against a fixed list. Watch for `../`.
- **Uploads:** `wp_handle_upload()` with a list of allowed types; never the client's file name or type as
  given; nothing executable lands in a folder the web server runs.
- **Addresses to fetch:** `wp_safe_remote_get()` and friends for an address that comes from input, so the
  server cannot be pointed at internal hosts.
- **Redirects:** `wp_safe_redirect()` for a target that comes from input, followed by `exit`.

## Output

- **Escape late, for where it lands:** `esc_html`, `esc_attr`, `esc_url`, `esc_js`, `esc_textarea`,
  `wp_kses_post` for allowed HTML. Translated strings are escaped too (`esc_html__`).
- **Data passed to scripts** goes through `wp_localize_script`, `wp_add_inline_script` with
  `wp_json_encode`, or a REST call. Not by printing PHP values into a `<script>` by hand.
- **Shortcode attributes and block attributes are user input** from anyone who can write a post.
- **Stored values are escaped when printed**, even when they were sanitised when saved.

## Secrets and data

- No keys, tokens or passwords in code, in a committed config file, in an option that a REST route or
  `wp_localize_script` exposes, or in an error message.
- A REST or AJAX answer returns only the fields the caller may see. Check `rest_prepare` filters and
  `show_in_rest`.
- User lists, emails and order data are not reachable by a visitor or a subscriber.
- Debug output, `var_dump`, `error_log` of request data and verbose error pages are off in a release.

## The plugin as a whole

- Direct access to a PHP file does nothing: files that are not entry points start with an `ABSPATH` check.
- `uninstall.php` removes only this plugin's data.
- A licence, update or remote call verifies TLS and does not send more site data than it needs.
- A cron job, a webhook receiver and a CLI command each check who is calling, in their own way: a webhook
  verifies a signature, not just a secret in the address.
- Third-party code in the build is at a version without known advisories (`muster audit deps`).
