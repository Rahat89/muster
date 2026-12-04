# Laravel and plain PHP checklist

Each line is a question to answer with a file and line.

## Who may do it

- **Every route that changes or reveals private data sits behind authentication** (the route file and its
  middleware groups), and then behind authorisation: a policy, a gate, or `authorize()` in the form
  request. Being signed in is not a permission.
- **The record belongs to the caller.** Route model binding fetches any id; the policy or a scoped query
  (`$user->orders()->findOrFail($id)`) is what stops one user reading another's record.
- **Admin routes** check a role or ability on the server, not only hide the link.
- **API tokens** have the abilities they need and no more; token checks are on the route, not assumed.
- **GraphQL:** each field and mutation has its own guard or policy; a list of allowed queries, if the
  project uses one, is enforced in production settings and tested there.

## Can the request be forged

- CSRF protection is on for every web route that changes data. Each route excluded from it has a reason
  and another check, such as a signed webhook.
- Webhooks verify the sender's signature over the raw body, with a constant-time compare.
- Signed URLs are used for links that act without a session, and they expire.

## Input

- **Validation** on every request that writes: a form request or `validate()`, with types, lengths and
  allowed values. Only validated data is used afterwards (`$request->validated()`), never `all()`.
- **Mass assignment:** models list `$fillable`. `$guarded = []` with `create($request->all())` lets a
  request set any column, including a role or an owner id.
- **Queries:** values go through bindings. Look hard at `DB::raw`, `whereRaw`, `orderByRaw`, `selectRaw`
  and any column or direction name that comes from a request: those are checked against a fixed list.
- **Never `unserialize()` on input;** watch for signed-but-not-encrypted cookies and cache or queue
  payloads that a user can influence.
- **Files:** uploads are validated by type and size, stored outside the web root or on a disk that does
  not run code, under a generated name. Downloads never build a path from request input.
- **Addresses to fetch** from input are checked against allowed hosts before an HTTP call.
- **Shell commands:** no request input in `exec`, `shell_exec`, `Process` strings; arguments are passed as
  an array or escaped.
- **Redirects** to a target from input are checked against the app's own hosts.

## Output

- Blade's `{{ }}` escapes; `{!! !!}` does not. Every `{!! !!}` is traced to a value that can never hold
  user input, or sanitised.
- JSON answers come from resources that list their fields. A model returned whole exposes every column
  that is not hidden.
- Error pages and API errors reveal no stack trace, query or path in production (`APP_DEBUG` off).

## Sessions, passwords and secrets

- Passwords are hashed with the framework's hasher. No home-made hashing, no reversible storage.
- Sign-in, password reset and verification endpoints are rate limited, and answer the same way whether or
  not the account exists.
- Reset and verification tokens are single use and expire.
- Session cookies are `secure`, `httpOnly` and `sameSite`.
- No secret in the repo: `.env` is ignored, `.env.example` holds names only, and config reads from the
  environment. `APP_KEY` is set and never committed.
- Logs hold no passwords, tokens, card data or full request bodies.

## Money and licences

- Amounts, prices, plan ids and discounts are decided on the server from its own data. A value from the
  client is only a choice among server-side options.
- A payment is trusted only after the provider confirms it to the server (a verified webhook or a
  server-side lookup), not because the browser returned to a success page.
- Each webhook event is handled once: an id is recorded and a repeat is ignored.
- Licence and entitlement checks run on the server for every protected action, and are tested as a free,
  a paid and a cancelled user.

## The app as a whole

- Migrations and commands that change or delete data are reviewed line by line, and have a way back.
- Queued jobs and scheduled commands do not trust the data they were given more than a request would.
- Dependencies are at versions without known advisories (`muster audit deps`).
