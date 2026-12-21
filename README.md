<h1 align="center"><img src="screenshots/logo.png" width="44" height="44" align="absmiddle" alt=""> LiteTracker</h1>

<p align="center">A lightweight delivery tracker for Euro Truck Simulator 2.</p>

I wanted to track my hauls without running another app. Drop one DLL into ETS2, launch through Steam and drive. There’s no desktop GUI, launcher or in-game overlay. Your trips show up on a web dashboard you host yourself.

[Build](#build-the-plugin) · [Hosting](#deploy-the-hub) · [Install](#install-and-verify) · [API](API.md) · [Job states](STATUSES.md) · [Cloudflare](CLOUDFLARE.md)

<details>
<summary>Screenshots</summary>

<p align="center">
  <a href="screenshots/console.png"><img src="screenshots/console.png" width="300" alt="ETS2 console"></a>
  <a href="screenshots/login.png"><img src="screenshots/login.png" width="300" alt="Steam sign-in"></a>
  <a href="screenshots/dashboard.png"><img src="screenshots/dashboard.png" width="300" alt="Dashboard"></a>
  <a href="screenshots/delivery-log.png"><img src="screenshots/delivery-log.png" width="300" alt="Delivery log"></a>
  <a href="screenshots/leaderboard.png"><img src="screenshots/leaderboard.png" width="300" alt="Leaderboard"></a>
  <a href="screenshots/profile.png"><img src="screenshots/profile.png" width="300" alt="Driver profile"></a>
  <a href="screenshots/database.png"><img src="screenshots/database.png" width="300" alt="Database schema"></a>
</p>

</details>

## What it tracks

- See your current load, truck, route, distance, top speed, fuel use, damage and payout.
- Pick up where you left off after a restart. If the connection drops, the plugin saves your progress in `%LOCALAPPDATA%\LiteTracker\<SteamID64>\` and retries when the hub is back.
- Browse your delivery log, compare fleet stats and check the leaderboard.
- Build your own tools with the [JSON API](API.md). Anyone with the URL can read Steam IDs and job history.

For logs, check the game console or `LiteTracker.txt` next to the DLL. If the folder is read-only, look in `%LOCALAPPDATA%`.

## Project layout

| Path | Contents |
| --- | --- |
| `tracker/` | C++ plugin, Visual Studio project, tests and bundled SCS SDK headers |
| `web/` | PHP configuration, database access and Steam authentication |
| `web/public/` | Dashboard, API endpoints and stylesheet |
| `database/` | MySQL and MariaDB schema |
| `cloudflare/` | Optional Worker for a second route to the hub |
| `screenshots/` | Game console and web interface captures |

## Build the plugin

1. Install Visual Studio with **Desktop development with C++** and a Windows SDK. The project already includes the [SCS headers](tracker/sdk/include/).
2. Create `tracker/config.local.h`. Replace `hub.example.org` with your own HTTPS hostname without a scheme or path. The default build connects directly to this host.

```cpp
#pragma once
constexpr wchar_t host[] = L"hub.example.org";
```

3. Open [LiteTracker.vcxproj](tracker/LiteTracker.vcxproj), select **Release | x64** and press **Ctrl+Shift+B**. The build produces `tracker/build/LiteTracker.dll`.

For Steam error 105, see [ticket compatibility](API.md#steam-ticket-compatibility) before building. For ISP, VPN or proxy timeouts, see the [Cloudflare mirror guide](CLOUDFLARE.md).

## Deploy the hub

Use a domain with HTTPS, PHP 8.2+ with cURL, PDO MySQL and sessions, and outbound HTTPS access to Steam.

1. Create a MySQL or MariaDB database and assign a user. In phpMyAdmin select that database, open **Import** and run [schema.sql](database/schema.sql) once. It creates `lt_users`, `lt_jobs` and `lt_web_sessions`.
2. Copy [config.example.php](web/config.example.php) to `web/config.php`. Set `url` to `https://hub.example.org`, fill in `dsn`, `user`, `password` and a [Steam Web API key](https://steamcommunity.com/dev/apikey). Keep credentials on the server.
3. Upload the **contents** of `web/public/` to the document root. Place private files one level above it. On DirectAdmin the result should look like this.

```text
domains/hub.example.org/
├── auth.php
├── bootstrap.php
├── config.php
├── LiteTracker.dll       (built plugin for the profile download)
├── mirror.local.php      (optional mirror override)
├── steam.local.php       (optional ticket compatibility)
└── public_html/
    ├── index.php
    ├── style.css
    ├── read.php
    └── api.php
```

Open `/read.php?resource=drivers` to check database access. A new hub returns an empty `data` array. See the [API reference](API.md) for filters, pagination, response fields and errors.

## Install and verify

1. Close ETS2. Get the DLL from **Profile → Download DLL** or use your own build.
2. Copy only `LiteTracker.dll` to `Euro Truck Simulator 2\bin\win_x64\plugins\`. Create `plugins` if needed.
3. Launch through Steam and load a profile. Look for `Steam account verified; syncing jobs` in the log. Sign in on the website with the same Steam account.

Only [delivered jobs](STATUSES.md) count toward distance and rankings.

## References

- [SCS Software — Telemetry SDK](https://modding.scssoft.com/wiki/Documentation/Engine/SDK/Telemetry) · [Bundled SDK license](tracker/sdk/sdk_license.txt)
- [truckermudgeon/scs-sdk-plugin](https://github.com/truckermudgeon/scs-sdk-plugin) · [RenCloud/scs-sdk-plugin](https://github.com/RenCloud/scs-sdk-plugin)
- [Steamworks — User authentication](https://partner.steamgames.com/doc/webapi/ISteamUserAuth)

<sub>I rewrote and optimized LiteTracker from the ground up using code from Vabis Tracker, a private project I built for Vabis Transport VTC and later retired...</sub>
