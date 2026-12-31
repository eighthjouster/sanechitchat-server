# The SaneChitChat community API

This is the API the SaneChitChat apps use to talk to a community server. It
is documented so that anyone can write a client of their own. It describes
API version 1 (`apiVersion` in `GET /info`).

## Basics

- **Address.** A community's address is the folder the server is installed
  in, for example `https://example.org/ourclub`. Every route below is under
  `api.php`: `GET /info` is `GET https://example.org/ourclub/api.php/info`.
  On a host that does not pass path info to PHP, the route can go in a query
  parameter instead: `api.php?r=/info`.
- **JSON.** Request bodies and answers are JSON, UTF-8
  (`application/json; charset=utf-8`). A request body may be at most 2 MB.
- **Signing in.** `POST /register` and `POST /login` answer with a `token`.
  Send it on every other route as `Authorization: Bearer <token>`.
- **Errors** are `{"error": "<code>", "message": "<text>"}` with a matching
  HTTP status. Act on the code; the message is for logs and may change.
- **Times** are ISO 8601 in UTC with microseconds:
  `2026-10-14T12:00:00.000000Z`. A time you send (`sentAt`, `updatedAt`) must
  be ISO 8601 with `Z` or an explicit offset; anything else is ignored and
  the server's own time is used.
- **Ids** (`msgId`, `channelId`, `userId`) are lower-case letters, digits and
  hyphens, at most 36 characters. The apps use lower-case UUIDs. The client
  chooses the id of each message it sends.
- **Names.** People's names are 1 to 40 characters, channel names 1 to 80,
  the community's name 1 to 60. Leading and trailing spaces are trimmed.
  Control characters, bidirectional controls and names with nothing visible
  are refused (`400 bad_name`). Names are unique ignoring case and accents.
- **PINs** are 4 to 8 digits (the apps use 4). Channel **passcodes** are 4 to
  8 digits.
- **Moderator passwords.** The moderator may sign in with a password instead
  of a PIN, never both; members always have PINs. A password is at least 8
  characters and at most 72 bytes (UTF-8), taken exactly as typed (spaces at
  either end and emoji are part of it), with no line breaks or other control
  characters (`400 bad_password_shape`, whose message says which: "Use at
  least 8 characters.", "That password is too long.", "Passwords can't
  contain line breaks." or "That password has a character that can't be
  used.").
- **A password the host requires.** With `moderator_sign_in` set to
  `'password'`, a moderator who still has a PIN signs in with it, and the
  `me` object says `"mustChoosePassword": true`. Until they set a password
  with `POST /me/password`, every other route answers
  `403 password_needed`; `POST /logout` still works. Wherever a route below takes `{"pin"}` to prove
  who the caller is, it takes `{"password"}` instead; sending both is
  `400 bad_request`.
- **Roles.** Every community has exactly one moderator. Everyone else is a
  member. A member reads and writes only in channels the moderator approved
  them in.
- **Retention.** The server never serves a message, picture or reaction
  older than 24 hours, and deletes them. A client keeps its own history.
- **CORS.** No CORS headers are sent unless the request's `Origin` is listed
  in the server's `config.php` (`cors_origins`), so a browser client on
  another origin needs the host to list it. Native apps are not affected.

### Codes any route may answer

| Status and code | Meaning |
|---|---|
| `400 bad_json` | The body is not JSON. |
| `401 unauthorized` | No token, or a token that no longer works (signed out, PIN changed elsewhere, removed, or unused for 90 days). Sign in again. |
| `403 not_moderator` | A moderator route, called by a member. |
| `404 not_found` | Unknown route, wrong method, or an id that names nothing. |
| `410 community_deleted` | The moderator deleted the community. Every route answers this from then on. |
| `413 too_large` | The body is over 2 MB, or a text or picture is over its limit. |
| `423 locked` | Too many wrong tries; see Limits. |
| `429 slow_down` | Too many posts, reactions or reports; see Limits. |
| `500 server_error`, `503 not_installed`, `503 schema_outdated` | The server has a problem. Try again later. |

## The usual flow

1. `GET /info` to check the address and show the community's name.
2. `POST /register` (new person) or `POST /login`. Keep the `token`.
3. `POST /channels/join` with a channel's name and passcode. The request
   waits (`pending`) until the moderator approves it.
4. Poll `GET /sync?since=<cursor>`, starting from `since=0`. Each answer
   carries the channels, new messages and reactions, and the next `cursor`.
5. `POST /messages` and `PUT /reactions/{msgId}` to write.

## Community

### `GET /info` (anyone)

```json
{"communityId": "…", "communityName": "Our club", "moderatorName": "Ann", "apiVersion": 1,
 "moderatorSignIn": "pin", "moderatorPasswordRequired": false,
 "moderatorPasswordManaged": false, "moderatorHandover": true}
```

`communityId` never changes for a community; use it to tell whether an
address is a different community.

- `moderatorSignIn`: what the moderator signs in with, `pin` or `password`.
- `moderatorPasswordRequired`: the host requires the moderator to use a
  password; `POST /me/pin` is refused for the moderator.
- `moderatorPasswordManaged`: the host checks the moderator's password
  itself; it cannot be changed through this API (`moderatorSignIn` is then
  always `password`).
- `moderatorHandover`: whether the moderator may hand moderation to someone
  else.

## Accounts

### `POST /register` (anyone)

Body: `{"username": "Ben", "pin": "4826"}`. Answer:

```json
{"token": "…", "me": {…}, "failedSince": 0}
```

`409 name_taken`, `400 bad_name`, `400 bad_pin_shape`, `423 locked`.

### `POST /names/check` (anyone)

Body: `{"username": "Ben"}`. Answers `{"available": true}` when the name
could be registered now, otherwise `409 name_taken` or `400 bad_name`.

### `POST /login` (anyone)

Body: `{"username": "Ben", "pin": "4826"}`, or for a moderator with a
password `{"username": "Ann", "password": "…"}`. Same answer as register.
Wrong passwords count exactly as wrong PINs do.
`failedSince` is the number of wrong PINs tried on this account since its
previous sign-in, so the owner can be told that someone has been guessing.
`401 bad_credentials` (wrong name or PIN, the same for both), `423 locked`.

### The `me` object

Sent by register, login and every `/sync`:

```json
{"userId": "…", "username": "Ben", "isModerator": false, "mustChoosePin": false,
 "secretKind": "pin", "mustChoosePassword": false, "failedSince": 0,
 "failedPinChanges": 0, "failedTotal": 0, "nameWaitSeconds": 0}
```

- `secretKind`: what this person signs in with, `pin` or `password` (only
  the moderator can have a password).
- `mustChoosePassword`: the host requires a password and this moderator has a
  PIN. Ask for a password (`POST /me/password`, with the PIN as `current`)
  before anything else: every other route answers `403 password_needed`.

- `mustChoosePin`: the moderator reset this person's PIN. Ask them to choose
  a new one (`POST /me/pin`) or keep it (`POST /me/keep-pin`).
- `failedSince`: wrong PINs tried on this account that nobody has
  acknowledged yet. `failedPinChanges`: the part of those made through this
  session or from this address, which this client cannot acknowledge.
  `failedTotal`: every wrong PIN this account has ever had.
- `nameWaitSeconds`: seconds until this person may change their name again,
  0 when they may now.

### `POST /logout` (member)

Ends this session. `{"ok": true}`.

### `POST /me/pin` (member)

Body: `{"oldPin": "4826", "newPin": "7391"}`. Changes the PIN and signs out
every other session of this person. `403 bad_pin`, `400 bad_pin_shape`,
`423 locked`. For the moderator, `oldPin` may be their password; the new PIN then replaces the password. For the moderator only:
`403 password_required` when the host requires a password,
`403 password_managed` when the host checks it.

### `POST /me/password` (moderator)

Body: `{"current": "4826", "newPassword": "…"}`, where `current` is the
present PIN or password. The moderator signs in with this password from now
on, and every other session is signed out. Wrong `current` values count as
wrong PINs do. `403 bad_pin`, `400 bad_password_shape`, `423 locked`,
`403 password_managed` (the host checks the password), `403 moderator_only`
for a member.

### `POST /me/keep-pin` (member)

Keeps a PIN the moderator set, and clears `mustChoosePin`.

### `POST /me/name` (member)

Body: `{"username": "Benjamin"}`. Answers `{"username": "Benjamin"}`. After a
change, a member waits 3 days before changing again (`409 name_wait`), and
nobody else can take the old name during that time. `409 same_name`,
`409 name_taken`, `400 bad_name`.

### `POST /me/failed-seen` (member)

Body: `{"total": 3}`, the `failedTotal` the client last showed. Marks wrong
PINs up to that total as seen. `400 bad_count`.

### `POST /me/delete` (member)

Body: `{"pin": "4826"}`. Deletes the caller's account for good, with their
messages, pictures and reactions on the server. Copies other people already
received stay on their devices. `403 bad_pin`, `423 locked`,
`409 moderator_deletes_community` for the moderator (who deletes the
community or hands moderation over first).

## Channels

A membership has a state: `pending` (asked to join), `approved`, `kicked`
(taken out by the moderator) or `left`.

### `POST /channels/join` (member)

Body: `{"channelName": "Garden Club", "passcode": "2468"}`. Answer:

```json
{"channelId": "…", "name": "Garden Club", "myState": "pending", "color": 2}
```

A wrong name and a wrong passcode both answer `403 no_match`. `423 locked`
after five wrong tries. The moderator joins with the name alone and is
approved at once.

### `POST /channels/{channelId}/leave` (member)

`{"ok": true}`.

### `GET /channels/search?q=gar` (member)

`{"names": ["Garden Club"]}`: up to 5 channel names containing `q` (2 to 80
characters), never ones the caller is already in or waiting for.

## Reading: `GET /sync?since=N` (member)

One request per poll. Start with `since=0`, then send the `cursor` of the
last answer.

```json
{
  "cursor": 1042, "more": false, "reset": false,
  "me": {…},
  "poll": {"activeChatSeconds": 4, "channelListSeconds": 15},
  "channels": [{"channelId": "…", "name": "Garden Club", "myState": "approved",
                "approvedAt": "2026-10-14T12:00:00.000000Z", "color": 2}],
  "messages": [{…}],
  "reactions": [{…}],
  "removedUserIds": [{"id": "…", "removed_seq": 1040}],
  "removedMessages": [{"id": "…", "removed_seq": 1041}],
  "wipedUserIds": [{"id": "…", "removed_seq": 1040}]
}
```

- `channels` is the caller's whole current list, on every page. `color` is
  the channel icon's color, a number 0 to 27.
- `messages` and `reactions` are those newer than `since`, in channels the
  caller is approved in, received after their approval and within the last
  24 hours.
- **Paging.** A page holds at most 100 messages, 2,000 reactions and about
  1 MB. When there is more, `more` is `true`: ask again from `cursor`.
- `poll` says how often the moderator wants clients to poll: every
  `activeChatSeconds` while a chat is open, every `channelListSeconds`
  otherwise.
- `removedUserIds`: people the moderator removed from the community. Mark
  what they wrote as coming from a removed person.
- `removedMessages`: messages the moderator removed. Delete them from the
  client's history, and blank quotes of them.
- `wipedUserIds`: people removed together with everything they wrote. Delete
  every message of theirs the client holds.
- `reset` is `true` when `since` was beyond the server's own counter (the
  database was restored from an older copy). The page is then answered as
  from `since=0`; start over from it.

A message:

```json
{"msgId": "…", "channelId": "…", "userId": "…", "senderName": "Tom",
 "senderCreatedAt": "2026-07-01T09:00:00.000000Z",
 "sentAt": "2026-10-14T12:00:00.000000Z", "kind": "text", "body": "Hello",
 "quote": null, "thumb": null, "hasImage": false}
```

- `kind` is `text`, `image` or `reply`.
- `quote`, for a reply:
  `{"msgId": "…", "sender": "Priya", "snippet": "They look wonderful!", "isImage": false}`.
- `thumb`, for an image: a small JPEG as base64. When `hasImage` is true, the
  full picture is at `GET /messages/{msgId}/image`.
- `senderCreatedAt` is when the sender's account was made.

A reaction:

```json
{"msgId": "…", "userId": "…", "reactorName": "Ana", "slug": "heart",
 "updatedAt": "2026-10-14T12:01:00.000000Z"}
```

## Writing

### `POST /messages` (approved member)

```json
{"msgId": "…", "channelId": "…", "sentAt": "2026-10-14T12:00:00Z",
 "kind": "text", "body": "Hello"}
```

- `body`: at most 4,000 characters. A `text` or `reply` needs visible text;
  an image's `body` is its caption and may be empty.
- A `reply` adds `quote`: `{"msgId", "sender", "snippet", "isImage"}`. The
  snippet is cut to 512 characters.
- An `image` adds `image` (the picture, a JPEG as base64, at most 410,000
  characters and 2,560 pixels a side) and `thumb` (a small JPEG as base64, at
  most 14,000 characters and 256 pixels a side). The apps send at most 1,280
  and 96 pixels. The server removes metadata (EXIF and the like) from both.

Answer: `{"msgId": "…", "duplicate": false}`. Sending a known `msgId` again
answers `duplicate: true` and stores nothing, so a client may safely repeat
a send whose answer it did not get.

`400 bad_message`, `400 bad_image`, `400 bad_quote`, `403 not_a_member`,
`413 too_large`, `429 slow_down`.

### `GET /messages/{msgId}/image` (approved member)

The picture, as `image/jpeg`. `404 expired` after 24 hours or when there is
none.

### `PUT /reactions/{msgId}` (approved member)

Body: `{"slug": "heart", "updatedAt": "2026-10-14T12:01:00Z"}`. One reaction
per person per message. The slugs are `up`, `heart`, `joy`, `wow`, `sad` and
`pray`; `none` takes the reaction back. The newer `updatedAt` wins.
`400 bad_slug`, `403 not_a_member`, `429 slow_down`.

## Reporting

### `POST /reports` (approved member)

Body: `{"msgId": "…", "channelId": "…", "note": "Advertising"}`. Reports a
message to the moderator, with an optional note of at most 500 characters.
The server keeps a copy of the message for the moderator. The reported
person is not told.

For a message older than 24 hours the server no longer has it and answers
`409 local_copy_needed`. Send the client's own copy as
`localCopy: {kind, body, senderName, senderId?, sentAt, quote?, thumb?, image?}`,
under the same limits as `POST /messages`.

`409 own_message`, `409 already_reported`, `403 moderator_cannot_report`,
`403 not_a_member`, `400 bad_note`, `400 bad_report`, `429 slow_down`.

### `GET /reports/{msgId}/mine?channelId=…` (approved member)

`{"reported": true}` when the caller has already reported this message.

## Moderator routes

All answer `403 not_moderator` to anyone else.

### Channels

- `POST /channels` with `{"name", "passcode", "color"?}` creates a channel.
  Answer: `{"channelId", "name", "myState": "approved", "color"}`.
  `409 name_taken`, `400 bad_name`, `400 bad_pin_shape`, `400 bad_color`.
- `POST /channels/{channelId}/color` with `{"color": 5}`.
- `POST /channels/{channelId}/passcode` with `{"passcode": "1357"}`. Members
  stay in; the old passcode stops working.
- `POST /channels/{channelId}/delete` deletes the channel and everything in
  it, for everyone.

### People

- `GET /moderation` answers
  `{requests: [{channelId, channelName, userId, username, previousName}],
  rosters: [{channelId, channelName, members: [{userId, username, previousName}]}],
  people: [{userId, username, approved, previousName, renameWaitHours}]}`.
  `requests` are the people waiting to be let in.
- `POST /moderation/members` with `{"channelId", "userId", "action"}`, where
  `action` is `approve`, `deny` or `remove` (take out of that channel).
- `POST /moderation/people/{userId}/reset-pin` with `{"pin": "1234"}` sets a
  new PIN for a member who forgot theirs and signs them out everywhere.
  `403 use_change_pin` for the moderator's own account.
- `POST /moderation/people/{userId}/allow-rename` lets a member change their
  name again before the 3 days are up.
- `POST /moderation/people/{userId}/remove` with `{"removeMessages"?: true}`
  takes a person out of the community. With `removeMessages`, everything
  they wrote is removed too. `403 cannot_remove_moderator`.
- `POST /moderation/people/{userId}/make-moderator` with `{"pin"}` (the
  caller's) hands moderation over to that person, who
  keeps their own PIN. The caller becomes a member.
  `409 target_must_choose_pin`, `403 bad_pin`, `423 locked`,
  `403 handover_off` when the host has turned handing over off,
  `409 pin_first` when the caller signs in with a password (members keep
  PINs, so they switch to a PIN with `POST /me/pin` first).

### Messages and reports

- `POST /moderation/messages/{msgId}/remove` with `{"channelId"?}` removes a
  message for everyone. Clients learn of it through `removedMessages` in
  `/sync`.
- `GET /moderation/reports` answers `{reports: [{msgId, channelId,
  channelName, authorId, authorName, authorPresent, authorRemoved, kind,
  body, quote, thumb, hasImage, sentAt, fromReporterPhone, removed,
  reportedAt, reporters: [{userId, name, note, reportedAt}]}]}`, one entry
  per reported message.
- `GET /moderation/reports/{msgId}/image` is the reported picture, as
  `image/jpeg`.
- `POST /moderation/reports/{msgId}/clear` deletes every report of that
  message.

### Settings and the community

- `GET /moderation/settings` answers
  `{communityName, activeChatSeconds, channelListSeconds}`.
- `PUT /moderation/settings` takes any of those three and answers all of
  them. Open chat polling is 2 to 60 seconds, the channel list 5 to 300.
  `400 bad_name`, `400 bad_setting`.
- `POST /community/delete` with `{"pin"}` or `{"password"}`, and
  `{"communityName"}`, deletes the whole
  community for good. `communityName` must match the community's name
  (`409 name_mismatch`). `403 bad_pin`, `423 locked`.

## Limits

A client should expect these and show something kind:

- **Wrong PINs.** Five wrong PINs for an account from one network address
  lock that address out of the account (`423 locked`) for 5 minutes, then
  longer for each further lock, up to an hour. Changing a PIN, deleting an
  account and handing moderation over share this limit.
- **Registering:** 30 attempts an hour per address. **Name checks:** 60 an
  hour per address.
- **Joining:** five wrong passcodes lock joining for that account for 5
  minutes.
- **Posting:** 30 messages a minute per person. **Reacting:** 60 a minute.
  Past these, `429 slow_down`: wait a minute and try again.
- **Reporting:** 10 reports an hour per person, then `429 slow_down`.
- **Sessions.** A person holds at most 20 sessions; a further sign-in ends
  the least recently used. A session unused for 90 days ends.
