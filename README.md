# SesamePortal

Languages: [English](README.md) | [Русский](README.ru.md)

SesamePortal is a local PHP surveillance portal for SesameDVR installations. It
manages DVR servers, users, groups, cameras, per-user playback tokens, favorites,
and provides camera list, map and saved video wall pages backed by a SesameDVR auth backend.

Read the [SesameDVR and SesamePortal User and Administrator Guide](https://rosteleset.github.io/SesamePortal/user-manual/en/) online or download the [English HTML file](docs/user-manual/index.en.html) for offline use. The guide includes illustrated setup instructions, a list of compatible cameras and video recorders, and the feature history.

[SesameDVR API](docs/sesame-dvr-api.en.md) · [SesamePortal API](docs/SESAME-PORTAL-API.en.md) · [Documentation and Swagger UI](https://rosteleset.github.io/SesamePortal/en/)

Use **RU / EN** next to **Contents** to switch languages in the same section.
To switch offline, save [index.html](docs/user-manual/index.html) and [index.en.html](docs/user-manual/index.en.html) in the same folder and keep both filenames.

When Portal authorizes an export from a camera with watermarking enabled,
a compatible SesameDVR embeds the viewer's login in the downloaded archive
or timelapse MP4. An administrator can [exempt an individual user](https://rosteleset.github.io/SesamePortal/user-manual/en/#watermark-exemption)
from MP4 watermarking across all their cameras. The player and video wall
still show the login. HLS segments and original recordings stay unchanged.
Upgrade DVR nodes before Portal. Older DVRs do not request the watermark
policy. [Check the downloaded file outside Portal](https://rosteleset.github.io/SesamePortal/user-manual/en/#export-watermark).

## Data storage and interface language

The installer uses `/var/lib/sesame-portal` for portal data.

SQLite is the default storage backend. PostgreSQL/MySQL can be selected through
config or environment variables:

```php
'db_dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=sesame_portal',
'db_user' => 'sesame_portal',
'db_password' => 'secret',
```

The same values can be passed as `SESAME_PORTAL_DB_DSN`,
`SESAME_PORTAL_DB_USER`, and `SESAME_PORTAL_DB_PASSWORD`.

The UI supports the same language set as SesameDVR: `ru`, `en`, `de`, `fr`,
`es`, `it`, `pt`, `bg`, `pl`, `zh`, `ja`, `ko`, `ar`, and `hy`. The default
language is configured with `locale` or `SESAME_PORTAL_LOCALE`; users can
switch from the language dropdown or with `?lang=<code>`.

## Local menu links and modules

The [custom menu guide (Russian)](docs/custom-menu.ru.md) explains how to add
a link with its own icon or embed a module with a PHP API, the portal menu
and shared sign-in. Local files stay in the state directory across updates.

## Installed App and Remembered Login

Install SesamePortal as a PWA to launch the same portal from a home-screen icon
in its own window. Open the HTTPS portal and select **Install app** on the login
page or in the navigation. On iPhone/iPad, use Safari → Share → Add to Home Screen;
on Android, installation is also available in the browser menu.

On phones, an install suggestion appears above the camera list. **Later** hides
it for 30 days while the menu entry stays available. Installed app mode hides
installation controls. Android uses the native prompt when the browser provides
one; otherwise the button opens platform-specific steps. iPhone instructions
show Safari's installation steps. The sheet can copy the portal's clean root
URL, without player parameters or tokens, for opening it outside a messenger.

On Firefox for Android, **How to install** shows browser-specific instructions:
close the guide and select **More → Add app to Home screen** in Firefox's menu
(or **Install** in other versions). Firefox may leave the existing browser tab
open: go to your phone's home screen and tap the new SesamePortal icon. A regular
shortcut may open a browser tab. If Firefox does not offer app installation,
use Chrome.

On a personal device, select **Remember me** to sign in again after closing
the app or restarting the server, provided a session slot is available.
Use **Logout** before leaving a shared workstation.

The app does not store the password. Each remembered login uses a random
device token. Portal stores only its hash. The cookie uses `HttpOnly`,
`SameSite=Lax` and, over HTTPS, `Secure`. Logging out revokes the token on
that device. Password changes and account blocking revoke all remembered
logins for that account. CLI backups exclude device tokens. Restoring a
backup clears existing remembered logins.

When an account reaches its active session limit, signing in with a password
(and a verified call, if required) lets the user choose which sessions to end.
The list shows each browser, its IP and its last activity. Ending a session also
revokes **Remember me** for that device. Canceling leaves all sessions intact.
If a slot is already free at confirmation, nobody is signed out. A remembered
login alone never displaces another session.

Reducing the limit leaves existing sessions active. To sign out one device,
open the account in **Users** and end the corresponding session. After
30 minutes of inactivity the session frees its slot. A remembered browser
can sign in again if a slot is available.

**Optional call verification after the password** is off by default. In
**Settings → Call verification**, enter the ISDN HTTPS endpoint (without query
parameters), its token and the destination number routed to that backend.
Enable the integration, then choose **Require a call after the password** in the
user editor and enter the caller's number with country code. Other users keep
password-only login. Enrolling, changing or removing a user's number revokes
that user's portal sessions and remembered logins. Remove enrollment from all
users before turning off the integration.

After password verification the browser has three minutes to confirm a call
from the registered phone. Only the portal server calls ISDN (`checkIncoming`);
a timeout, error or negative result never grants access. The attempt is used
once by the portal; freshness and consumption of the call event are managed by
ISDN. The token is stored in plain text and is never returned to the browser.
Restrict access to the portal database and backups, which both contain it.
Configure ISDN and any upstream proxies to omit query strings from their logs.
This second step protects interactive sign-in, not separately issued API tokens.

Browser storage limits still apply. Chrome caps cookie retention at 400 days;
Portal renews the cookie during use without asking for a password. Clearing site
data, losing app storage, or exceeding browser retention can require a new login.
See [Chrome's cookie limit](https://developer.chrome.com/blog/cookie-max-age-expires).

`remember_login_enabled` defaults to `true`. Behind a TLS-terminating reverse
proxy, set `base_url` to the public `https://` URL or configure PHP's `HTTPS`
parameter correctly. Client-supplied `X-Forwarded-Proto` is not automatically
trusted.

Install the PWA at the root of an HTTPS site. Remote sites using plain HTTP
do not support installation. Allow unauthenticated access to `/manifest.webmanifest`
and `/sw.js`. Only the offline notice is available when the
server is unreachable. The app does not cache authenticated pages, camera
images, video, API responses or playback tokens.

## Camera Modes

Choose one of two management modes for each camera.

- `managed`: SesamePortal writes the stream configuration to the selected
  SesameDVR server through the management API. The stream title
  (`display_name`/`displayName`) is sent as the stream `displayName`;
  `dvr_stream_name` stays the URL-safe technical stream name used by DVR
  endpoints. **Blocking a managed camera disables its stream and stops recording
  on the DVR when synchronization succeeds.** To restrict access for specific
  users, change their group membership.
- In `read_only` mode, configure the stream in SesameDVR. Blocking the
  camera in Portal restricts viewing through Portal while the DVR can keep
  recording. To restart a disabled stream, enable it on the DVR.

Configure remote cameras on SesameDVR and import their streams into Portal.
During an upgrade or backup restore, cameras previously managed through an
agent move to `read_only`. Stream names, groups and access permissions stay
in place.

Opening a camera reads its current settings from the DVR. When you save,
Portal sends only the fields you changed in that tab. Changes to other fields
made on the DVR in the meantime are preserved. If Portal cannot read the
settings, saving a managed camera is disabled. Check connectivity and reopen
the camera.

API updates apply only the fields you supply. Creating a camera and running
a manual sync both send the full set of parameters managed by Portal.

The list API returns the values held by Portal. The table shows these first.
When you open the table, Portal checks archive retention and recording status
with the DVR. You can search and sort cameras during the check. Updates leave
your filters and unsaved edits intact. There is no periodic polling. If the DVR
is unavailable or a stream is missing, the table shows a warning and the last
known values.

Portal can display the viewer's login over the video without transcoding
the stream. Set the intensity for each camera. The player hides the snapshot
button while watermarking is enabled.

## Viewer UI

The **List** page (formerly Mosaic, still at `/`) supports all/favorites/group filtering, case-insensitive search by
camera title or technical stream name, pagination, and a 2-6 cameras-per-row
density switch. Page size follows the selected density: 4/6/12/15/18 cameras for
2/3/4/5/6 columns. Each 16:9 card shows the previous
preview until the next image loads. Choose the refresh interval or turn
refreshes off in **Personal settings → List**. If the DVR stream goes offline,
the card may still show the last preview with a `Stream unavailable` warning.

The map view supports the same filters and search. It auto-fits the current
camera set, clusters nearby cameras at lower zoom levels, shows camera
direction/FOV markers, and exposes the same favorite toggle as the list.

**Video walls** (`/video-walls`) are named, personal camera layouts. Administrators
can manage all walls; other users can only manage their own. The editor provides
a group tree, search, drag-and-drop/button ordering and a 1×1 to 6×6 grid.
Selected cameras must fit the grid. Each cell uses a separate DVR embed
player; Portal does not transcode video. Walls support shared archive seeking,
play/pause, 0.5x-8x speed, LIVE and full screen. One embed-style timeline combines
recordings and events from all cameras into two logical-OR lanes; gaps and
buffering do not move the other cameras. Captions overlay video, tiles have no
spacing, and fullscreen playback controls hide when idle.
Shared playback requires an updated DVR with wall-control protocol v1.
Users with hidden archive have live controls only. Walls
preserve camera watermarks, and suspend offscreen players and hidden tabs.
When a tile returns to view, Portal checks access again and resumes playback
at the current shared position. See [video wall playback](docs/VIDEO-WALL-PLAYBACK.md).

All UI timestamps are rendered in the browser timezone. The server stores and
exchanges timestamps as absolute values.

## Screenshots

All screenshots use a demo site. The map, cameras, video, accounts and server metrics are fictional. Mobile views were captured in a phone emulator. [Open the illustrated guide](https://rosteleset.github.io/SesamePortal/user-manual/en/).

### SesameDVR

| Live HLS playback | Server monitoring | ONVIF |
| --- | --- | --- |
| <img src="docs/screenshots/sesamedvr-streams.jpg" alt="SesameDVR live HLS video from the main entrance with the archive timeline" width="280"> | <img src="docs/screenshots/sesamedvr-monitoring.jpg" alt="SesameDVR stream reception, recording and server load over the last hour" width="280"> | <img src="docs/screenshots/sesamedvr-onvif.jpg" alt="SesameDVR ONVIF device management" width="280"> |

### SesamePortal on desktop

| Dashboard | Camera list | Map | Player |
| --- | --- | --- | --- |
| <img src="docs/screenshots/sesameportal-desktop-dashboard.jpg" alt="DVR status and synchronization of four cameras" width="220"> | <img src="docs/screenshots/sesameportal-desktop-mosaic.jpg" alt="Four camera previews in a two-by-two grid" width="220"> | <img src="docs/screenshots/sesameportal-desktop-map.jpg" alt="Main entrance preview and camera fields of view on a fictional map" width="220"> | <img src="docs/screenshots/sesameportal-desktop-player.jpg" alt="Main entrance live HLS video and event timeline" width="220"> |

### SesamePortal on mobile

| Camera list | Map | Player |
| --- | --- | --- |
| <img src="docs/screenshots/sesameportal-mobile-mosaic.jpg" alt="Parking and main entrance camera cards on a phone" width="180"> | <img src="docs/screenshots/sesameportal-mobile-map.jpg" alt="Main entrance camera on a fictional map on a phone" width="180"> | <img src="docs/screenshots/sesameportal-mobile-player.jpg" alt="Live video from the main entrance on a phone" width="180"> |

## Production Install

Open Bash in the SesamePortal directory. Replace the example domain, Let's
Encrypt email address and administrator login with your own values. Enter a
unique password at the prompt. The terminal hides it as you type.

**If the login already exists**, the installer resets that user's password,
grants administrator privileges and unblocks the account. This also applies
when you supply a password with `--repair`.

```bash
(
  IFS= read -rsp 'Portal administrator password: ' portal_password || exit 1
  printf '\n'
  sudo bash scripts/install.sh \
    --domain portal.example.com \
    --email admin@example.com \
    --admin-login admin \
    --admin-password "$portal_password"
)
```

The installer creates an nginx site, connects the detected PHP-FPM socket,
initializes SQLite, creates the first admin user, and can issue a Let's Encrypt
certificate through `certbot certonly --webroot`. It writes only the
SesamePortal site file and does not let certbot rewrite existing nginx site
configs. It also installs `/usr/local/sbin/sesame-portal-update` and a sudoers
rule so an admin can update Portal from the web UI under **Settings**.

### Reinstall without changing the password

With `--repair`, you can omit `--admin-password` only if the data directory
contains `portal.sqlite`. The default path is `/var/lib/sesame-portal/portal.sqlite`.
If you used `--state-dir` to select a different directory during installation,
add the same option and path to the command below. If the file is missing,
the installer requires a password. If you use an external database, back it
up separately before running the installer.

```bash
sudo bash scripts/install.sh \
  --domain portal.example.com \
  --email admin@example.com \
  --repair
```

The installer backs up the current release, nginx site, cron entry, Portal
configuration and standard SQLite files before applying changes. If a step
fails, it restores those files and reloads nginx when possible.

### Updates without PHP-FPM reloads

On new installs nginx passes the physical release path to PHP-FPM. Keep the
previous release directory in place until requests that started before the
update finish.

The UI does not replace the system updater or nginx site. For existing sites,
back up both files and keep custom ports and TLS settings. In each Portal
HTTP/HTTPS PHP location replace `include snippets/fastcgi-php.conf;` with
`try_files $fastcgi_script_name =404;`, `include fastcgi_params;` and
`fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;`.
Use `fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;` for direct
auth, RBT and floor plan routes. Ensure includes do not set a second
`SCRIPT_FILENAME`. Run `sudo nginx -t`, then `sudo systemctl reload nginx`
and verify login before installing the matching helper from a trusted release:
`sudo install -m 0755 scripts/sesame-portal-update.sh /usr/local/sbin/sesame-portal-update`.
If `current` is still a directory, schedule its one-time conversion to a symlink
in a maintenance window.

## First Login

Open your portal URL, for example `https://portal.example.com`. Sign in with
the login you supplied through `--admin-login` (default `admin`) and the password
you entered during installation. If you ran `--repair` without a password, use
your existing credentials.

## SesameDVR Trial Install

SesamePortal is normally connected to one or more SesameDVR servers. For GitHub
evaluation installs, use this public SesameDVR trial key:

```bash
curl -fsSL https://license.sesameware.com/sesame-dvr-artifacts/bootstrap-trial-install.sh | sudo bash -s -- --license-key SDVR-TRIAL-85GT2-A7YYD-HSSEN-YW98U
```

For public HTTPS access, pass the target DVR domain and ACME email:

```bash
curl -fsSL https://license.sesameware.com/sesame-dvr-artifacts/bootstrap-trial-install.sh \
  | sudo bash -s -- \
      --license-key SDVR-TRIAL-85GT2-A7YYD-HSSEN-YW98U \
      --publish-service \
      --publish-server-name dvr.example.com \
      --publish-acme \
      --acme-email admin@example.com
```

More details are in
[`docs/SESAME-DVR-TRIAL-INSTALL.ru.md`](docs/SESAME-DVR-TRIAL-INSTALL.ru.md).

Additional SesameDVR documentation:

- [SesameDVR feature and product description](docs/SESAME-DVR-PRODUCT-DESCRIPTION.en.md)
- [SesameDVR user guide](docs/sesame-dvr-user-guide.en.md)
- [SesameDVR HTTP API reference](docs/sesame-dvr-api.en.md)
- [SesameDVR storage configuration (RU)](docs/dvr-storage-configuration.ru.md)
- [SesameDVR Prometheus / OpenMetrics endpoint (RU)](docs/prometheus-metrics-endpoint.ru.md)
- [SesameDVR DVR-side failover runbook (RU)](docs/dvr-cluster-failover-runbook.ru.md)

## CLI

**Create an administrator.** Run this command in Bash from the SesamePortal
directory. Choose an unused login. For an existing account, `create-admin`
resets its password, grants administrator privileges and unblocks it.

```bash
(
  IFS= read -rp 'Portal administrator login: ' portal_login || exit 1
  IFS= read -rsp 'Portal administrator password: ' portal_password || exit 1
  printf '\n'
  php bin/portal create-admin "$portal_login" "$portal_password"
)
```

Run the other commands individually as needed.

- `php bin/portal migrate`
- `php bin/portal rotate-tokens`
- `php bin/portal rotate-secrets`
- `php bin/portal backup /path/to/backup.json`
- `php bin/portal restore /path/to/backup.json`

`rotate-secrets` re-encrypts stored SesameDVR management tokens with the
configured `crypto_primary_key` while preserving access to older key ids for
rotation windows.

`rotate-tokens`, already scheduled by the installer, also removes expired RBT
signing secrets.

For RBT playback authorization, configuration, Redis rotation and the shared
registration API contract, see [RBT authbackend integration (RU)](docs/rbt-authbackend.ru.md).
