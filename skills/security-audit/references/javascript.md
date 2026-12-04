# JavaScript and TypeScript checklist

For browser code, and for Node services where marked. Each line is a question to answer with a file and
line.

## HTML and script injection

- **Nothing a user can influence is written as HTML:** `innerHTML`, `outerHTML`, `insertAdjacentHTML`,
  `document.write`, React's `dangerouslySetInnerHTML`, Vue's `v-html`, Svelte's `{@html}`. Text goes in as
  text. Where HTML is wanted, it is sanitised with an allow-list first, on the server or with a known
  sanitiser.
- **Stored data is user input.** A note, a name, a title from the API was typed by someone.
- **Address values:** an `href` or `src` built from data is checked for its scheme, so `javascript:` and
  `data:` cannot get in.
- **No string is run as code:** `eval`, `new Function`, `setTimeout` or `setInterval` with a string.
- **Templates on the server** escape by default, and each raw output is traced.

## Messages between windows

- A `message` handler checks `event.origin` against the exact origins it expects before it uses
  `event.data`, and treats the data as untrusted after that.
- `postMessage` is sent to a named origin, not `*`, when the data is private.

## Credentials and private data

- **A session credential is not kept in `localStorage` or `sessionStorage`.** Any script on the page can
  read them. It belongs in an `httpOnly`, `secure`, `sameSite` cookie set by the server.
- **No secret is in the bundle.** Anything shipped to the browser is public: an API key that must stay
  private is used from the server. Check build-time environment variables that are exposed to the client.
- **No private data in addresses**, in logs, in analytics events or in error reports.
- Source maps for a private codebase are not published by accident.

## Requests

- Requests that change data carry the CSRF token or nonce the server expects.
- The client never decides a permission, a price or a user id that the server then trusts. Hiding a
  button is not a check: the server refuses the request.
- Calls to another origin are to a fixed list. A fetch to an address taken from user input is checked.
- `Access-Control-Allow-Origin` on the server is a list of origins, not `*`, for anything that uses
  cookies or returns private data.

## Third-party code

- Dependencies are at versions without known advisories (`muster audit deps`), and the lock file is
  committed.
- A script loaded from another host is pinned (an exact version, and an integrity hash where the host
  supports it). A content security policy limits where scripts may come from.
- Install scripts of new dependencies are looked at before they are added.

## Node services

- Input is validated at the edge with a schema; types from TypeScript do not check anything at run time.
- No request input reaches `child_process` commands, `require` or `import` paths, file paths, or a query
  built as a string. Queries use parameters.
- Paths built from input are resolved and checked to stay inside the allowed folder.
- Object merges and query parsers cannot be used to set `__proto__` or `constructor`.
- Regular expressions run on user input are checked for runaway backtracking, and requests have size and
  time limits.
- Errors sent to the client hold no stack trace. Secrets come from the environment, never from the repo.
- The service does not run as root, and its container or process has only the access it needs.
