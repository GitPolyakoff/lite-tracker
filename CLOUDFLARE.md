# Optional Cloudflare mirror

An ISP or transit network can drop HTTPS traffic even when ping works. A VPN or proxy can also change the route. Test the hub from the affected connection with `curl.exe -I --max-time 15 https://hub.example.org/`. If only some networks time out, a Worker can provide another route to the same PHP site and database.

## Set up the mirror

1. In Cloudflare go to **Workers & Pages → Create application → Start with Hello World!** Name the Worker, deploy it and copy its public HTTPS address.
2. Open **Edit code**. Replace all of `worker.js` with [worker.mjs](cloudflare/worker.mjs). Set `origin` to your PHP site and `mirror` to your deployed Worker URL. Include HTTPS and omit trailing slashes.

```js
const origin = "https://hub.example.org"
const mirror = "https://lite-tracker.example.workers.dev"
```

3. Click **Deploy**. Keep the Steam key and database credentials on the PHP server. Use only a Worker you control because it handles sign-ins and plugin requests.
4. In the private `config.php`, keep `url` set to the origin and set `mirror_url` to the exact mirror address. If `mirror.local.php` exists, its return value takes precedence.
5. Open `/health` on the mirror. Expect `ok: true` and `status: 405` because the check uses GET on a POST endpoint. Sign in separately on the mirror. A 503 may mean the Worker cannot reach the origin. Check hosting logs and both addresses.
6. Add the following to `tracker/config.local.h` alongside the original host. Replace `lite-tracker.example.workers.dev` with your Worker hostname only, then [rebuild the DLL](README.md#build-the-plugin).

```cpp
#define LITETRACKER_BACKUP L"lite-tracker.example.workers.dev"
#define LITETRACKER_MIRROR_FIRST 1
```

Omit the second line to try the origin first. Replace the DLL on the hub and in the game.

## Verify

Start ETS2 and check `LiteTracker.txt` for HTTP 204 on Steam authentication and then on a job. A healthy mirror alone does not verify game tickets. For HTTP 403, check the `Steam verification` message and the PHP error log. Keep `%LOCALAPPDATA%/LiteTracker` intact so queued jobs can retry.
