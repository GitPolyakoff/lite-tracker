# Job states and sync results

[README](README.md) · [API reference](API.md) · [Cloudflare setup](CLOUDFLARE.md)

## Job states

Use the number in `GET /read.php?resource=jobs&state=2`. The response includes both `state` and `status`.

| State | API status | Meaning | Counts toward totals |
| --- | --- | --- | --- |
| 0 | `accepted` | The job exists and the cargo is not marked as loaded. | No |
| 1 | `loaded` | ETS2 reports the cargo as loaded. | No |
| 2 | `delivered` | ETS2 confirmed delivery. | Yes |
| 3 | `cancelled` | ETS2 confirmed cancellation. | No |
| 4 | `interrupted` | Another contract replaced an unfinished job before ETS2 reported its outcome. | No |

Delivered and cancelled jobs are final. Opening the menu or restarting ETS2 preserves an active job. A network timeout alone does not change a job to interrupted. The plugin queues the latest snapshot locally and retries after connectivity returns.

**No recent data** is a website label for an accepted or loaded job with no update for more than 180 seconds. The API keeps its original state. A paused game can trigger this label.

**Waiting for the first connection** means the hub has no verified game session for this driver. Browser sign-in and imported jobs do not set that timestamp.

## HTTP responses

| Code | Where | Meaning and next step |
| --- | --- | --- |
| 200 | Read API or Worker health | Parse JSON. An empty list normally returns `data: []`. |
| 204 | Plugin POST | The hub acknowledged sign-in or a job update. A duplicate update can also return 204. |
| 400 | Read API | Invalid filter or paging value. Example: `{"error":"Supply steam with id"}`. |
| 403 | Plugin POST | Steam rejected the ticket, the Steam ID differs, or the game session expired or was replaced. Check the log. |
| 404 | Read API | No matching job for the requested ID, or no driver on page one of a specific driver lookup. |
| 405 | Both APIs | Use GET for `read.php` and POST for `api.php`. A browser GET to `api.php` normally returns 405. |
| 413 | Upload or mirror | Body exceeds 6,144 bytes. |
| 421 | Worker | Mirror address does not match the request or points back to the origin. |
| 422 | Plugin POST | Check required fields, text encoding, metric ranges and the machine clock. |
| 502 | Worker | The Worker could not reach the hub. |
| 503 | Hub or Worker | Check PHP logs, database connectivity, Steam API access and mirror configuration. |

Read errors normally use `{"error":"Invalid limit"}` or a similar JSON object. Early setup failures and proxy responses can be plain text. The plugin reads `X-LiteTracker-Auth` when available.

## Reading the log

| Message | What to check |
| --- | --- |
| `Steam connected` | The plugin found the local Steam account. Server verification is still pending. |
| `Steam account verified; syncing jobs` | The hub accepted the game session. Check for individual job acknowledgements. |
| `job … HTTP 204 confirmed` | This snapshot was acknowledged. Final delivered and cancelled files can now leave the queue. |
| `HTTP 0`, `WinHTTP 12002` | No usable HTTP response or a timeout. Check the [network route](CLOUDFLARE.md). Zero is a local marker. |
| `steam-error-105 Identity parameter did not match` | Check that the DLL and hub use matching [ticket settings](API.md#steam-ticket-compatibility). |
| `generic-tickets-disabled` | The DLL requests compatibility mode but the server has not enabled it. |
| `Session replaced or revoked` | Restart ETS2 with the intended Steam account. Only one game session per driver can upload at a time. |

Keep `%LOCALAPPDATA%\LiteTracker\<SteamID64>\` intact while troubleshooting. Each `.job` file holds a snapshot. An acknowledged active job may still have a local file.

