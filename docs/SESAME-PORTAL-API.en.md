# SesamePortal External API

[Русский](SESAME-PORTAL-API.ru.md) · [SesameDVR API](sesame-dvr-api.en.md) · [User manual](user-manual/index.en.html) · [OpenAPI](openapi/sesame-portal.openapi.yaml) · [Swagger UI](https://rosteleset.github.io/SesamePortal/api/portal/en/swagger.html)

Use SesamePortal to list the cameras a user can access, obtain playback URLs and manage groups, servers and permissions. SesameDVR serves the player, previews and recordings. A Portal account with access to the cameras is enough to get started.

[Quick start](#quick-start) · [Permissions](#roles-and-access) · [Cameras and recording](#managing-cameras) · [Users and groups](#users-and-groups) · [Video walls](#personal-settings) · [Monitoring](#monitoring-and-audit) · [Errors](#errors) · [Endpoint index](#endpoint-index)

## Quick start

### GET /api/portal/v1/me

Set the Portal URL and supply the user's static token in the `PORTAL_TOKEN` environment variable. An administrator can [issue the token](#static-tokens). Use a viewer account with only the permissions needed for playback.

```bash
PORTAL_URL='https://portal.example.org'
API="$PORTAL_URL/api/portal/v1"
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" "$API/me"
```

On `200 OK`, check the login, role and archive permissions. Response examples show selected fields and use placeholders for tokens.

```json
{
  "user": {
    "id": 42, "login": "demo.viewer", "role": "user",
    "blocked": false, "hideArchive": false, "ptzAllowed": true,
    "hasStaticToken": true, "groupIds": [7]
  }
}
```

### /api/portal/v1/cameras

Find a camera by stream name. Use `scope=accessible` to request the viewer's camera list, even when signed in as an administrator.

```bash
curl --fail-with-body --silent --show-error --get \
  -H "Authorization: Bearer $PORTAL_TOKEN" \
  --data-urlencode "scope=accessible" --data-urlencode "q=entrance-01" \
  "$API/cameras"
```

```json
{
  "cameras": [
    {"id": 133, "displayName": "Main entrance", "dvrStreamName": "entrance-01", "serverId": 1}
  ],
  "pagination": {"page": 1, "pageSize": 25, "total": 1}
}
```

Save the **numeric Portal camera ID** (`133`). The DVR stream has its own name (`entrance-01`). If the list is empty, remove the filters and check the user's group membership.

| `GET /cameras` parameter | What to select |
| --- | --- |
| `q` | Search by camera or stream name, ignoring case. Only administrators can search the source URL, including its IP address. |
| `filter` | Use `all`, `favorites` or `group:7`. A numeric group ID also works. Groups include their subgroups. |
| `groupId` | One group. Overrides `filter`. Aliases are `groupID` and `group_id`. |
| `groupIds` | Cameras in any listed group or subgroup, for example `7,9`. Overrides `groupId`. Aliases are `groupIDs` and `group_ids`. |
| `page`, `pageSize` | Pages start at 1. The default is 25 cameras per page, up to 500. |

Only administrators receive `sourceUrl` and `lastSyncMessage` in camera lists, camera details and favorites. Portal omits both fields for viewers. Viewers can check `streamUnavailable` and `lastSyncOk` for stream and sync status. Favorites use the same search rules. Group filters consider only groups the caller can access.

The full administrator list (`filter=all` without `scope=accessible` or group filters) also supports `server_id` (DVR ID or `none`), `mode` (`managed`, `read_only`), `archive` (`on`, `off`) and `sync` (`ok`, `bad`, `empty`, `readonly`). For example, `GET /cameras?server_id=1&mode=managed&archive=on&sync=bad` finds managed cameras on DVR 1 with recording enabled and a failed sync. Sort with `sort` (`name`, `stream`, `server`, `mode`, `archive`, `retention`, `sync`, `updated`, `created`) and `dir` (`asc`, `desc`).

### GET /api/portal/v1/cameras/{id}/playback

Send this request to **SesamePortal**. Replace `{id}` with the positive numeric ID from `cameras[].id`. The response includes the stream name in `dvrStreamName` and complete **SesameDVR** URLs in `urls`. Use these URLs as returned, without prepending the Portal address or `/api/portal/v1`.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" "$API/cameras/133/playback"
```

```json
{
  "cameraId": 133,
  "serverId": 1,
  "dvrStreamName": "entrance-01",
  "urls": {
    "embed": "https://dvr.example.org/entrance-01/embed.html?dvr=true&token=DEMO",
    "hls": "https://dvr.example.org/entrance-01/index.m3u8?token=DEMO",
    "hlsFmp4": "https://dvr.example.org/entrance-01/index.fmp4.m3u8?token=DEMO",
    "hlsMpegTs": "https://dvr.example.org/entrance-01/index.ts.m3u8?token=DEMO",
    "llHls": "https://dvr.example.org/entrance-01/llhls.m3u8?token=DEMO",
    "whep": "https://dvr.example.org/entrance-01/whep?token=DEMO",
    "previewMp4": "https://dvr.example.org/entrance-01/preview.mp4?token=DEMO"
  }
}
```

| Field in `urls` | How to use it |
| --- | --- |
| `embed` | Set the `src` of an `iframe`. The URL includes `dvr=false` when the archive is hidden. |
| `hls`, `hlsFmp4`, `hlsMpegTs` | Open HLS in a compatible player. Select fMP4 or MPEG-TS if the client requires a particular container. |
| `llHls` | Low-Latency HLS live stream. |
| `whep` | For WebRTC, `POST` an SDP offer with `Content-Type: application/sdp`. |
| `previewMp4` | [A single-frame MP4 preview](sesame-dvr-api.en.md#get-a-single-frame-from-the-archive). Without a time, the DVR selects the latest available segment. |

A URL can be present even if the DVR cannot serve that format. Check the stream settings, whether the viewer can reach the DVR and the [DVR playback options](sesame-dvr-api.en.md#choose-a-playback-method).

**Treat playback URLs as credentials.** When you use a static token, the URLs contain that same token with all of its permissions. Browser sign-in produces URLs tied to the current session. Keep URLs out of logs and never give viewers URLs generated with an administrator's token.

### Preview and playback at a specific time

Suppose the viewer has archive access and needs footage from 1 June 2026 at 08:02 UTC. Here `playback` is the response from the previous request. Use Unix seconds and keep the existing query parameters intact.

```js
const time = 1780300920
const player = new URL(playback.urls.embed)
const preview = new URL(playback.urls.previewMp4)

if (player.searchParams.get("dvr") === "true") {
  player.searchParams.set("from", String(time))
  preview.searchParams.set("time", String(time))
  document.querySelector("#camera-player").src = player.href
  document.querySelector("#camera-preview").src = preview.href
}
```

Use an `iframe` with `id="camera-player"` and a `video` with `id="camera-preview"`. The frame comes from the nearest archive segment within ±10 minutes. To confirm that a particular second was recorded, check `recording_status.json` on the DVR. When the archive is hidden, keep `dvr=false` and open the live stream.

If `/me` succeeds but `/playback` returns `403 session_required`, the user has a session limit. Sign in to Portal and request the URL in that session without a static token. For `403 ip_denied`, check the allowed networks. [Other errors](#errors).

## General rules

All short JSON API paths are relative to `/api/portal/v1`. The [DVR authorization callback](#sesamedvr-auth-backend-api) uses its own full path.

- Use HTTPS. Supply one of `Authorization: Bearer <token>`, `X-Portal-Token: <token>` or `X-Api-Token: <token>`. Browsers can use the `sesame_portal` session cookie. A static token takes precedence over the cookie. Daily playback tokens cannot authenticate JSON API requests.
- Send writes with `Content-Type: application/json` and a JSON object with fields. Omit the body when the method needs no parameters. An empty object `{}` can cause `400 invalid_json`. Session-based video wall writes also require a [CSRF token](#personal-settings).
- JSON responses carry `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store`. A `204 No Content` response has no body.
- Lists return `pagination.page`, `pageSize` and `total`. Fetch another page while `page × pageSize < total`. You can also use `page_size`. User, group and server lists default to 25 items per page and allow up to 200.

## Roles and access

| Role | Permissions |
| --- | --- |
| `user` | View available unblocked cameras, manage favorites and personal video walls. Group access extends to active subgroups. |
| `admin` | Manage users, groups, servers and cameras, access all video walls, monitoring and audit data. Administrators can edit a blocked camera but cannot watch it through Portal. |

## JSON API v1

### GET /api/portal/v1

Returns `name`, `version` and the `resources` array without authentication. Use `GET /me` to verify a specific account.

## Managing cameras

Changes require `admin`. In the following examples, `ADMIN_TOKEN` is the static token of a **Portal** administrator. The DVR management token is a separate credential supplied when registering the server.

### /api/portal/v1/servers

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/servers` | The `servers` list. Search by name, address or last check result with `q`. |
| `POST` | `/servers` | Register a DVR. Returns `201` and `server`. |
| `GET` | `/servers/{id}` | The `server` object with `lastMetrics` and `lastMetricsAt`. |
| `PATCH`, `PUT` | `/servers/{id}` | Change the supplied fields. Returns `server`. |
| `POST` | `/servers/{id}/check` | Test access to the DVR version endpoint. Check `ok` and `message`. |
| `POST` | `/servers/{id}/refresh` | Refresh version, status and streams. Returns `ok`, `message` and, when available, `metrics`. |
| `POST` | `/servers/{id}/devices/{action}` | Bind a device, check its status or manage Iris PINs. |
| `DELETE` | `/servers/{id}` | Remove the server from Portal. Review its camera assignments first. |

Example `POST /servers` body. Supply the DVR management token from a secure store. The `baseUrl` must be reachable by Portal and viewers. Playback requires an absolute HTTP(S) URL without credentials, a query string or a fragment.

```json
{
  "name": "North DVR",
  "baseUrl": "https://dvr.example.org",
  "managementToken": "<DVR_MANAGEMENT_TOKEN>",
  "blocked": false
}
```

Save `server.id`. The `hasManagementToken` flag indicates whether a token is configured. When updating a server, omit `managementToken` to keep it. An empty string clears the token.

#### Connect a device to a DVR

Select an unblocked HTTPS DVR with a management token from the standard `GET /servers` response. Send `POST /servers/{id}/devices/{action}` with `Content-Type: application/json`. The path identifies the DVR. The session or static token identifies the administrator. Send only the fields required by the action (up to 16 KiB). Other media types return `415`.

Example LinkAPI assignment request

```http
POST /api/portal/v1/servers/1/devices/bind
Content-Type: application/json
Authorization: Bearer <PORTAL_TOKEN>

{"provider":"sesame","mac":"02:00:00:00:00:02"}
```

| Action | Parameters and result |
| --- | --- |
| `status` | Send `provider` and a device identifier. Returns `state`, the number of linked `streams` and free `channels` with `number` and `path`. |
| `bind` | Confirm the assignment when `absent`. After `pending`, poll `status`. |
| `iris` | Send a 32-character lowercase hexadecimal `requestId`. Returns `pinId`, state and, for new QR codes, `dvrId` and `pin`. Wi-Fi credentials stay on the phone. |
| `pin-status` and `pin-revoke` | Send `pinId`. A `used` PIN returns the MAC for `flussonic` status checks. |

For `sesame`, `ipeye`, `flussonic`, `umeye` and `larga` provide `mac` such as `02:00:00:00:00:02`. For `umeye` also provide numeric `vendorId`. Flussonic binding accepts a 16-digit hexadecimal `cameraId` instead of a MAC and returns `mac`. For `dahua` send `deviceId` and, on binding, the device `username`, `password` and optional `peerIp`.

For `dahua`, `status` may include `registerPort` with the Auto Register TCP port configured on the DVR. When using NAT, verify the external address and port reachable from the camera.

#### Adding a connected camera

Once `status` returns `online`, submit a single `POST /cameras` request. Portal validates the DVR, name and groups, creates the stream through the device API, configures recording and saves the camera in the selected groups. The `201` response contains `camera` with its ID and `sync.ok=true`. No import is needed.

```http
POST /api/portal/v1/cameras
Content-Type: application/json

{
  "serverId": 1,
  "displayName": "Entrance",
  "dvrStreamName": "entrance-01",
  "groupIds": [12],
  "archiveEnabled": true,
  "retentionDays": "7d",
  "device": {"provider": "sesame", "mac": "02:00:00:00:00:02"}
}
```

This variant requires `serverId`, a `device` object and at least one of `displayName` or `dvrStreamName`. The example shows all other allowed top-level fields. By default no groups are assigned and recording is enabled for 7 days. Use a positive number of up to six digits followed by `d`, `h` or `m`. Portal selects `read_only` because the DVR owns the agent route and credentials. In `device` send the same `provider` and identifiers as for `status`. Choose an available `channel` from `status` for `dahua` and `ipeye`. All providers except `sesame` and `dahua` require `source` in the form `rtsp://127.0.0.1:554/path`, optionally with encoded credentials before the address. Management tokens remain on the server.

On `archive_failed` the DVR may already have created a stream with recording enabled even if you requested no recording. Check recording on the DVR. Retry with the same names and device. Portal can resume a confirmed creation if the source matches. An unrelated stream with the same name returns `409`. On `check_status` check both the DVR and the Portal camera list first.

### Linking and updating cameras

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/cameras` | [List and filters](#apiportalv1cameras). |
| `GET` | `/cameras/{camera}` | The `camera` object. The `groupIds` array includes only groups the viewer can access. Administrators see all memberships. |
| `GET` | `/cameras/{id}/playback` | Playback URLs. Requires a numeric ID. |
| `POST` | `/cameras` | Create a camera record. Returns `201`, `camera` and `sync`. |
| `PATCH`, `PUT` | `/cameras/{camera}` | Update the supplied fields. Returns `200`, `camera` and `sync`. |
| `POST` | `/cameras/{camera}/sync` | Request a full sync with the DVR. Check `ok` and `message`. |
| `DELETE` | `/cameras/{camera}` | Delete the camera record. By default the DVR keeps the stream and recordings. |

Use the camera ID or name for `{camera}`. Portal checks positive numeric IDs first, then an exact `dvrStreamName` and finally `displayName`. Prefer the ID when different servers use the same stream name. Encode a name as a single URL path segment.

**Link an existing stream.** If the DVR already manages the stream, set `read_only`, the exact stream name and the server ID. Portal stores the camera record and access permissions while the DVR retains its source settings.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  --data '{"displayName":"Main entrance","serverId":1,"dvrControlMode":"read_only","dvrStreamName":"entrance-01","groupIds":[7]}' \
  "$API/cameras"
```

**Create a stream through Portal.** The default `managed` mode requires `sourceUrl`. The following `POST /cameras` body creates a second camera.

```json
{
  "displayName": "Loading dock",
  "dvrStreamName": "dock-02",
  "serverId": 1,
  "serverSelection": "manual",
  "dvrControlMode": "managed",
  "sourceUrl": "rtsp://192.0.2.42/live",
  "archiveEnabled": true,
  "retentionDays": "14d",
  "eventArchiveRetentionEnabled": true,
  "eventArchiveMaxAge": "7d",
  "watermarkEnabled": true,
  "watermarkIntensity": 16,
  "groupIds": [7],
  "sync": true
}
```

- `displayName` is the unique camera name in Portal. Aliases are `display_name` and `name`. If omitted on creation, the stream name is used.
- `dvrStreamName` is the technical stream name, up to 128 characters. Start with an ASCII letter or digit. The remaining characters can also include `.`, `-` and `_`. If omitted on creation, Portal derives it from the display name. Check `camera.dvrStreamName`.
- To assign a specific DVR, supply `serverId` and `serverSelection: "manual"`. If you omit the ID on creation, Portal uses `auto` to select an unblocked server. Check `camera.serverId`. If the server does not exist in Portal, the request returns `422 validation_failed` with `error.field` set to `serverId`. Check the ID with `GET /servers`.
- `groupIds` replaces the camera’s group assignments. Omit the field on update to keep them or send `[]` to remove them all. An invalid ID causes Portal to return `422` and leave the camera unchanged.

**Blocking a camera can stop recording.** Setting `blocked=true` prevents users from viewing the camera in Portal. In `managed` mode, a successful sync also disables the DVR stream and stops recording. In `read_only` mode, the DVR stream settings and recording remain unchanged. To restrict viewing for specific users while keeping the camera recording, adjust their group permissions.

### Recording and playback settings

When updating a camera, send only the fields you need. The `dock-02` example keeps continuous footage for 14 days. With motion events and sufficient space, the DVR can keep event footage for an additional 7 days.

| Field | Alias | Purpose |
| --- | --- | --- |
| `archiveEnabled` | `archive_enabled` | Set to `false` to disable long-term recording on sync. |
| `retentionDays` | `retention_days` | Continuous recording retention, e.g. `14d`. |
| `eventArchiveRetentionEnabled` | `event_archive_retention_enabled` | Keep event footage beyond the main retention period. |
| `eventArchiveMaxAge` | `event_archive_max_age` | Additional retention period, e.g. `7d`. |
| `eventArchiveMaxDuration` | `event_archive_max_duration` | Retained for compatibility. The DVR stores this value but does not limit total event footage duration. Use `eventArchiveMaxAge` for retention and `eventArchiveMaxBytes` or `eventArchiveMaxMb` for size. |
| `eventArchiveMaxMb` | `event_archive_max_mb` | Size limit in MiB. Fractional values are allowed, for example `2.5` (2,621,440 bytes). Send `null` or an empty string to clear the limit. |
| `eventArchiveMaxBytes` | `event_archive_max_bytes` | The same limit in whole bytes. Supply one of the two fields. If you send both, Portal uses `eventArchiveMaxMb`. The response reports the limit in bytes. |
| `webrtcFastStart` | `webrtc_fast_start` | WebRTC FastStart. |
| `timelapseEnabled` | `timelapse_enabled` | Enable time-lapse recording. |
| `timelapseFramesPerHour` | `timelapse_frames_per_hour` | Frames per hour, default 60. |
| `timelapseRetentionDays` | `timelapse_retention_days` | Time-lapse retention, e.g. `30d`. Leave empty for the DVR default. |
| `timelapsePlaybackFps` | `timelapse_playback_fps` | Playback frames per second, default 25. |
| `audioCodec` | `audio_codec` | `copy` retains the source audio. `aac` transcodes to AAC. |
| `directArchiveVideoTimelineRepairMode` | `direct_archive_video_timeline_repair_mode` | Video timestamp correction. Use `auto`, `always`, `off` or `null` for the DVR default. |

Use `latitude` and `longitude` for the location, and `directionDeg` and `viewAngleDeg` for orientation and field of view in degrees. For [MP4 watermarks](#mp4-watermarks), enable `watermarkEnabled` and set `watermarkIntensity` from 1 to 100 percent. The default intensity is 16.

### Checking synchronization

**A `201` or `200` response confirms that Portal saved the camera record.** Check `sync.ok` and `sync.message` in the same response. A camera can be saved even if the DVR update fails.

```json
{
  "camera": {"id": 134, "dvrStreamName": "dock-02", "lastSyncOk": false},
  "sync": {"ok": false, "message": "SesameDVR management token is missing"}
}
```

Check the server, management token and DVR connectivity. After fixing the problem, request a full sync of the existing camera. For a `managed` camera this can create a missing stream.

```bash
curl --fail-with-body --silent --show-error -X POST \
  -H "Authorization: Bearer $ADMIN_TOKEN" "$API/cameras/134/sync"
```

A separate `/sync` response has top-level `ok` and `message` fields. To postpone synchronization, submit `sync=false` or `skipSync=true` when saving. Skipped syncs and `read_only` cameras can return `ok=true` without changing the DVR. Also check `lastSyncAt`, `lastSyncOk`, `lastSyncMessage` and actual playback.

**Deleting recordings is irreversible.** Only use `DELETE /cameras/{camera}?purge=true` for a `managed` camera if you intend to delete its DVR stream and archive as well. A `502 dvr_delete_failed` response means Portal did not receive confirmation and kept the record. Check the DVR before retrying. Portal cannot delete a `read_only` stream.

## Users and groups

These operations require administrator access. Grant access by assigning the user and camera to the same group. Verify the result using `GET /cameras?scope=accessible` with the user's credentials.

### /api/portal/v1/users

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/users` | The `users` list. Search login, role and admin comment with `q`. The `groupId`, `groupID` or `group_id` filter includes subgroups. |
| `POST` | `/users` | Create a user. Returns `201` with a `user` object. |
| `GET` | `/users/{id}` | Fetch `user` with `groupIds`. |
| `PATCH`, `PUT` | `/users/{id}` | Update supplied fields. |
| `DELETE` | `/users/{id}` | Delete an account. Use `blocked` to suspend access temporarily. |

Example `POST /users`. Replace the password placeholder with a unique password. Use existing group IDs.

```json
{
  "login": "demo.viewer",
  "password": "<NEW_PASSWORD>",
  "role": "user",
  "blocked": false,
  "hideArchive": false,
  "ptzAllowed": true,
  "skipMp4Watermark": false,
  "playbackIpRanges": "",
  "maxSessions": 0,
  "adminComment": "Entrance cameras",
  "groupIds": [7]
}
```

| Field | Behavior |
| --- | --- |
| `login`, `password` | Unique login and a password of at least 6 Unicode characters. On update, omit `password` or send an empty string to keep the current password. |
| `role`, `blocked` | Choose `user` or `admin`. Set `blocked=true` to block the account. |
| `groupIds` | Group IDs for this user. Omit the field to keep current assignments or send `[]` to remove the user from all groups. |
| `hideArchive` | Hides the archive and prevents exports through Portal while retaining live access. |
| `ptzAllowed` | Allows PTZ on supported cameras. Defaults to `false` for `user`. Administrators have PTZ permission on accessible cameras. |
| `skipMp4Watermark` | Exempts this user from watermarking on exported files. Defaults to `false`. |
| `adminComment` | Administrator comment. Omitted from `/me`. |

Aliases include `group_ids`, `hide_archive`, `ptz_allowed`, `skip_mp4_watermark` and `admin_comment`. Both `PUT` and `PATCH` preserve omitted flags.

#### Static tokens

- `POST /users/{id}/static-token` returns the `token` field only when issuing a token. **Reissuing replaces the previous token.** Update every integration that uses this user's token.
- `DELETE /users/{id}/static-token` revokes the token. Check `hasStaticToken` on the user record to see whether a token is configured.
- The audit records `user.static_token.issue`, `user.static_token.replace` and `user.static_token.revoke` without the token value. Preserve the original `app_secret` when moving Portal so existing tokens can still be verified.

#### IP restrictions and session limits

`playbackIpRanges` limits Portal sign-in, API calls and playback. Supply IPv4 or IPv6 addresses or CIDR networks as a string, e.g. `192.0.2.0/24, 2001:db8::/32`. Separate entries with spaces, commas or line breaks. An empty string clears the restriction. Check the client address Portal sees behind a reverse proxy before applying the list.

`maxSessions` is the maximum number of concurrent sign-ins. The default `0` removes the limit. Tabs within one browser profile share a session. Lowering the limit keeps current sessions active. A slot becomes available after 30 minutes of inactivity. Closing a tab alone does not end a session. [Manage sessions](user-manual/index.en.html#portal-sessions).

Static-token JSON requests do not occupy a session slot, but playback requires an active session when `maxSessions > 0`. Signing out or revoking a session clears remembered sign-in on that device. A password change or account block affects remembered sign-ins on all devices.

### /api/portal/v1/groups

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/groups` | The `groups` list. Use `q` to search names and descriptions. |
| `POST` | `/groups` | Create a group. Returns `201` with a `group` object. |
| `GET` | `/groups/{id}` | Details including `childGroupIds`, `children`, `userIds` and `cameraIds`. |
| `PATCH`, `PUT` | `/groups/{id}` | Update supplied fields. |
| `DELETE` | `/groups/{id}` | Delete a group. Its immediate children become root groups. |
| `GET` | `/groups/{id}/children` | Parent `group`, `childGroupIds` and the immediate `children` array. |
| `POST` | `/groups/{id}/children` | Create a subgroup under the parent in the path. If the `id` in the body is already in use, Portal returns `409 group_id_exists`. |

Example `POST /groups` body. Supply `id` to keep an external system's identifier. Omit it to have Portal assign one.

```json
{
  "id": 7,
  "name": "North building",
  "parentGroupId": null,
  "description": "Entrance cameras",
  "blocked": false
}
```

Use a positive unique `id`. It cannot change after creation. Group names may repeat. Set `parentGroupId` to `null`, `0` or an empty string to move a group to the root. A group cannot be its own parent or a child of one of its descendants.

#### Group members and cameras

These operations apply to two paths. Use `userIds` for `/groups/{id}/users` and `cameraIds` for `/groups/{id}/cameras`. Both paths accept `ids` as an alias. Use only one field name. Both `POST` and `DELETE` require a nonempty list.

| Method | Effect on the list |
| --- | --- |
| `GET` | Read the current members and group details. |
| `POST` | Add the specified IDs. |
| `DELETE` | Remove only the specified associations. |
| `PUT`, `PATCH` | **Replace the entire list.** An empty array removes all associations of that type. |

Before replacing a list, fetch it with `GET`. Send the complete new list in one field, for example `{"cameraIds":[12,133]}`. To remove all cameras from the group, explicitly send `{"cameraIds":[]}`. The group keeps its users.

If the body is missing, the field name is incorrect or the list contains an invalid ID, Portal returns `422 validation_failed` and keeps the previous assignments. An empty object `{}` returns `400 invalid_json`. When editing the group itself with `PATCH /groups/{id}`, omit both lists to keep the current assignments.

When saving a user, camera or group, supply an array of positive integer IDs. Portal checks the entire list before saving. For example, `{"groupIds":[7,0]}` or `{"groupIds":null}` returns `422` and leaves the record and its assignments unchanged.

Add a camera while keeping the other assignments.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  --data '{"cameraIds":[133]}' "$API/groups/7/cameras"
```

The response contains `group`, `cameraIds` and `cameras`. For users it returns `group`, `userIds` and `users`. These are direct assignments. Group filters in list queries can also include descendants. When saving a group itself, supplying `userIds` or `cameraIds` also replaces the corresponding assignments.

## Personal settings

### /api/portal/v1/favorites

Favorites belong to the current user. Only accessible cameras can be added.

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/favorites` | `cameraIds`, `cameras` and `pagination`. Supports `q`, `page` and `pageSize` as in the camera list. |
| `PUT`, `POST` | `/favorites/{cameraId}` | Add a camera. Returns `{"ok":true,"favorite":true}`. |
| `DELETE` | `/favorites/{cameraId}` | Remove a favorite. The `favorite` field becomes `false`. |

### Video walls: /api/portal/v1/video-walls

These endpoints save a layout. Use the [video wall browser protocol](VIDEO-WALL-PLAYBACK.md) for a shared timeline, pause, speed and return to live. Archive controls are unavailable when the archive is hidden.

The current user owns each new wall. Ownership cannot be transferred. Users manage their own walls and administrators can manage all walls. Both the owner and the caller must have access to the selected cameras. When writing with a session cookie, send `X-CSRF-Token` from that session or the `csrf` JSON field. Static token requests do not require a CSRF token.

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/video-walls` | `data` array and `pagination`. Default 25, maximum 100 items per page. |
| `POST` | `/video-walls` | `201` with a `data` object. |
| `GET` | `/video-walls/{id}` | One wall in `data`. |
| `PATCH`, `PUT` | `/video-walls/{id}` | Update supplied fields. Returns `200` with `data`. |
| `DELETE` | `/video-walls/{id}` | `204` with no body. |

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $PORTAL_TOKEN" -H "Content-Type: application/json" \
  --data '{"name":"North building","rows":1,"columns":2,"cameraIds":[133,134]}' \
  "$API/video-walls"
```

Use 1–255 characters for `name`. Both `rows` and `columns` range from 1 to 6 and default to 3. The `cameraIds` array sets the order and must contain at least one positive ID with no duplicates. The limit is `rows × columns` cameras, up to 36.

Along with the layout, `data` contains `id`, `userId`, `ownerLogin`, `createdAt` and `updatedAt`. A saved layout can retain a camera ID after access is revoked. Before saving, remove inaccessible cameras and cameras on blocked DVRs.

## Monitoring and audit

Administrator access is required.

### GET /api/portal/v1/dashboard

Returns `counts` for users, groups, cameras and servers, plus a `servers` array. Compare each DVR's `lastMetricsAt` with the current time. The `lastMetrics` data reflects the most recent refresh.

### POST /api/portal/v1/dashboard

Send `{"serverId":1}` to refresh one server. The response includes `ok` and `message`. For all unblocked DVRs, omit the body and check `results[].ok` for each `serverId`.

### GET /api/portal/v1/audit

Returns `events` and `pagination`. An event contains `id`, `actorUserId`, `actorLogin`, `action`, `details` and `createdAt`. Use `q` to search actions, details and logins. Filter by exact `action` and numeric user ID in `actor`. The default is 50 events per page, up to 500. For changes made with a static API token, the actor is the token owner.

### Examples

Check whether Portal authorized user 42 to download an archive clip from `entrance-01`.

```bash
curl --fail-with-body --silent --show-error --get \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  --data-urlencode "action=archive.download" --data-urlencode "actor=42" \
  --data-urlencode "q=entrance-01" "$API/audit"
```

The search `q=entrance-01` also matches `entrance-010`. Check the `camera_id` or the full stream name `stream=entrance-01` in each event's `events[].details` string. The same string contains `from` (the start of the requested interval in Unix seconds) and `duration` (in seconds). The IP address may belong to a DVR or proxy.

An `archive.download` event confirms that Portal authorized a regular archive MP4 request. The transfer can still fail afterward. Time-lapse requests and requests using an RBT client token do not generate this event. [Check an export](user-manual/index.en.html#export-watermark).

Use `auth.login` and `auth.login_failed` for sign-ins. For video walls, look for `video_wall.create`, `video_wall.update` and `video_wall.delete`.

## SesameDVR auth-backend API

### GET /api/sesamedvr/auth

**SesameDVR** sends this request to **SesamePortal** before serving video, previews or PTZ controls. An application opening a camera for a user should [request playback URLs](#get-apiportalv1camerasidplayback).

Configure `https://portal.example.org/api/sesamedvr/auth` as the DVR authorization endpoint. The callback carries a playback token in the query string. Use HTTPS and exclude query strings from logs.

| Parameter | Purpose |
| --- | --- |
| `token` | Playback token. Aliases are `auth_token` and `playback_token`. Portal also checks `qs` and the original URI query string for these fields. |
| `name` | Stream name or camera name. Aliases are `camera` and `stream`. If no name is supplied, Portal uses the first path segment of the original URI. |
| `uri` | Original request URI. Alternatives are `path`, `request_uri`, `original_uri` or the `X-Original-URI` header. Used to recognize `/{name}/archive-{from}-{duration}.mp4` for audit logging. |
| `ip` | Viewer's IP as a top-level parameter. A missing or invalid address is denied when IP restrictions apply. |
| `proto`, `dvr` | Protocol or request type, e.g. `hls`, `webrtc`, `rtsp`, `ptz` or `player`. `dvr=true` indicates an archive request. |

Example HLS live authorization check for an account without IP restrictions.

```bash
curl --fail-with-body --silent --show-error --get \
  --data-urlencode "name=entrance-01" --data-urlencode "proto=hls" \
  --data-urlencode "token=$VIEW_TOKEN" "$PORTAL_URL/api/sesamedvr/auth"
```

Portal checks the user, session restrictions and camera access. With a session limit, a valid session token is required. Without a limit, static and daily playback tokens are also accepted. Portal accepts the previous daily token from 00:00 to 05:59 in its time zone. A static administrator token has broader permissions, including authorization for streams not yet registered in Portal. Use each viewer's own token for playback.

| HTTP | Response body | Meaning |
| --- | --- | --- |
| `200` | `ok` | Playback allowed. |
| `200` | `{"allowed_dvr_ranges":[]}` | Live access only. The player hides the archive and timeline. |
| `200` | `{"ptz_allowed":true,"user_id":"42"}` | Check `ptz_allowed` even on `200`. The `user_id` identifies the user in the control queue. |
| `200` | `{"session_recheck":true}` | The DVR must periodically recheck the session. |
| `403` | `denied` | Check token, stream name, IP, session, blocked accounts or cameras and group access. |
| `403` | `archive_denied` | The user cannot access the requested archive media or export. |
| `403` | `protected_segments_required` | IP-restricted HLS requires protected segments. |
| `403` | `session_recheck_required` | WebRTC or RTSP requires session rechecks. |

#### Permissions during playback

- **HLS.** With IP restrictions, enable `segmentTokenAuthEnabled` and segment checks on the DVR. For `hls` and `failover`, Portal expects `protected_segments=1`. A session limit alone does not require this when the IP list is empty. Allow for [HLS authorization caching](sesame-dvr-api.en.md#hls-segment-access).
- **WebRTC and RTSP.** With IP or session restrictions, the DVR must send `supports_session_recheck=1`. With no restrictions, older servers may check access only when connecting. If a recheck fails, the DVR closes the connection. Previously downloaded video remains available to the client.
- **PTZ.** For `proto=ptz`, Portal returns the permission and a stable user ID. With `hideArchive=true`, it also sends `allowed_dvr_ranges: []`. The DVR checks camera support, stream settings, license and queue ownership.
- **Hidden archive.** The DVR may return `200` for `playback_info.json`, `recording_status.json`, `timeline_ranges.json`, `motion_events.json` and `timelapse_segments.json`. The response shows the archive as disabled or contains no intervals. For direct archive HLS requests and MP4 exports, the DVR returns `403`.

#### Image link over the video

For a user with a hidden archive, Portal can return `playerOverlays` for `proto=player`. Set `hidden_archive_player_overlays` in the Portal configuration. No overlays are supplied by default. Percentage offsets and sizes are relative to the video frame.

```php
'hidden_archive_player_overlays' => [[
    'type' => 'imageLink',
    'href' => 'https://video.example.org',
    'imageUrl' => 'https://video.example.org/player/logo.png',
    'target' => '_blank',
    'alt' => 'Video',
    'position' => ['top' => '0%', 'right' => '10%', 'width' => '20%', 'maxWidth' => '500px'],
]],
```

### MP4 watermarks

For each archive or time-lapse export, a compatible DVR separately requests permission with `operation=archive_mp4_export`, `proto=hls`, `dvr=true` and `uri` without the query string. Cached HLS decisions do not apply.

If the camera has `watermarkEnabled=true` and the user has no exemption, Portal returns the login to embed in the video frames.

```json
{"export_watermark":{"login":"demo.viewer","intensity":16}}
```

To [exempt one user from MP4 watermarking](user-manual/index.en.html#watermark-exemption), an administrator can send `PATCH /users/42` with `{"skipMp4Watermark":true}`. The exemption covers archive and time-lapse exports across all accessible cameras. It does not grant archive access or hide the overlay in the player or on a video wall.

When watermarking is off or the user is exempt, a regular authorized export receives `ok`. A hidden archive returns `403 archive_denied`. If a watermark requires a Portal login and an RBT client token is used, the response may be `403 watermark_identity_required`.

## How Portal calls the DVR

**SesamePortal sends the following requests to SesameDVR** using the DVR management token in `X-Management-Token`. To manage cameras through Portal, use the [Portal endpoints](#managing-cameras) and a Portal user token with the required permissions.

| Task | DVR operations |
| --- | --- |
| Check the server and refresh metrics | `GET /api/system/version`, `GET /api/system/status`, `GET /api/streams` |
| Read and synchronize stream settings | `GET /api/streams/{name}`, `POST /api/streams`, `PUT /api/streams/{name}` |
| Explicitly delete a stream and its recordings | `DELETE /api/streams/{name}?purge=true` |

## Errors

For the JSON API, check the HTTP status and `error.code`. The `message` explains the problem. The `/api/sesamedvr/auth` callback has a separate [response table](#sesamedvr-auth-backend-api).

```json
{"error":{"code":"validation_failed","message":"name is required"}}
```

| HTTP | `error.code` | What to check |
| --- | --- | --- |
| `400` | `invalid_json` | Check syntax. Send a JSON object with fields. |
| `401` | `unauthorized` | Check the static token or session and account status. |
| `403` | `forbidden` | Administrator role required. |
| `403` | `ip_denied` | Check client IP and allowed networks. |
| `403` | `session_required` | When session limits apply, request `/playback` within an active session. |
| `404` | `not_found` | Check path, ID and permissions. Inaccessible cameras or another user's wall can also return `404`. |
| `405` | `method_not_allowed` | Verify the HTTP method. |
| `409` | `playback_unavailable` | Check the DVR URL, server block status and stream name. |
| `409` | `login_exists`, `camera_name_exists`, `group_id_exists` | Resolve a duplicate login, camera name or explicit group ID. |
| `419` | `csrf_mismatch` | Refresh the CSRF token for the current session. |
| `422` | `validation_failed`, `invalid_stream_name` | Check required fields, stream name format and referenced IDs. Use `field` and `missingIds` when present. |
| `422` | `invalid_video_wall` | Check `error.reason` for `wall.invalidName`, `wall.invalidGrid`, `wall.invalidSelection` or `wall.cameraUnavailable`. |
| `502` | `dvr_delete_failed` | Check camera mode and DVR stream status before retrying. |
| `500` | `internal_error` | Record the time, method and status for troubleshooting. Exclude credentials. |

## Endpoint index

The index includes full paths. The authorization callback is called by SesameDVR.

| Path | Methods | Section |
| --- | --- | --- |
| `/api/portal/v1` | GET | [GET /api/portal/v1](#get-apiportalv1) |
| `/api/portal/v1/audit` | GET | [GET /api/portal/v1/audit](#get-apiportalv1audit) |
| `/api/portal/v1/cameras` | GET, POST | [/api/portal/v1/cameras](#apiportalv1cameras) |
| `/api/portal/v1/cameras/{camera}` | GET, PUT, PATCH, DELETE | [Linking and updating cameras](#linking-and-updating-cameras) |
| `/api/portal/v1/cameras/{camera}/sync` | POST | [Checking synchronization](#checking-synchronization) |
| `/api/portal/v1/cameras/{id}/playback` | GET | [GET /api/portal/v1/cameras/{id}/playback](#get-apiportalv1camerasidplayback) |
| `/api/portal/v1/dashboard` | GET, POST | [Monitoring and audit](#monitoring-and-audit) |
| `/api/portal/v1/favorites` | GET | [/api/portal/v1/favorites](#apiportalv1favorites) |
| `/api/portal/v1/favorites/{cameraId}` | PUT, POST, DELETE | [/api/portal/v1/favorites](#apiportalv1favorites) |
| `/api/portal/v1/groups` | GET, POST | [/api/portal/v1/groups](#apiportalv1groups) |
| `/api/portal/v1/groups/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/groups](#apiportalv1groups) |
| `/api/portal/v1/groups/{id}/cameras` | GET, PUT, PATCH, POST, DELETE | [Group members and cameras](#group-members-and-cameras) |
| `/api/portal/v1/groups/{id}/children` | GET, POST | [Group members and cameras](#group-members-and-cameras) |
| `/api/portal/v1/groups/{id}/users` | GET, PUT, PATCH, POST, DELETE | [Group members and cameras](#group-members-and-cameras) |
| `/api/portal/v1/me` | GET | [GET /api/portal/v1/me](#get-apiportalv1me) |
| `/api/portal/v1/servers` | GET, POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}/check` | POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}/refresh` | POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/servers/{id}/devices/{action}` | POST | [/api/portal/v1/servers](#apiportalv1servers) |
| `/api/portal/v1/users` | GET, POST | [/api/portal/v1/users](#apiportalv1users) |
| `/api/portal/v1/users/{id}` | GET, PATCH, PUT, DELETE | [/api/portal/v1/users](#apiportalv1users) |
| `/api/portal/v1/users/{id}/static-token` | POST, DELETE | [Static tokens](#static-tokens) |
| `/api/portal/v1/video-walls` | GET, POST | [Video walls: /api/portal/v1/video-walls](#video-walls-apiportalv1video-walls) |
| `/api/portal/v1/video-walls/{id}` | GET, PUT, PATCH, DELETE | [Video walls: /api/portal/v1/video-walls](#video-walls-apiportalv1video-walls) |
| `/api/sesamedvr/auth` | GET | [GET /api/sesamedvr/auth](#get-apisesamedvrauth) |
