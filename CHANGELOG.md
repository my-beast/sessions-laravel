# Changelog

## 0.2.0 - 2026-12-02

Nothing changes until one of the new lines is written.

- `MYBEAST_SESSIONS_RECEIVE=true` adds a route that takes the pages' recordings at this app's own address
  (`mybeast/sessions/v1/parts/{recording}`) and answers the recorder as My Beast does. `clientConfig()` then gives
  the page this app's address. A visitor's address no longer reaches My Beast.
- `MYBEAST_SESSIONS_RECORD_DISK` names the disk every chunk is kept on, as it came, before anything is sent.
- `MYBEAST_SESSIONS_SENDS` says what leaves the server: `full`, `no_person` (masked recordings signed as nobody's but
  their own) or `nothing` (no call to My Beast at all). Under anything but `full` the journey's steps aren't sent,
  and without receiving the pages get no config.
- `mybeast:sessions-forward`, every minute while receiving is on, passes the chunks on in the order they came and
  keeps back what My Beast will never take.
- `eraseSubject()` and `eraseAccount()` remove the recordings from the record disk too.
- README: "Receive at your own address".

This changes by itself with the update:

- **Only My Beast's own answer is a yes.** A redirect is never followed, and an answer that is not the service's
  (a page of something in front of it: a gate, a captive portal, a host's "moved" page) takes nothing: journey
  steps wait in their spool, and the log says what answered. Until now such an answer with a 200 emptied the spool.
  `objectionLifted()` is confirmed by the service's 204 alone.
- **With the line to My Beast cut, a page view no longer waits for it.** After a send of journey steps that was not
  taken, no request or job tries again for a minute; the scheduler's `mybeast:sessions-flush` still tries every
  minute. Until now every page view of a signed-in person held a PHP worker for three seconds while the service
  was away.

## 0.1.2 - 2026-11-17

- The README says where each `.env` value comes from (Secrets → the environment → Download .env; a key made by hand
  on the project's Settings → Keys) and which environment a copy of the app sets. It shows `clientConfig()` handed to
  the page in a Blade layout, the page's origin listed on the project, the yes asked for by your app (a migration and
  a route of yours), and a route of yours for a fresh token when a page stays open longer than its token.
- The schemas' copy follows the service's contract: a chunk's upload carries the browser's clock (`sent`), and a
  `press` is named by what its control says to the person - for a checkbox, a radio or a select its label's words,
  never its value - and a press on a label is told once.

## 0.1.1 - 2026-11-01

- A signed-in person's visit to a page without the `auth` middleware is their journey step. Nothing had loaded the
  user when the step was made, so the visit was taken for a guest's and not kept. The id now comes from the session,
  still without a lookup. Such a step has no `subject_since`: only a loaded user tells when they joined.
- `mybeast:sessions-flows`' and `mybeast:sessions-flush`'s descriptions name My Beast Sessions, not an old host.

## 0.1.0 - 2026-11-01

The first release.
