# LiteTracker API

[README](README.md) · [Job states and HTTP codes](STATUSES.md) · [Mirror setup](CLOUDFLARE.md)

Use the HTTPS root of your hub. Replace `hub.example.org` and the sample IDs below. The same paths work through the optional Worker.

| Method and path | Access | Result |
| --- | --- | --- |
| `GET /read.php?resource=drivers` | Public | Driver profiles and totals, including drivers with no deliveries |
| `GET /read.php?resource=leaderboard` | Public | The same fields, restricted to drivers with completed deliveries |
| `GET /read.php?resource=jobs` | Public | Job snapshots for all drivers and states |
| `POST /api.php` | Plugin | Verify a Steam ticket or submit one job snapshot |
| `GET /health` | Public, Worker only | Check routing to the PHP endpoint |

## Quick lookup

Try these paths in your browser. Swap in your own Steam ID and job ID.

| I want to see… | GET path |
| --- | --- |
| All drivers, including those with no jobs | `/read.php` |
| One driver's totals | `/read.php?resource=drivers&steam=76561190000000001` |
| The top ten drivers by distance | `/read.php?resource=leaderboard&limit=10` |
| The latest five jobs across the fleet | `/read.php?resource=jobs&limit=5` |
| One driver's history | `/read.php?resource=jobs&steam=76561190000000001` |
| Only their completed deliveries | `/read.php?resource=jobs&steam=76561190000000001&state=2` |
| One specific trip | `/read.php?resource=jobs&steam=76561190000000001&id=0123456789abcdef0123456789abcdef` |

For active jobs, request `state=0` and `state=1` separately. Check `updated` against the current Unix time. The dashboard counts a driver as active if either state was updated in the last 180 seconds. Filtering the leaderboard by Steam ID gives you that driver's totals, not their rank. Use their position in the unfiltered list for rank.

## Read data

No API key or sign-in is required. Responses use UTF-8 JSON. Anyone with the URL can read Steam IDs, display names, active routes, cancelled jobs and telemetry. The website's **All drivers** job list only shows completed deliveries. Session hashes, tickets and web cookies are excluded from the JSON.

```sh
curl "https://hub.example.org/read.php?resource=drivers&limit=10"
curl "https://hub.example.org/read.php?resource=drivers&steam=76561190000000001"
curl "https://hub.example.org/read.php?resource=leaderboard&page=2&limit=10"
curl "https://hub.example.org/read.php?resource=jobs&state=1"
curl "https://hub.example.org/read.php?resource=jobs&steam=76561190000000001&state=2"
curl "https://hub.example.org/read.php?resource=jobs&steam=76561190000000001&id=0123456789abcdef0123456789abcdef"
```

| Query parameter | Rules |
| --- | --- |
| `resource` | `drivers` (default), `jobs` or `leaderboard` |
| `steam` | Optional on all resources. Exactly 17 digits. Keep this as a string, especially in JavaScript. |
| `state` | Jobs only. One [state number](STATUSES.md#job-states) from 0 to 4. |
| `id` | Jobs only. 32 lowercase hexadecimal characters. Requires `steam`. |
| `page` | 1–9,999,999. Defaults to 1. |
| `limit` | 1–100. Defaults to 25. |

### Example response

Even a single record is returned in `data` as an array. Keep the same filters and limit and request `next_page` until it is `null`. Results can move between pages while drivers are active. Use `(steam, id)` to identify a job.

```json
{
  "resource": "jobs",
  "page": 1,
  "limit": 25,
  "next_page": null,
  "data": [
    {
      "steam": "76561190000000001",
      "persona": "Atlas",
      "id": "0123456789abcdef0123456789abcdef",
      "seq": 18,
      "state": 2,
      "status": "delivered",
      "started": 1767225600,
      "updated": 1767226200,
      "meters": 91000,
      "origin": "Osijek",
      "dest": "Zagreb",
      "cargo": "beverages",
      "cargo_name": "Beverages",
      "brand": "Scania",
      "model": "S",
      "speed_kmh": 0,
      "peak_kmh": 87,
      "mass_kg": 22100,
      "fuel_ml": 28600,
      "cargo_damage_bp": 25,
      "truck_wear_bp": 96,
      "trailer_wear_bp": 34,
      "price_eur": 7500,
      "payout_eur": 7410
    }
  ]
}
```

### Driver and leaderboard fields

Only delivered jobs contribute to aggregates. Sort order is distance descending, delivery count descending, then Steam ID ascending. There is no separate rank field.

| Field | Meaning |
| --- | --- |
| `steam`, `persona` | SteamID64 and last stored display name. The name can be null. |
| `joined` | Database timestamp as `YYYY-MM-DD HH:MM:SS` in the database session's time zone |
| `deliveries`, `meters` | Completed job count and total distance in metres |
| `longest_meters`, `average_meters` | Longest trip and rounded mean distance |
| `peak_kmh` | Highest recorded speed across completed jobs |
| `payout_eur`, `fuel_ml`, `mass_kg` | Total earnings in euros, fuel in millilitres and cargo in kilograms |
| `last_delivery` | Latest completed job update, Unix seconds |

With no deliveries, count and distance are zero. Other aggregates can be null. Missing sensor readings can also produce null values.

### Job fields

Jobs sort by `updated` descending, then `steam` and `id` ascending.

| Field | Meaning |
| --- | --- |
| `steam`, `persona`, `id` | Driver ID, display name and job ID |
| `seq`, `state`, `status` | Revision, numeric state and [status label](STATUSES.md#job-states) |
| `started`, `updated` | Start and most recent snapshot, Unix seconds |
| `origin`, `dest`, `cargo` | Origin city, destination city and cargo identifier |
| `cargo_name` | ETS2 display name in the driver's language, or null if unavailable. The `cargo` field holds the stable `cargo.id`. |
| `brand`, `model`, `meters` | Truck make, model and distance with cargo in metres |
| `speed_kmh`, `peak_kmh` | Last speed sample and peak speed. The final sample can be zero. |
| `mass_kg`, `fuel_ml` | Cargo weight and fuel used. Divide millilitres by 1,000 for litres. |
| `cargo_damage_bp`, `truck_wear_bp`, `trailer_wear_bp` | Basis points. Divide by 100 for percent. Truck and trailer wear use the maximum recorded component value in the snapshot. |
| `price_eur`, `payout_eur` | Quoted price and actual payout. Payout can be negative or null. |

## Plugin uploads

`POST /api.php` accepts `application/x-www-form-urlencoded` up to 6,144 bytes. Use HTTPS. The plugin handles both operations. Do not put keys or tickets in URLs or logs.

Both forms require `steam` (17 digits starting with `7656119`) and `key` (32 lowercase hex characters generated by the plugin). The hub stores a SHA-256 digest of the key. A browser login is independent of this session.

**Game sign-in.** Send `ticket` (hex Steam Web API ticket, up to 2,560 bytes before encoding), `persona` (hex UTF-8 display name) and `identity` (first 32 hex characters of the SHA-256 digest of the key string). The hub verifies the ticket for ETS2 App ID 227300 and matches the Steam ID. A successful sign-in replaces the previous game session for that Steam ID. Uploads require verification within the last 24 hours.

**Job update.** Omit `ticket`. Send `id`, `seq` (1–999,999,999), `state`, `start`, `updated`, `meters`, `origin`, `dest` and `cargo`. Both timestamps use ten-digit Unix seconds. The update must be at or after the start and at most 15 minutes ahead of server time. Text labels use lowercase hex-encoded UTF-8, up to 127 bytes before encoding (255 for `cargo_name`), without control characters.

Optional fields use the units in the job table.

| Form fields | JSON fields |
| --- | --- |
| `cargo_name` | Localized `cargo` from the SDK, hex UTF-8 |
| `brand`, `model` | Same names, hex text on upload |
| `speed`, `peak`, `mass`, `fuel` | `speed_kmh`, `peak_kmh`, `mass_kg`, `fuel_ml` |
| `damage`, `truck`, `trailer` | `cargo_damage_bp`, `truck_wear_bp`, `trailer_wear_bp` |
| `price`, `payout` | `price_eur`, `payout_eur` |

Omit unavailable metrics. The plugin also uses `-1` for missing unsigned metrics and `-9223372036854775808` for a missing payout. Only delivered jobs store payouts. Send a complete snapshot each time. Older or repeated revisions cannot overwrite trip data. Distance never decreases and delivered or cancelled trips retain their final result. HTTP 204 has no response body.

### Steam ticket compatibility

If Steam returns `105 Identity parameter did not match`, you can opt into [Steam tickets without a service identity](https://partner.steamgames.com/doc/api/ISteamUser#GetAuthTicketForWebApi). These tickets still require Steam verification for ETS2 and a matching Steam ID, but are not bound to a specific service. Enable this only if you accept that trade-off.

1. Add `#define LITETRACKER_GENERIC_TICKET 1` to `tracker/config.local.h` and rebuild.
2. Place a private `steam.local.php` next to `bootstrap.php` containing `<?php return 'generic';`.
3. Update the DLL on the hub and in the game. This build sends `binding=generic` without `identity`. The server rejects conflicting fields. Remove the private override and rebuild without the define to return to bound tickets.

## Mirror and website routes

`GET /health` on the Worker returns `{"ok":true,"status":405,"php":true,"configured":true}` with HTTP 200 when a GET probe reaches the POST-only hub and both marker headers match. It does not test Steam or a database write.

## Website routes

These paths serve HTML or files. Use `/read.php` for JSON. You can use `/index.php` in place of `/`.

| Request | What you get |
| --- | --- |
| `GET /` | Sign-in screen or your dashboard |
| `GET /?p=dashboard` | Personal stats. Add `&scope=all` for fleet stats. |
| `GET /?p=journal` | Your delivery log. Add `&scope=all` for completed jobs across the fleet. |
| `GET /?p=rating` | Leaderboard |
| `GET /?p=profile` | Your profile |
| `GET /?p=profile&driver=76561190000000001` | Another driver's profile |
| `GET /?p=delivery&driver=76561190000000001&id=0123456789abcdef0123456789abcdef` | Trip details. Only completed trips are visible on another driver's page. |
| `GET /?p=login` | Redirect to Steam |
| `GET /?p=callback` | Steam OpenID return. Steam supplies the signed fields and the flow requires the original session state. |
| `GET /?p=download` | Public DLL download, or 404 if the file is missing |
| `GET /style.css` | Stylesheet |
| `POST /` or `POST /index.php` | Sign out with `action=logout` or `action=logout_all` and the form's `csrf` token. |

The journal and leaderboard use zero-based `n`. For example, `/?p=journal&scope=all&n=1` opens the second fleet page. On a trip, `from=dashboard` changes the back link. JSON pages start at 1.

The Worker also forwards HEAD requests for `/`, `/index.php`, `/style.css` and `/api.php`. The PHP upload endpoint accepts only POST, so HEAD and GET there return 405. A direct site has no `/health` route.

See [HTTP codes and troubleshooting](STATUSES.md#http-responses).
