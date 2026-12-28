# Shared Video Wall Playback

SesamePortal synchronizes the embedded SesameDVR players. Update both
products to versions that support shared wall controls before enabling
synchronized archive playback.

## Behavior

- One UTC clock controls seeking, pause, playback at 0.5×, 1×, 2×, 4× or 8×,
  and LIVE. Dates use the browser time zone. Open a single camera for its
  own playback controls and audio. Wall players are muted.
- **ECO** next to LIVE requests keyframes only (`economy=idr`) for every live
  and archive tile. Resolution stays the same. Frame rate and bandwidth savings
  depend on the source keyframe interval. The DVR must support IDR playback.
  If IDR is unavailable, the player does not switch to a full stream.
- ECO starts off. Switching modes preserves the shared position, pause and
  speed. A paused live wall reconnects on resume. The setting lasts until you
  leave the wall and does not change saved camera or DVR settings.
- The upper amber lane shows events and the lower green lane shows recordings.
  A mark means at least one camera reported an event or recording at that time.
  If metadata is unavailable, a blank interval does not establish a recording
  gap. Click or tap to seek, drag to pan, and use the wheel or pinch to zoom.
  The visible interval ranges from one minute to 24 hours and starts at 12 hours.
- Fullscreen controls hide when idle. Move the pointer or tap to bring them
  back. Press Escape or use the fullscreen button to exit.
- Use the magnifier in the upper-right corner of a tile to zoom and pan within
  that camera. Switching it off keeps the framing and restores page scrolling.
  The magnifier is off by default. The adjacent link opens the individual player.
- Playback is aligned by time. **Frame accuracy is not guaranteed.** Portal
  allows up to ten seconds of drift during playback before considering a
  correction. A gap or a buffering camera does not stop other cameras.
  A tile with no recording shows a status message until the shared clock
  reaches its next available recording.
- Hidden tabs and offscreen tiles suspend playback. When a tile returns to
  view, Portal rechecks access and joins the current shared position. Until
  then, the tile's recording ranges may be out of date.
- If the DVR does not support shared archive playback, the affected tile
  requests an update when you select the archive. Users with `hide_archive=1`
  only have live controls. Portal sends `dvr=false` and skips range and
  event requests. DVR authorization still applies, including `allowed_dvr_ranges`.

## Embed Bootstrap

Portal mounts `/video-walls/stream?id=W&camera_id=C&controller_id=NONCE`.
With ECO enabled it adds `&economy=idr`; the redirect forwards this value to
the embed. Omit `economy` for normal playback; other values (including arrays)
return HTTP 400. Authorization and `hide_archive` checks are unchanged.
The endpoint checks session, wall ownership, membership, camera access and DVR
block status. The redirect includes the playback token and these fields.

```text
controller_version=1
controller_id=<32 lowercase hexadecimal characters, fresh for each mount>
controller_origin=https://portal.example:5443
hidecontrols=true
dvr=true|false
```

The configured Portal base URL must match its external origin, especially behind
a reverse proxy. The parent expects the origin of the configured DVR server URL.
Do not redirect the embed to a different origin without updating that URL.
Both ends require matching `event.source`, exact `event.origin`, channel and
version. `postMessage` always uses an exact target origin, never `*`.
Tokens and internal error details are not sent through this protocol.

## Messages (Version 1)

Every message is an object with `protocol: "sesame-wall"`, `version: 1`,
`channel: NONCE`, and `type`. Times are Unix seconds, not milliseconds.

| Direction | Type | Additional fields |
| --- | --- | --- |
| Portal to DVR | `hello` | None; asks for capabilities/current state |
| DVR to Portal | `ready` | `archive`: boolean; `events`: boolean capability |
| Portal to DVR | `set` | `revision`, `seek`: nonnegative integers; `mode`: `live` or `archive`; `unix`: positive finite number; `paused`: boolean; `rate`: 0.5, 1, 2, 4, 8 |
| DVR to Portal | `state` | `revision`, `archive`, `mode`, `unix` (actual mapped archive media time, or null), `ready`, `paused`, `rate`, `ended`, `busy`, `error`; optional `videoWidth`, `videoHeight` for caption placement |
| Portal to DVR | `ranges` | `request`: integer; `from`, `to`: nonnegative integer Unix seconds; `0 < to-from <= 86400` |
| DVR to Portal | `ranges` | `request`, `ranges`: array of `{from, duration}`; optional `error` |
| DVR to Portal | `events` | Same `request`, `events`: array of `{from, duration}`; optional `error` |
| DVR to Portal | `activity` | No personal/input data; wakes fullscreen controls (pointer motion throttled to 250 ms) |

Only `state=motion` intervals from `motion_events.json` contribute events.
Recording ranges remain available if the event query fails. Match both
responses by request ID and discard superseded results. Check the `events`
capability in `ready`. Older v1 players can report recordings without events.
Update the DVR player to enable event reporting and pointer activity forwarding.

`revision` must increase. Increment `seek` for a new target, recovery or mode
change; retain it for pause/rate changes. Pending seeks are serialized and
superseded targets are skipped. Pause applies immediately while media loads.
Reports arrive every 500 ms; stale revisions, channels and range request IDs
are ignored. Range requests are coalesced; normal refresh is every 30 seconds.
Wide timeline ranges may be aggregated by DVR, but seek validation is exact.

Stable error codes: `noRecording`, `archiveDenied`, `rangesError`, `eventsError`, `buffering`.
The Portal localizes them. A `ready` handshake is capability detection, not proof
that video is playing; use actual media state and mapped timestamps.
