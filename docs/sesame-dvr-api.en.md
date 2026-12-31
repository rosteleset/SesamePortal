# SesameDVR HTTP API

[Русский](sesame-dvr-api.ru.md) · [SesamePortal API](SESAME-PORTAL-API.en.md) · [OpenAPI](openapi/sesame-dvr.openapi.yaml) · [Swagger UI](https://rosteleset.github.io/SesamePortal/api/dvr/en/swagger.html)

Use the API to embed live video, find a recording by event, export a clip or manage cameras. A DVR request uses the **stream name** (`name`). The examples use `entrance-01`. “Main entrance” is its display name.

[First request](#first-request) · [Live video](#video-and-archive) · [Preview by time](#snapshots-and-previews) · [Archive and MP4](#find-and-download-a-recording) · [Events](#motion-events-and-time-lapse) · [Streams](#streams) · [Recording](#recording-and-templates) · [ONVIF and PTZ](#onvif-and-ptz) · [Access](#playback-authorization) · [Monitoring](#monitoring-and-diagnostics) · [Integrations](#additional-integrations) · [Storage](#storage-and-maintenance) · [Errors](#errors) · [Endpoint index](#endpoint-index)

## First request

| What you have | Where to start |
| --- | --- |
| DVR address and a management token | Call `GET /api/streams` from your server application. The DVR must allow remote management for remote clients. |
| A stream name and playback access | Open `GET /{name}/embed.html` or request `GET /{name}/playback_info.json`. Include the playback token if required. |
| A metrics collector | `GET /metrics` has its [own access settings (Russian)](prometheus-metrics-endpoint.ru.md). |

Set `DVR_TOKEN` (management) and `VIEW_TOKEN` (playback) in your environment as needed. Use HTTPS. Send the management token only from a trusted application in the `Authorization: Bearer …` or `X-Management-Token` header. Keep it out of page scripts, player URLs and logs.

```bash
DVR_URL='https://dvr.example.org'
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $DVR_TOKEN" \
  "$DVR_URL/api/streams"
```

In the `200 OK` response, find the stream in the `streams` array. The examples below show only the fields needed for each task.

```json
{
  "streams": [
    {
      "name": "entrance-01",
      "displayName": "Main entrance",
      "enabled": true,
      "running": true,
      "archiveEnabled": true
    }
  ]
}
```

`enabled` means the stream is enabled in the configuration. `running` means ingest has started. To check **whether recording is progressing**, compare the end of the last [recorded interval](#find-and-download-a-recording) in two successive responses. Check `GET /api/system/version` for the installed version. For playback options, check the stream’s `playback_info.json`.

### Request format

- Replace placeholders in braces with values. For example, `/api/streams/{name}` becomes `/api/streams/entrance-01`. URL-encode each path and query parameter.
- Use `Content-Type: application/json` for JSON. For uploads, send the file bytes with the appropriate media type. Responses may contain extra fields. Treat `0`, `null` and an absent field as distinct values.
- For a protected stream, pass the playback token in the `token` query parameter. Keep the other parameters intact and the URL private. See [playback authorization](#playback-authorization).
- The tables omit tokens for clarity. The examples use `1780300920` for June 1, 2026 at 08:02:00 UTC. Replace this with a time from your archive.

| Where a time is used | Units |
| --- | --- |
| `preview.mp4?time`, `embed.html?from`, `recording_status.json`, `timeline_ranges.json`, `motion_events.json`, `timelapse_segments.json` | Unix seconds. |
| Archive HLS, motion map and time-lapse with `start` and `end` | ISO 8601 date and time with a time zone, for example `2026-06-01T08:00:00Z`. ECO (`idr.m3u8`) also accepts Unix seconds. |
| `archive-{from}-{duration}.mp4` | Start in Unix seconds and **duration** in seconds. |
| `ranges.json` filters, numeric bounds in the ONVIF event log and Flussonic import times | Unix milliseconds, for example `1780300920000`. |

## Video and archive

### Embed a camera on your page

Add `<iframe id="camera"></iframe>` to your page. Build the player URL from the SesameDVR address and the stream name. This example opens a recording from `entrance-01` on a stream that allows playback without a token.

```js
const player = new URL("https://dvr.example.org/entrance-01/embed.html")
player.searchParams.set("dvr", "true")
player.searchParams.set("from", "1780300920")
document.querySelector("#camera").src = player.href
```

For a protected stream, call `player.searchParams.set("token", viewToken)` with the playback token before setting `src`. Omit `from` for live video. Archive playback requires a recording at the requested time and permission to view it.

| Parameter for `GET /{name}/embed.html` | Effect |
| --- | --- |
| `dvr=true` or `dvr=false` | Show archive controls or limit the player to live video. The DVR checks archive permissions. |
| `from` or `start` | Open the archive at a given time. Example — `/entrance-01/embed.html?dvr=true&from=1780300920`. |
| `play_duration` | Requested playback window in seconds, up to 86,400. It does not restrict access. |
| `autoplay=false` | Disable live autoplay. If `from` is set, the player requests the archive separately. |
| `preview=false`, `screenshot=false` | Hide timeline previews or disable the snapshot button. |
| `seek_step=10` | Set the seek step in seconds, from 1 to 86,400. |
| `hidecontrols=true` | Hide player controls. A number sets the delay in seconds before they disappear. |
| `economy=idr` | Request keyframe-only playback (ECO). |

### Choose a playback method

Request `GET /{name}/playback_info.json` with the viewer’s credentials. For a custom player, check `live.hls` and `live.lowLatencyHls`. For WebRTC, compare `webrtc.enabled` (allowed in settings) and `webrtc.available` (available now). Check `webrtc.reason` if unavailable. Use `archive.enabled`, `preview.enabled`, `idr.enabled` and `timelapse.enabled` to decide which controls to show. Check recording coverage separately for the time you need.

| URL | When to use it |
| --- | --- |
| `GET /{name}/live.m3u8` or `GET /{name}/index.m3u8` | Live HLS. For multiple quality variants the response is a master playlist. |
| `GET /{name}/live.fmp4.m3u8` or `GET /{name}/index.fmp4.m3u8` | Live HLS with fMP4 segments, where supported. The DVR serves both URLs. |
| `GET /{name}/live.ts.m3u8` or `GET /{name}/index.ts.m3u8` | Live HLS with MPEG-TS segments, where supported. |
| `GET /{name}/llhls.m3u8` | Low-latency live video in a compatible player when LL-HLS is enabled. |
| `GET /{name}/mpegts` | Continuous MPEG-TS over HTTP, served as `video/mp2t` for VLC and set-top boxes. |
| `GET /{name}/idr.m3u8` | Silent ECO playback. For archive playback, pass both `start` and `end`, up to 12 hours per request. Requires HLS and unencrypted video. |

For MPEG-TS over HTTP, enable HLS and use an unencrypted stream. Supported sources include `udp_multicast_passthrough` and `direct`, `udp_multicast`, `push` or `video_file` with video transcoding to H.264/HEVC or audio in `aac` or `add_aac` mode. Recording is optional.

### WebRTC via WHEP

1. Send an SDP offer to `POST /{name}/whep/` with `Content-Type: application/sdp`. The `201 Created` response contains an SDP answer and the session URL in `Location`.
2. Send additional ICE candidates to that URL using `PATCH /{name}/whep/{session_id}` and `application/trickle-ice-sdpfrag`.
3. When playback ends, call `DELETE /{name}/whep/{session_id}`.

For protected streams, include the playback token with `PATCH` and `DELETE` as well. The `Location` header omits the token. Both requests return `204 No Content` on success.

A `413` response means the SDP offer or ICE fragment exceeds the size limit. If the initial `POST` returns `415`, check whether WHEP supports the stream’s video codec.

## Snapshots and previews

### Get a single frame from the archive

Use `GET /{name}/preview.mp4?time={timestamp}` with the time in **Unix seconds**. This request gets a preview for the `entrance-01` stream at 08:02 UTC on June 1, 2026.

```bash
curl --fail --silent --show-error --get \
  --data-urlencode "token=$VIEW_TOKEN" \
  --data-urlencode "time=1780300920" \
  --output entrance-preview.mp4 \
  "$DVR_URL/entrance-01/preview.mp4"
```

The `200 video/mp4` response contains a single keyframe from the nearest recorded segment. The DVR searches within **10 minutes on either side**. The image may differ from the frame at the exact second requested. To verify coverage at that second, check `recording_status.json`. Enable `mp4Enabled` for MP4 previews. With external authorization the DVR sends `proto=preview` and `dvr=true` even for the latest frame. You do not need to store JPEG previews in advance.

| Task | Request |
| --- | --- |
| Latest available MP4 frame | `GET /{name}/preview.mp4` |
| MP4 frame with timestamp in the path | `GET /{name}/{timestamp}-preview.mp4` |
| Same frame with a UTC date in the path | `GET /{name}/{year}/{month}/{day}/{hour}/{minute}/{second}-preview.mp4` |
| Latest available JPEG | `GET /{name}/preview.jpg` |
| Nearest JPEG to a given Unix second | `GET /{name}/{timestamp}-preview.jpg` |

For the UTC path, use four digits for the year and two for each other component. The example above is `/entrance-01/2026/06/01/08/02/00-preview.mp4`.

JPEG requires `jpegEnabled` and an available JPEG snapshot.

To display the MP4 preview, add `<video id="camera-preview" muted playsinline></video>` to the page. This example uses a stream that allows playback without a token.

```js
const preview = new URL("https://dvr.example.org/entrance-01/preview.mp4")
preview.searchParams.set("time", "1780300920")
document.querySelector("#camera-preview").src = preview.href
```

For `400`, check the time format. For `403`, check playback permission and MP4 access. `404 Preview not found` means there was no suitable preview. For `415`, check the codec and encryption. Encrypted archives do not support MP4 previews. For `503`, retry after the interval in `Retry-After`.

## Find and download a recording

### Check a time interval

To check ten minutes of recordings, request `GET /{name}/recording_status.json`. Pass both `from` and `to` in Unix seconds, with `to` greater than `from`. If either value is missing or invalid, or the end is at or before the start, the DVR may return intervals for the entire archive.

```bash
curl --fail-with-body --silent --show-error --get \
  --data-urlencode "token=$VIEW_TOKEN" \
  --data-urlencode "from=1780300800" \
  --data-urlencode "to=1780301400" \
  "$DVR_URL/entrance-01/recording_status.json"
```

```json
[
  {
    "stream": "entrance-01",
    "archiveEnabled": true,
    "ranges": [{"from": 1780300800, "duration": 600}]
  }
]
```

The result is an array. Find the entry in `[0].ranges` that satisfies `from ≤ time < from + duration`. The example covers 08:00 to 08:10 UTC. If `archiveEnabled=false`, check recording settings and viewer permissions. The DVR can return `200` and an empty list when archive access is restricted. Check `gapReasons` and `unavailableVolumes`, when present, for storage problems.

| What you need | Request |
| --- | --- |
| Recorded portions inside the window | `GET /{name}/recording_status.json?from=1780300920&to=1780300980`. This example returns exactly one minute. |
| A playback timeline | `GET /{name}/timeline_ranges.json?from=1780300800&to=1780301400&bucket=10`. Use `ranges` and `bucketSeconds` to draw the timeline. |
| Entire intervals that overlap the window | `GET /{name}/ranges.json?closed_at_gte=1780300920000&opened_at_lte=1780300980000`. This example returns the full ten-minute recording. |

**Check for a gap in the recording.** Even with `bucket=1`, the timeline can show two four-second clips separated by a seven-second gap as one 15-second interval. To see the gap, request `recording_status.json` for the same window and inspect `[0].ranges`. An interval does not guarantee a frame at an exact timestamp.

### Flussonic-compatible range list

For `GET /{name}/ranges.json`, pass the start of the window in `closed_at_gte` and its end in `opened_at_lte`. The server selects recordings that end at or after the window start and begin at or before the window end. Both filters use **Unix milliseconds**.

```json
{
  "ranges": [
    {
      "from": 1780300800,
      "duration": 600,
      "opened_at": 1780300800000,
      "closed_at": 1780301400000
    }
  ],
  "estimated_count": 1,
  "timing": {}
}
```

`from` and `duration` are **response fields** in seconds. They do not filter requests. A page contains up to 100 intervals by default. Change the page size with `limit`. While `next` is present, pass its value unchanged as `cursor` on the next request and keep the same filters. Use `prev` to go back. Use `sort` to specify order, for example `sort=-from`. Set `resolution` in seconds to merge nearby intervals across small gaps. Use `resolution=0` to check for gaps.

### HLS archive

- `GET /{name}/dvr.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z` requests a playlist between two times. Add `sliding=1` for a sliding playlist. Use `GET /{name}/dvr.fmp4.m3u8` or `GET /{name}/dvr.ts.m3u8` to select the container.
- `GET /{name}/index-{from}-{duration}.m3u8` takes a start time and a duration in seconds. For the same ten minutes, use `index-1780300800-600.m3u8`.

Follow the segment URLs in the playlist, preserving every parameter.

### Export MP4

To save the MP4 on the server or in S3, use the [Flussonic API export](#flussonic-api).

For `GET /{name}/archive-{from}-{duration}.mp4`, specify the start and **duration** in seconds. This request saves one minute starting at 08:02 UTC from an unencrypted archive.

```bash
curl --fail --silent --show-error --get \
  --data-urlencode "token=$VIEW_TOKEN" \
  --output entrance-episode.mp4 \
  "$DVR_URL/entrance-01/archive-1780300920-60.mp4"
```

Each request returns one response. The player splits long archive exports at hour boundaries. Your application can request each part separately. Gaps may shorten the file. The filename reflects the requested interval. For important events, include extra time and verify the start and end of the downloaded video.

| Response | Action |
| --- | --- |
| `200 video/mp4` | Wait for the download to finish and check the file. |
| `403` | Check archive and export permissions and the `mp4Enabled` output. |
| `404 archive_empty` | No recording is available for this interval. Check `ranges`, retention and storage availability. |
| `422 archive_no_usable_video` | The server could not assemble the video. Try another interval and check the DVR log. |
| `422 Unable to watermark this archive` | The required watermark could not be applied. Check the video track, codec and whether the login can be rendered. |
| `503` with `Retry-After` | The server is busy exporting. Wait for the specified interval before retrying. |
| `504` | If the export timed out, request a shorter interval. |

For partial downloads, [check the log](user-manual/index.en.html#archive-export). The `MP4 export skipped segments` warning refers to skipped parts of the recording. A period when no video was recorded may produce no warning.

Encrypted archives require the recipient’s key and DVR permission to transfer content keys temporarily. See [exporting in the player](user-manual/index.en.html#encrypted-playback).

## Motion events and time-lapse

### From an event to a recording

1. Request `GET /{name}/motion_events.json?from=1780300800&to=1780301400` with the viewer’s token. Find `intervals` in the response. Use `bucket` in seconds for an overview. Aggregation can merge nearby events. To find the start of one event, request a narrow window without `bucket`.

```json
{
  "intervals": [
    {"deviceId":"demo-1","state":"motion","from":1780300920,"to":1780300945}
  ]
}
```

2. Select the interval with `state` set to `motion` for the stream. Here motion started at 08:02:00 UTC. [Check video availability](#check-a-time-interval) at that time. The DVR can retain events and video for different periods.
3. Pass `from` to `embed.html?dvr=true&from=1780300920` or [get a preview](#get-a-single-frame-from-the-archive) with `preview.mp4?time=1780300920`. To download one minute starting at the event, use `archive-1780300920-60.mp4`.

While ONVIF motion is in progress, `to` and `duration` in `intervals` are provisional. They can increase on subsequent requests and decrease when the camera reports the actual end of motion. After a restart, the DVR recovers the part of the event up to the last saved confirmation. It excludes downtime.

### Play motion only

Use the same ISO 8601 `start` and `end` values for `GET /{name}/motion_dvr.m3u8` and `GET /{name}/motion_dvr_map.json`. Playback skips long gaps. A short lead-in and tail are included, so nearby events may play together with the pause between them.

Use `motion_events.json` for event times. In the map, `windows` lists the selected intervals and `segments` lists available footage. If no video was recorded, `segments` can be empty. Find the segment whose `mediaFrom` and `mediaTo` cover the player position. Its `archiveFrom` and `archiveTo` give the original recording times. `mediaDuration` is the total playback length.

### Get a time-lapse

1. Check `timelapse.enabled` in `playback_info.json`. Request `GET /{name}/timelapse_segments.json?from=1780300800&to=1780304400`. Check the returned `from` and `to`, `chunkCount`, `rawCount` and `scanComplete`. With no bounds, the server uses the last 24 hours. If the interval exceeds seven days, it keeps the last seven days of the requested window.
2. To play, open `GET /{name}/timelapse.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T09:00:00Z`.
3. To download, request `GET /{name}/timelapse-{from}-{duration}.mp4`. For example, `timelapse-1780300800-3600.mp4` covers one hour of captured footage. The output length depends on frame count and playback rate. The player requests the entire selected time-lapse at once.

## Streams

Use a management token for `/api/streams`. Save the current settings before editing a stream. Keep them out of viewer applications because the source URL and headers may contain credentials.

### Add an RTSP camera

The following `POST /api/streams` request sets up seven days of recording. Replace the sample camera URL with your own. This example assumes that the server already has an Auth Backend configured.

```json
{
  "name": "entrance-01",
  "displayName": "Main entrance",
  "sourceType": "direct",
  "source": "rtsp://camera.example.org:554/live",
  "rtspTransport": "tcp",
  "enabled": true,
  "archiveEnabled": true,
  "retentionDays": 7,
  "authMode": "authBackend"
}
```

Save the body as `camera.json` and run the following command to create the stream on the selected DVR.

```bash
curl --fail-with-body --silent --show-error \
  -H "Authorization: Bearer $DVR_TOKEN" \
  -H 'Content-Type: application/json' \
  --data-binary @camera.json "$DVR_URL/api/streams"
```

On success, the DVR returns `201 Created` and a stream object. Read it back with `GET /api/streams/entrance-01`. Use `name` as the stream identifier in URLs. Use `displayName` for the name shown to users.

Check `enabled` (enabled in the configuration), `running` (ingest started) and `ingestActive` (recent source activity). If recording is enabled, request `GET /entrance-01/recording_status.json` with viewer credentials and confirm that the end of the latest recording interval advances.

### Manage a stream

| Method and path | Purpose |
| --- | --- |
| `GET /api/streams` | List streams in the `streams` array. |
| `GET /api/streams/{name}` | Read the configuration and current state of a stream. |
| `POST /api/streams` | Create a stream. |
| `PATCH /api/streams/{name}` | Update the supplied fields, for example `{"displayName":"North entrance"}`. |
| `PUT /api/streams/{name}` | Update the supplied fields of an existing stream, as with `PATCH`. |
| `POST /api/streams/{name}/start` | Start ingest without changing `enabled`. |
| `POST /api/streams/{name}/stop` | Stop ingest without changing `enabled`. |
| `POST /api/streams/{name}/restart` | Restart ingest. |
| `POST /api/streams/{name}/enable` | Enable the stream in the configuration and start ingest. |
| `POST /api/streams/{name}/disable` | Disable the stream and retain its settings. |
| `DELETE /api/streams/{name}` | Remove the stream configuration. The DVR keeps recordings by default. |
| `GET /api/streams/{name}/logs` | Read the stream log. Use `limit` to restrict the number of entries. |
| `GET /api/streams/{name}/ffprobe` | Read the most recent video and audio probe results. |
| `POST /api/streams/{name}/ffprobe` | Request a new probe of the source. |

In the response to `GET /api/streams/{name}`, `displayName` can be `null`. In that case, use `name` as the label. The `retentionDays` value can be a fraction of a day. For example, `0.5` means 12 hours.

**Before changing transcoding settings**, read the current settings with `GET /api/streams/{name}`. Both `PATCH` and `PUT` replace the entire `videoTranscode` object when you include it. Sending only `{"videoTranscode":{"fps":15}}` resets `mode` to `none` and disables transcoding. To change only the frame rate, include the current mode and all other transcoding settings you want to keep alongside `fps`.

### Change the stream host and its ONVIF devices together

By default, `PATCH` and `PUT /api/streams/{name}` change only the stream. If the camera moves to a new IP address or hostname, event delivery from the old ONVIF address may stop.

1. Send the new `source` and `"onvifHostChange":"ask"` in the same request to check for linked devices. For example, send `PATCH /api/streams/entrance-01` with `{"source":"rtsp://camera-new.example.org/live","onvifHostChange":"ask"}`.
2. If no devices match, the DVR **saves the changes immediately** and returns `200`. For `direct` and `hls_passthrough`, it checks enabled devices linked to the stream with events enabled, the old host and the same connection route (direct or through the same agent). Changing only the port, path or password does not trigger a prompt.
3. A `409 onvif_host_change_requires_confirmation` response means nothing has been saved yet. Show the user `change.oldHost`, `change.newHost` and `change.devices`. Each device’s `otherStreams` lists other streams that receive its events.

If the user approves, repeat the request, replacing `"ask"` with the complete, unchanged `change` object from the response. The DVR saves the stream and all listed ONVIF host changes together, preserves ONVIF service ports and restarts active subscriptions. Other streams keep their video URLs.

To change only the stream, repeat the request without `onvifHostChange`. To cancel, do not repeat it. For `409 config_changed`, read the current settings and obtain fresh confirmation. For `409 onvif_device_already_exists`, check which device already uses the new address. In either case, the settings remain unchanged.

### Source types

| `sourceType` | What to provide |
| --- | --- |
| `direct` | Set `source` to an RTSP or HTTP(S) URL. For RTSP, set `rtspTransport` to `tcp` or `udp`. For HLS with fMP4 segments, use the HTTP(S) playlist URL. |
| `udp_multicast` | MPEG-TS over UDP or RTP, for example `udp://@239.10.10.10:5000` or `rtp://239.10.10.10:5000`. |
| `udp_multicast_passthrough` | The same UDP or RTP URLs for MPEG-TS ingest without transcoding. |
| `hls_passthrough` | An HTTP(S) URL for an HLS playlist with MPEG-TS segments. |
| `push` | Publish settings in the `push` object. See [setting up an external publisher](#ingest-from-an-external-publisher). |
| `image` | The `source` returned by the JPEG upload. |
| `video_file` | The `source` returned by the MP4 or WebM upload. Playback loops continuously. |

For `image` and `video_file`, upload the file under the intended stream name first. Copy the full `source` value from the response into the stream creation or update request. These source types do not support long-term recording.

| Method and path | Request body |
| --- | --- |
| `PUT /api/streams/{name}/static-image` | JPEG up to 15 MB. |
| `PUT /api/streams/{name}/static-video` | MP4 or WebM up to 250 MB. |
| `PUT /api/streams/{name}/transcode-overlay/{overlay_id}` | An image up to 20 MB to overlay on the video. |

### Fallback sources

If you can reach the same camera at a second address, add it to `fallbackSources`. The following `PATCH /api/streams/entrance-01` body adds a backup RTSP source.

```json
{
  "fallbackSources": [
    {
      "sourceType": "direct",
      "source": "rtsp://backup.example.org:554/live",
      "switchAfterInputAbsentSec": 12,
      "switchAfterVideoAbsentSec": 18
    }
  ]
}
```

Include every fallback you want to keep. This example switches sources after 12 seconds without input or 18 seconds without video. Check the saved list and, when available, `sourceFailover` in `GET /api/streams/entrance-01`. Fallback sources belong to the same stream. To record on a second DVR, see [failover between DVRs](#failover-between-dvrs).

### Outputs and media processing

Enable the required outputs on each stream.

| Field | What it enables |
| --- | --- |
| `hlsEnabled` | Live and recorded video over HLS. |
| `lowLatencyHlsEnabled` | Live LL-HLS for compatible sources. |
| `webrtcEnabled` | WebRTC playback via WHEP. |
| `playbackApiEnabled` | Access to stream information and recording intervals. |
| `mp4Enabled` | MP4 exports and video previews. |
| `jpegEnabled` | JPEG snapshots. |
| `embedPlayerEnabled` | The embedded player. Also enable the playback API and the selected media output. |

Use `rtspOutput` for RTSP output or `udpMulticastOutput` to relay MPEG-TS on the local network. For `direct` and `udp_multicast` streams without recording, set `onDemand=true` to start ingest when a viewer requests the stream.

- **Video.** In `videoTranscode`, configure `mode` (`h264` or `hevc`), `profile`, `level`, `refs`, `bFrames` and `fps`. Both `cbr` and `vbr` values of `rateControl` require `bitrateKbps`. Set `deinterlace` to one of the strings `off` (default), `on`, `on_double_rate`, `adaptive` or `adaptive_double_rate`. For `fieldOrder`, use `auto` (default), `tff` (top field first) or `bff` (bottom field first). For example, `{"videoTranscode":{"mode":"h264","deinterlace":"on"}}` enables H.264 transcoding with deinterlacing.
- **Audio.** Set `audioCodec` to `none`, `copy`, `aac`, `add_aac` or `copy_aac_webrtc_g711`. The last option preserves AAC for HLS and recording and supplies G.711 on demand for WebRTC. For AAC, specify `audioSampleRate` in Hz. Supported values are `8000`, `16000`, `24000` and `48000`.

**Audio gain.** To boost quiet audio by 6 dB, send this body to `PATCH /api/streams/entrance-01`.

```json
{"audioCodec":"add_aac","audioGainDb":6}
```

Set `audioGainDb` to a number between −30 and +30 dB without quotation marks. Use `0` to disable gain adjustment. Nonzero gain requires `aac` or `add_aac` and a compatible `direct`, `udp_multicast`, `push` or `video_file` source. Gain adjustment is unavailable for SRT streams from SesameAgent or for encrypted passthrough. When switching to audio copy mode, reset the gain in the same request.

### Bulk operations

Send `POST /api/streams/bulk` with a list of stream names and one action. Supported actions are `start`, `stop`, `enable`, `disable` and `delete`.

```json
{"action":"start","names":["entrance-01","entrance-02"]}
```

The `202 Accepted` response includes the job `id` and `pollUrl`. Poll `GET /api/streams/bulk/{id}` until the job finishes. Compare `ok` and `failed` and inspect `results` for each stream. A job marked `completed` may still contain individual failures.

With `action: "delete"`, the DVR keeps recordings by default. Set `"purgeArchive": true` only to delete the recordings of **all selected streams**. For each row with `status: "ok"`, check `result.deleted` and `result.purge.status`. The bulk job can finish while [archive deletion](#delete-a-stream-and-its-recordings) is still queued.

### Delete a stream and its recordings

By default, `DELETE /api/streams/{name}` removes the configuration and keeps the recordings. Use `stop` to pause ingest or `disable` to switch off the stream and keep its settings.

**Deleting recordings is irreversible.** To remove the archive along with the stream, add `?purge=true` or `?purgeArchive=true`. Check both the HTTP status and the response body.

| Outcome | Response | What to check |
| --- | --- | --- |
| Configuration removed | `200`, `deleted: true`, `archivePurged: false`, `purge.status: "skipped"` | Files remain on the volumes or in S3. |
| Local archive purge requested | `200`, `deleted: true`, `archivePurged: true`, `purge.status: "queued"` | The DVR accepted the job. Space becomes available as files are deleted. |
| S3 archive purge requested | `202`, `deleted: false`, `archivePurged: false`, `purge.status: "queued"` | The DVR disabled the stream. It removes the configuration after deleting the known S3 objects and local files. |

If an S3 purge takes longer than expected, keep the volume settings and check object deletion permissions. The DVR retries and resumes after a restart. While the purge is pending, a request to delete only the configuration returns `409 s3_purge_pending`. Use `GET /api/streams/{name}` to check whether the stream still exists. See [archive actions in the interface](user-manual/index.en.html#archive-actions).

## Recording and templates

### Recording and events

| Field | Purpose |
| --- | --- |
| `archiveEnabled` | When `false`, recording stops and the player receives an empty list of intervals. Regular age-based local cleanup skips this stream until the value returns to `true`. |
| `retentionDays` | Number of days or a duration string such as `14d`, `6h` or `180m`. |
| `archivePackEnabled` | Group multiple segments into a file. Defaults to `false`. S3 requires local buffering for this feature. |
| `archivePackMinutes` | Target length of a grouped file, in minutes. Integer from 1 to 60, default `5`. |
| `eventArchiveRetentionEnabled` | Keep event footage for an additional period. Requires motion events from the camera. |
| `eventArchiveMaxAge` | Additional retention after `retentionDays` expires, for example `7d`. |
| `eventArchiveMaxBytes` | Maximum bytes of event footage per stream. The limit may shorten effective retention. |
| `eventArchiveMaxDuration` | Retained for compatibility. Cleanup uses the age and size of event recordings. It does not enforce a limit on their combined duration. |
| `eventArchivePaddingBeforeMs`, `eventArchivePaddingAfterMs` | Milliseconds of footage to keep before and after each event. |
| `timelapseEnabled`, `timelapseFramesPerHour`, `timelapseRetentionDays`, `timelapsePlaybackFps` | Enable time-lapse recording and set frames per hour, retention and playback frame rate. |

**Before reducing retention**, compare current and proposed settings. Updating a stream with `PATCH` or `PUT` may make older recordings eligible for deletion. Export any footage you need to keep first.

The following `PATCH /api/streams/entrance-01` example keeps continuous video for seven days and motion footage for up to 30 additional days. It also retains five seconds before and after each event.

```json
{
  "archiveEnabled": true,
  "retentionDays": 7,
  "eventArchiveRetentionEnabled": true,
  "eventArchiveMaxAge": "30d",
  "eventArchivePaddingBeforeMs": 5000,
  "eventArchivePaddingAfterMs": 5000
}
```

The maximum age of event footage in this example is **37 days** (7 + 30). For a total of 30 days with the same continuous recording period, set `"eventArchiveMaxAge": "23d"`. If you use ONVIF, retain the event log for the full period. See the [retention example](user-manual/index.en.html#events).

To [group segments on a local disk](user-manual/index.en.html#archive-packs), send the following fields to `PATCH /api/streams/entrance-01`.

```json
{
  "archivePackEnabled": true,
  "archivePackMinutes": 5
}
```

The same fields are available in stream templates. The change applies to new recordings. Make sure recording is enabled for the stream.

To check for events, request `GET /{name}/motion_events.json`.

### Templates

**Before saving**, review all linked streams. A template can reduce retention for several cameras at once. Use `preview` to check the impact before applying the settings with `PUT`.

| Method and path | Purpose |
| --- | --- |
| `GET /api/stream-templates` | List templates and supported parameters. |
| `GET /api/stream-templates/{name}` | Read `settings`, linked streams and the `revision`. |
| `POST /api/stream-templates/{name}/preview` | Calculate the impact of a change without saving it. |
| `PUT /api/stream-templates/{name}` | Create a template or replace its entire `settings` object. |
| `DELETE /api/stream-templates/{name}` | Delete an unused template. You can pass the version in the `revision` query parameter. |

1. Read the template. To change only the retention period, copy the full `settings` object, edit `retentionDays` and check the JSON before sending it. The preview lists affected streams and does not show individual field changes.
2. Submit the proposed settings to `preview`. For a new template, you can start with `{"settings":{"archiveEnabled":true,"retentionDays":14}}`.
3. Check `changedStreams` for affected streams and `restartStreams` for those that will restart. The `retentionReducedStreams` list covers reductions in continuous and time-lapse retention. Compare additional retention for events separately.
4. Send the same settings and the returned `revision` in `PUT`. If you receive `409 config_changed`, read the template again and repeat the preview. After saving, check `runtimeErrors`.

Assign the template with `PATCH /api/streams/entrance-01`. The `inherit` array removes local overrides for the listed fields.

```json
{"template":"entrances","inherit":["archiveEnabled","retentionDays"]}
```

To inherit event retention as well, define it in the template’s `settings` and include the corresponding fields in `inherit`. For example, to keep continuous video at the entrance for 30 days while inheriting additional retention and event padding from the template, use the following `PATCH` body.

```json
{
  "template": "entrances",
  "retentionDays": 30,
  "inherit": [
    "eventArchiveRetentionEnabled", "eventArchiveMaxAge", "eventArchiveMaxBytes",
    "eventArchivePaddingBeforeMs", "eventArchivePaddingAfterMs"
  ]
}
```

Read the stream back and verify the retention periods. For S3 volumes, see [recording to S3](#recording-to-s3).

## ONVIF and PTZ

Use a management token to configure ONVIF. To send PTZ commands from the player, the viewer needs permission to control the camera. The stream `name` and device `id` can differ.

### Find and link a device

1. Request `GET /api/onvif/devices`. The DVR returns 50 devices by default. Start at `page=1` and set `pageSize` to at most 200. Process `devices` on each page through `totalPages`. Use `q` for text search or an event status filter.
2. If the device is missing, send `POST /api/onvif/devices/scan-stream` with `{"name":"entrance-01","dryRun":true}`. This checks a configured stream without saving changes. To search all configured sources, use `POST /api/onvif/devices/scan`. **A full scan saves results** and may update existing links.
3. To add or link a device, send the stream name and ONVIF settings to `POST /api/onvif/devices/ensure-stream`. Verify the port and path against the camera settings. If required, add `username` and `password` to `device` for ONVIF authentication. Check `created` in the response and save `device.id`.

```json
{
  "name": "entrance-01",
  "device": {
    "port": 80,
    "path": "/onvif/device_service",
    "eventsRetentionDays": 37,
    "eventsPullIntervalMs": 2000
  }
}
```

| Method and path | Purpose |
| --- | --- |
| `POST /api/onvif/devices` | Add a device manually. Supply `host`, `port`, `path` and the camera credentials. |
| `PATCH /api/onvif/devices/{id}` | Update device settings. |
| `PUT /api/onvif/devices/{id}` | Update an existing device in the same way. |
| `POST /api/onvif/devices/{id}/check` | Check connectivity and refresh device information. Inspect `lastStatus` and `lastError`. |
| `POST /api/onvif/devices/capabilities/check` | Query services such as Events and PTZ. Send `{"ids":["demo-1"]}` and inspect `devices`, `failed` and `missingIds`. |

**Removing device links.** Before removing a device, check which streams rely on its events and PTZ controls. `DELETE /api/onvif/devices/{id}` removes a device from the configuration. For multiple devices, use `POST /api/onvif/devices/bulk` with `action` set to `delete` and an `ids` array. Send at most 200 IDs per request when checking capabilities, managing subscriptions or removing devices in bulk.

### Motion events and subscriptions

First check whether the camera supports events and PullPoint. Configure the detection zone separately from the DVR subscription.

**Changing the detection zone on the camera.** Request `GET /api/onvif/devices/{id}/motion`. Check `enabled`, `fullFrame` and `canModify` to see whether detection is on, covers the entire frame and can be changed. Leave the settings as they are if you need to preserve the current zone. Sending `PUT /api/onvif/devices/{id}/motion` with `{"enabled":true,"area":"full_frame"}` enables detection across the entire frame. You can omit `area`. This method cannot define a custom zone. Sending `{"enabled":false}` disables the camera’s detector.

| Method and path | Purpose |
| --- | --- |
| `POST /api/onvif/devices/{id}/events/subscribe` | Start a DVR event subscription. |
| `GET /api/onvif/devices/{id}/events/status` | Check subscription status. |
| `GET /api/onvif/devices/{id}/events` | Read the paginated event log with filters. |
| `POST /api/onvif/devices/{id}/events/unsubscribe` | Stop a subscription. |
| `GET /api/onvif/events/subscriptions` | Review subscriptions for all devices. |
| `POST /api/onvif/events/subscriptions/bulk` | Send `{"action":"start","ids":["demo-1","demo-2"]}` or set `action` to `stop`. Inspect `failed` and each entry in `results`. |

To find devices with subscription errors, request `GET /api/onvif/devices?page=1&pageSize=100&q=events%3Aerror`.

**Time in the ONVIF event log.** Numeric timestamps use **Unix milliseconds**, even for fields without an `Ms` suffix. ISO 8601 timestamps with a time zone are also accepted. The `from` and `to` bounds are inclusive. The `after` and `before` bounds are exclusive. This example requests ten minutes of events.

```bash
curl --fail-with-body --silent --show-error --get \
  -H "Authorization: Bearer $DVR_TOKEN" \
  --data-urlencode "from=1780300800000" \
  --data-urlencode "to=1780301400000" \
  --data-urlencode "page=1" --data-urlencode "pageSize=50" \
  --data-urlencode "timeline=true" \
  "$DVR_URL/api/onvif/devices/demo-1/events"
```

The response includes the current page in `events` and the page count in `totalPages`. With `timeline=true`, the DVR also returns `timelineEvents`. Use `timelineFrom` and `timelineTo` to set a separate timeline window. To display events to viewers, use `GET /{name}/motion_events.json`, which takes time bounds in **seconds**.

**Clearing the log is irreversible.** `DELETE /api/onvif/devices/{id}/events` clears saved events. Use `unsubscribe` to stop receiving events without clearing the log.

### Control a PTZ camera

An administrator requests `GET /api/streams/{name}/ptz_devices` and selects a device from `devices`. For a linked device, send `{"ptzEnabled":true,"ptzDeviceId":"demo-1","ptzTurnSeconds":60}` to `PATCH /api/streams/entrance-01`. A control turn can last from 1 to 3600 seconds. The default is 60.

The viewer checks `enabled`, `allowed`, `configured` and `supported` via `GET /{name}/ptz.json`. If information is still pending, check `capability_status` and `retry_after_ms`. Send JSON to `POST /{name}/ptz/{action}` with viewer credentials. In a browser, send commands from a page with the same scheme, host and port as the DVR.

1. Call `session` with `{}`. Keep `session_id` and `browser_token` if issued. Include them in the body of subsequent commands for this session.
2. Call `join`. If `state` is `waiting`, show `position` and poll `status`. Keep the session active by sending requests less than 15 seconds apart.
3. Wait for `state=owner` and `ready=true`. Use the returned `lease`. Increment the integer `seq` for every `move`, `step` and `stop` command. To move, supply all three axes `x`, `y` and `z` (pan, tilt and zoom), each between −1 and 1. At least one value must be nonzero.
4. To end movement, send `stop` with the current `lease` and the next `seq`. Then call `leave` to release control.

Example `step` body. Substitute the current session values. Omit `browser_token` if the server did not issue one.

```json
{"session_id":"demo-session","browser_token":"demo-browser","lease":"demo-turn","seq":1,"x":0.2,"y":0,"z":0}
```

If the DVR returns `ptz_stale_lease`, stop sending movement commands and request `status`. After `ptz_session_expired`, create a new session. Never replay a movement command automatically after losing control.

## Playback authorization

Management and viewer permissions are separate. Choose an `authMode` for each stream.

| Value | How to connect |
| --- | --- |
| `none` | Playback is public without a token. Use this only for streams intended for public access. |
| `static` | Pass the stream token in the `token` query parameter. |
| `authBackend` | Pass a viewer token in `token`. The external service checks whether the viewer may perform the requested operation. |

A stream inherits settings it does not override from its template or the server. For `authBackendUrl`, the stream takes precedence over the template, then the server. Send `{"authBackendUrl":null}` to remove a local URL override. Check the result in `effectiveAuthBackendUrl`.

### Connect an external authorization service

The DVR sends a `GET` request to the configured URL. Evaluate `name` (stream), `token`, `ip`, `proto`, `dvr` (archive flag) and `operation` when present. For example, `proto=hls` indicates HLS playback and `proto=webrtc` indicates a WebRTC connection. Use HTTPS and keep tokens out of logs.

| Service response | Result |
| --- | --- |
| `200 OK` with the body `ok` | Playback allowed. |
| `200 OK` with `{"allowed_dvr_ranges":[]}` | Live video allowed, archive hidden. |
| `403 Forbidden` | Access denied. |
| Service unavailable or timeout | The DVR rejects the request. |

**Return HTTP 403 to deny access.** For ordinary playback, a successful HTTP status with a body such as `{"allowed":false}` does not deny access. An empty `allowed_dvr_ranges` hides the archive. A nonempty array does not limit playback to the listed intervals.

To grant `proto=ptz`, return HTTP 200 and `{"ptz_allowed":true,"user_id":"viewer-42"}`. Use a stable, nonempty string for the user ID. A plain `ok` does not grant PTZ.

If the DVR sends `supports_session_recheck=1`, the service can return `{"session_recheck":true}` to request periodic checks. For WebRTC/WHEP sessions with this flag, the DVR contacts the service approximately every 25–30 seconds. A denial terminates that connection. The player may reconnect or try HLS.

For each MP4 download of archive footage or a time-lapse, the DVR requests separate permission with `operation=archive_mp4_export`, `proto=hls` and `dvr=true`. The DVR bypasses the playback authorization cache for this check. Compatible Portal versions can provide the login to watermark the file. Watermarking requires a single H.264 or HEVC video track. If a mandatory watermark fails, the DVR does not release an unmarked copy. See [MP4 watermarks in SesamePortal](SESAME-PORTAL-API.en.md#mp4-watermarks). A direct RBT integration also supports a JSON-RPC authorization response with `"result":true`.

### HLS segment access

By default, the DVR validates the token at playlist request time. Administrators can enable `segmentTokenAuthEnabled` to validate segment and initialization file requests as well in `static` and `authBackend` modes. If a web server serves media directly, verify that it applies the same access policy.

Use the playlist URLs **with all query parameters intact**, including for byte-range requests. Set `authBackendCacheTtlSeconds` to control how long HTTP Auth Backend decisions are cached. The range is 1–3600 seconds, default 60. The period starts when access is granted. A playlist and its segments may use the same authorization decision. Changing permissions in Portal does not clear the DVR cache.

## Monitoring and diagnostics

If a camera stops recording, check ingest activity, available storage and the end time of the latest recording. If recordings exist but playback fails, check viewer permissions and `GET /{name}/playback_info.json`.

### Monitoring

| Method and path | Purpose |
| --- | --- |
| `GET /api/system/version` | Installed DVR version. |
| `GET /api/system/features` | Server diagnostic flags. Use `GET /{name}/playback_info.json` for playback options on a specific stream. |
| `GET /api/system/status` | Current DVR status. |
| `GET /api/system/history` | Metrics for the period specified by `range` (default `1h`). Select data with comma-separated `groups` and `fields`. |
| `GET /api/system/stream-bitrate-history` | Stream bitrate history for the period specified by `range` (default `24h`). |
| `GET /api/system/transcoding` | Transcoding status. Set `history=1` to request history. |
| `GET /api/sessions` | Viewer sessions. |
| `GET /api/push-ingest/sessions` | Incoming publications and authorization failures in `sessions` and `authFailures`. |
| `GET /api/logs` | Server log in `logs`. Set `limit` from 1 to 1000, default 300. |
| `GET /metrics` | OpenMetrics data for Prometheus when enabled. See [access settings in Russian](prometheus-metrics-endpoint.ru.md). |

Both history endpoints accept `max_points`, the requested number of data points. The default is 2,400. The server limits positive values to the range 100 to 20,000. For example, it treats `max_points=10` as 100, so you may receive more than ten points.

**GPU monitoring.** `GET /api/system/transcoding` returns the latest sample. Before the first measurement, `sample=null`. Treat the data as stale if `ageMs` exceeds 15,000. The DVR polls NVIDIA GPUs only while NVENC is encoding video. Calling this endpoint does not start GPU polling.

After the last NVENC encoder stops, the next sample normally contains `sample.cards=[]` and `sample.error=null`. Metrics for other video encoders remain in `sample.streams`.

### Bitrate and logs for one stream

For bitrate history, choose `1h`, `6h`, `24h` (default) or `7d`. The server returns multiple streams. The `name` query parameter does not filter results. This `jq` example selects a stream on the client and prints Unix milliseconds and bits per second.

```bash
curl --fail --silent --show-error \
  -H "Authorization: Bearer $DVR_TOKEN" \
  "$DVR_URL/api/system/stream-bitrate-history?range=1h&max_points=300" |
  jq -r '.samples[] | .unixMs as $t | .streams[] | select(.name == "entrance-01") | [$t,.bitsPerSecond] | @tsv'
```

To read one stream’s log, use `GET /api/streams/{name}/logs?limit=100`. The server log at `GET /api/logs` ignores `level`, `source` and `query`. A client-side search covers only the entries returned.

## Additional integrations

### Ingest from an external publisher

To receive video from an encoder, set `sourceType` to `push`. The following `POST /api/streams` body creates a stream for an external SRT publisher. This example assumes that external playback authorization is already configured on the DVR.

```json
{
  "name": "gate-01",
  "sourceType": "push",
  "push": {"publisherKind":"external","transport":"srt","streamName":"gate-01"},
  "enabled": true,
  "authMode": "authBackend"
}
```

For RTMP or SRT, request a new publishing token with `POST /api/streams/{name}/push-token/rotate`. Update the publisher after rotating the token. For a fallback source, use `POST /api/streams/{name}/source-fallbacks/{index}/push-token/rotate`. Fallback numbering starts at 1.

Use `publish.url` from the primary source token rotation response. Share it only with the publisher’s administrator. After connection, check `GET /api/push-ingest/sessions` and verify incoming data with `GET /api/streams/gate-01`.

**RTSP publishing.** When creating a stream, set `transport: "rtsp"` and `streamName` in `push`. If you omit `path`, the DVR uses the stream name. For password authentication, set `push.authMode` to `staticCredentials` and supply `username` and `password` inside `push`. New publishers default to `none` if `push.authMode` is omitted. The top-level `authMode` controls viewer access. See the [publisher setup guide in Russian](external-push-ingest.ru.md).

### Cameras that connect to the DVR

You can create a recording stream for a [compatible camera](user-manual/index.en.html#cameras) already connected to this DVR. You need DVR management access and the `vendor-agent` option. Use a management token for requests to `/api/`.

| Integration | Devices | Streams or channels |
| --- | --- | --- |
| Sesame | `GET /api/agent-ingress/sesame/cameras` | `GET /api/agent-ingress/sesame/cameras/{id}/streams` |
| IPEYE | `GET /api/agent-ingress/ipeye/cameras` | `GET /api/agent-ingress/ipeye/streams` |
| Flussonic | `GET /api/agent-ingress/flussonic/agents` | `GET /api/agent-ingress/flussonic/agents/{id}/streams` |
| UMEye | `GET /api/agent-ingress/umeye/agents` | `GET /api/agent-ingress/umeye/agents/{id}/streams` |

**Select a camera or channel.** For Sesame, use `cameras[].id` for `{id}`. For Flussonic and UMEye, use `agents[].id`. For Flussonic, check that `allowed` is `true`. For these three integrations, `streams[]` lists existing DVR streams. If you find the stream you need, use its `name` and skip to the verification step.

For IPEYE, `streams[]` lists channels across all cameras. Match the channel’s `cloudId` to the camera’s `deviceId`. Select the desired `channel` with both `configured` and `enabled` set to `true`. Use the channel’s full `id` for `{stream_id}`.

**Create the stream.** Send a unique DVR stream `name` and an optional `displayName` in the JSON body. When specifying `source`, use an RTSP URL allowed for the selected channel on that device.

| Method and path | Request details |
| --- | --- |
| `POST /api/agent-ingress/sesame/cameras/{id}/streams` | The camera must be online. The DVR retrieves RTSP and ONVIF settings automatically. Omit `source`. The stream `name` defaults to the camera `id`. |
| `POST /api/agent-ingress/ipeye/streams/{stream_id}` | Both `name` and `source` are required. |
| `POST /api/agent-ingress/flussonic/agents/{id}/streams` | `name` is required. Supply `source` to override the default URL. |
| `POST /api/agent-ingress/umeye/agents/{id}/streams` | Both `name` and `source` are required. |

Example request body for IPEYE. Replace the address and path with your own.

```json
{
  "name": "gate-02",
  "displayName": "Gate 2",
  "source": "rtsp://192.0.2.21:554/live/main"
}
```

**Verify ingest and recording.** Read `stream.name` from the `201 Created` response. Call `GET /api/streams/{name}` and check that both `ingestActive` and `archiveEnabled` are `true`. Then use viewer credentials to request `GET /{name}/recording_status.json` twice, a short time apart. In `[0].ranges`, verify that the end of the latest recording interval (`from + duration`) advances.

### SesameAgent v2

The `edge_agent` option is required. The administrator’s application creates an invitation on the DVR. The remote site owner uses it to connect the agent.

1. Send `POST /api/agents/pairing-invitations` with the DVR URL reachable by the agent and the invitation lifetime in seconds.

   ```json
   {
     "serverUrl": "https://dvr.example.org",
     "displayName": "Warehouse",
     "ttlSeconds": 900
   }
   ```

2. From the `201 Created` response, securely share the one-time `pairingInvitation.pairingCode` with the agent owner. After connection, get the agent `id` from `GET /api/agents`.
3. Call `GET /api/agents/{id}/streams`. Use the selected camera’s `localStreamId` for `{stream_id}`. For an SRT camera, create a DVR stream with `sourceType: "push"`, `push.publisherKind: "agent"` and `push.transport: "srt"`. Set `push.streamName` to the DVR stream name.
4. Create the binding with `PUT /api/agents/{id}/bindings/{stream_id}`. Use the same stream name for `serverStreamName` and the camera’s `publishTransport` for `approvedTransport`. Match the encryption settings announced by the agent. This example uses a camera without encryption.

   ```json
   {"serverStreamName":"demo-hall","approvedTransport":"srt","encryptionRequired":false}
   ```

5. When relinking, check `enabled` on the **DVR stream itself**. If it is disabled, call `POST /api/streams/{name}/enable` to resume ingest. Use the DVR name from `serverStreamName`.
6. Verify the link and incoming video. Remote commands require separate permission from the site owner.

| Method and path | Purpose |
| --- | --- |
| `GET /api/agents/pairing-invitations` | List invitations. |
| `GET /api/agents/pairing-invitations/{id}` | Read invitation status and expiration. |
| `DELETE /api/agents/pairing-invitations/{id}` | Revoke an invitation. |
| `GET /api/agents/{id}` | Read agent details. |
| `PATCH /api/agents/{id}`, `PUT /api/agents/{id}` | Update agent settings. |
| `GET /api/agents/{id}/bindings` | List stream bindings. |
| `GET /api/agents/{id}/bindings/{stream_id}` | Read a single binding. |
| `DELETE /api/agents/{id}/bindings/{stream_id}` | Remove a binding and disable the linked DVR stream. Relinking alone does not enable it. |
| `GET /api/agents/{id}/streams/{stream_id}/snapshot.jpg` | Get a camera snapshot if management is allowed. |
| `GET /api/agents/{id}/streams/{stream_id}/onvif/events` | Read ONVIF events for an agent stream. |
| `POST /api/agents/{id}/diagnostics` | Request diagnostics. |
| `GET /api/agents/{id}/logs` | Read the agent log. |
| `POST /api/agents/{id}/revoke` | Revoke the agent’s permission to connect. |
| `DELETE /api/agents/{id}` | Remove the agent. |

Agent developers can refer to the [SesameAgent v2 protocol in Russian](edge-agent-api.ru.md). The agent itself uses `POST /api/agent/v2/pair` for one-time pairing and `GET /agent/v2/connect` for the WebSocket connection. Keep the DVR management token on the management side.

### Dahua Auto Register

The device needs Auto Register support. The DVR requires the NetSDK gateway on Linux x86-64 and the `vendor-agent` option. The camera or recorder connects to the DVR using its Device ID.

| Method and path | Purpose |
| --- | --- |
| `GET /api/agent-ingress/dahua/agents` | Inspect the gateway and devices. Check `available`, `enabled`, `running` and the `agents` array. |
| `PATCH /api/agent-ingress/dahua/settings` | Set `enabled`, `bindAddress` and a TCP `port` from 1024 to 65535. |
| `POST /api/agent-ingress/dahua/agents` | Register a device. Required fields are `id`, `username` and `password`. |
| `PATCH /api/agent-ingress/dahua/agents/{id}` | Update the device. Changing the username or the `peerIp` restriction requires the password. |
| `GET /api/agent-ingress/dahua/agents/{id}/streams` | List device streams and the channels in use. |
| `POST /api/agent-ingress/dahua/agents/{id}/streams` | Create a stream with recording for a selected channel. |
| `DELETE /api/agent-ingress/dahua/agents/{id}` | Unlink the device. If streams are still linked, expect `409 agent_has_streams`. |

For a multichannel recorder, check `channelCount` after it connects. On versions with channel selection, specify `channel` between 1 and 256. The default is channel 1. Give each channel a separate stream name.

Example body for `POST /api/agent-ingress/dahua/agents/demo-nvr/streams` to use recorder input 4.

```json
{"name":"entrance-04","displayName":"Driveway","channel":4}
```

The `201 Created` response includes `{"stream":{"name":"entrance-04","channel":4}}`. If you receive `422 invalid_dahua_channel`, check the number against the recorder’s input count.

### Flussonic API

The prefixes `/streamer/api/v3` and `/flussonic/api/v3` are equivalent. Use a SesameDVR management token. Compatibility covers the operations listed below.

**Before changing `dvr.expiration`**, check the retention period in seconds. Reducing the period may result in deletion of older recordings.

**Before deleting anything**, check the stream name and interval. Deleting a recording interval is irreversible and affects entire segments at the boundaries.

| Method and path | Purpose |
| --- | --- |
| `GET /streamer/api/v3/config/stats` | Server statistics. |
| `GET /streamer/api/v3/streams` | List streams. Use `select` and `limit` to choose fields and limit the response. |
| `GET /streamer/api/v3/streams/{name}` | Read stream details. |
| `PUT /streamer/api/v3/streams/{name}` | Create or update a stream. |
| `DELETE /streamer/api/v3/streams/{name}` | Stop the stream and remove its configuration. Recordings remain on storage. Returns `204 No Content`. |
| `POST /streamer/api/v3/streams/{name}/dvr/export` | Export MP4 to the server or an S3-compatible store. Supply `from`, `duration` and `path` as query parameters. |
| `DELETE /streamer/api/v3/streams/{name}/dvr/ranges` | Delete segments that intersect the interval. Supply `from` and `duration` in seconds in a JSON body. The operation runs asynchronously. |

Example `PUT /streamer/api/v3/streams/entrance-01` for an RTSP source with seven days of recordings and selected playback methods.

```json
{
  "name": "entrance-01",
  "inputs": [{"url": "rtsp://camera.example.org:554/live", "output_audio": "aac"}],
  "dvr": {"expiration": 604800},
  "on_play": {"url": "https://auth.example.org/play"},
  "protocols": {"whitelist": true, "hls": true, "api": true, "player": true}
}
```

- `inputs[0].url` sets the source URL. Supported `inputs[0].output_audio` values are `keep`, `Off`, `aac` and `add_aac`.
- `dvr.expiration` sets retention in seconds. Use `disabled: true` to disable the stream and keep its settings.
- `on_play.url` selects an Auth Backend **for this stream only**. Omitting `on_play` preserves the current settings. Sending `on_play: null` removes the URL override while keeping access checks enabled.
- `protocols` controls the `hls`, `cmaf` (LL-HLS), `webrtc`, `api`, `mp4`, `jpeg` and `player` outputs. With `whitelist: true`, omitted outputs are disabled. They are enabled when `whitelist` is false or omitted inside the object. Omitting `protocols` preserves current settings. Sending `protocols: null` restores defaults.

To find running streams with no incoming traffic, combine `stats.alive=false`, `stats.running=true` and `stats.bytes_in=0`. The `stats.bytes_in_total` field shows cumulative incoming bytes.

**Export MP4 to a configured S3 volume**

To save one minute of video to a bucket, set `path` to the volume ID from
`storage.s3Volumes` and a path under `exports/`, as shown below. Replace `cold`
with your volume ID. Set `from` to the start time in Unix seconds and `duration`
to the length in seconds. The source recordings can stay on a local disk.

```bash
curl --fail-with-body --silent --show-error --get --request POST \
  -H "Authorization: Bearer $DVR_TOKEN" \
  --data-urlencode "from=1780300920" \
  --data-urlencode "duration=60" \
  --data-urlencode "path=s3-volume://cold/exports/entrance-01/clip.mp4" \
  "$DVR_URL/streamer/api/v3/streams/entrance-01/dvr/export"
```

If the volume prefix is `site`, the object key is
`site/exports/entrance-01/clip.mp4`. The DVR uses the bucket and credentials
from the volume settings. Do not include empty path components, `.` or `..`.
File names consisting of 64 hexadecimal digits followed by `.mp4` are reserved.

The request is synchronous. An empty `200` response confirms that the file
has been saved. **Exporting to the same key replaces the object.** Archive
cleanup does not delete exported MP4 files. Use a distinct name for each clip.

- `400` — check the parameters, volume ID and path.
- `502 s3_export_failed` — check the DVR’s access to the bucket. If S3 returned
  an HTTP status, `upstreamStatus` contains that code.
- `503 dvr_export_busy` — retry after the delay in `Retry-After`.
- `504 dvr_export_timed_out` — try a shorter interval.

For a local file, use an absolute path ending in `.mp4` on the server.
Direct `s3://` URLs are supported for compatibility. They contain credentials
that may appear in request logs. Use `s3-volume://` to keep credentials
out of the URL.

### Import recordings from Flussonic

Use a management token and an existing target stream. Import timestamps are in **milliseconds**. Track a separate job for each stream.

| Method and path | Purpose |
| --- | --- |
| `POST /api/streams/{name}/archive-import/probe` | Discover available intervals. Body — `{"sourceUrl":"https://source.example.org/entrance-01/index.m3u8"}`. |
| `POST /api/streams/{name}/archive-import/start` | Start the import. Set the bounds in `fromMs` and `toMs` and the rate limit in `maxBytesPerSecond`. |
| `GET /api/streams/{name}/archive-import` | Read progress and results. |
| `POST /api/streams/{name}/archive-import/pause` | Pause the import. |
| `POST /api/streams/{name}/archive-import/resume` | Resume the import, optionally specifying a new `maxBytesPerSecond`. |
| `POST /api/streams/{name}/archive-import/stop` | Stop the import. Already imported recordings are retained. |

Send JSON with every `POST`, including `{}` for actions without parameters. After `probe`, choose an available interval within the retention period. This `start` body requests ten minutes of recordings with a transfer limit of 5 MiB/s.

```json
{"fromMs":1780300800000,"toMs":1780301400000,"maxBytesPerSecond":5242880}
```

If you receive `422 empty_import_range`, check the interval bounds, retention and whether any footage is missing at the destination. After import, check recordings on the target DVR. Divide the sample timestamps by 1000 for `recording_status.json`.

## Storage and maintenance

### Storage

`GET /api/config` returns server settings. `PATCH /api/config` updates the supplied parameters. Before changing nested objects or lists, read their current contents and retain all required values. `GET /api/config/multi-bitrate-streams` returns settings for stream quality groups.

| Method and path | Purpose |
| --- | --- |
| `GET /api/storage/volumes` | Read volume status in `storage.volumes` and the summary in `storage.summary`. |
| `GET /api/storage/volumes?s3Only=true` | Read S3 data without polling disks. Without S3 volumes, `storage` is empty. |
| `POST /api/storage/s3/{volume_id}/check` | Check saved S3 volume settings using temporary objects. |
| `POST /api/storage/volumes/{volume_id}/writable-off` | Stop writing new recordings and keep reads available. |
| `POST /api/storage/volumes/{volume_id}/writable-on` | Allow writes again. |
| `POST /api/storage/volumes/{volume_id}/drain` | Stop assigning new writes and allow active operations to finish. |
| `POST /api/storage/volumes/{volume_id}/disable` | Exclude the volume from reads and writes. |
| `POST /api/storage/volumes/{volume_id}/enable` | Enable the volume. Check write permission separately. |
| `POST /api/storage/volumes/{volume_id}/audit` | Check the volume catalog. |
| `POST /api/storage/volumes/{volume_id}/rebuild-catalog` | Start a catalog rebuild. |
| `GET /api/storage/catalog-jobs` | List audit and rebuild jobs. |
| `GET /api/storage/catalog-jobs/{job_id}` | Check a job’s status. |
| `POST /api/storage/catalog-jobs/{job_id}/cancel` | Request cancellation. |
| `GET /api/system/metadata/status` | Check where camera and volume metadata are stored. |
| `GET /api/system/metadata/cameras/status` | Track camera metadata migration. |

### Recording to S3

For a new stream, select an existing S3 volume and, if needed, local volumes for the index and buffer. Supply volume IDs from the server configuration instead of bucket URLs. Check the volume before you start recording.

| Stream field | Purpose |
| --- | --- |
| `archiveS3VolumeId` | S3 storage volume. Leave the local `archiveVolumeRoot` unset. |
| `archiveS3Mode` | `direct` writes directly to S3. `copy` uses a local buffer. With `direct`, disable segment grouping and omit the buffer volume. |
| `archiveS3IndexVolumeId` | Optional local volume for the index. |
| `archiveS3BufferVolumeId` | Required local volume for `copy` mode. |
| `archiveS3BufferMaxBytes` | Buffer limit in bytes. Allow for free disk space and expected outage duration. |
| `archiveS3Hls` | `proxy` serves media through the DVR. `direct` uses direct segment links for supported recordings. Choose the playback mode independently of the recording mode. |

The following fragment of a `POST /api/streams` body uses the S3 volume `cold` and a local volume named `local`. The buffer limit is 10 GiB.

```json
{
  "archiveEnabled": true,
  "archiveS3VolumeId": "cold",
  "archiveS3Mode": "copy",
  "archiveS3IndexVolumeId": "local",
  "archiveS3BufferVolumeId": "local",
  "archiveS3BufferMaxBytes": 10737418240,
  "archiveS3Hls": "proxy"
}
```

Changing stream settings does not move existing recordings. If the DVR returns `s3_archive_relocation_required`, keep the current assignment and plan a separate migration.

With `archiveS3Hls: "direct"`, check client access to S3 and keep all parameters from the playlist URLs. If the archive is encrypted or the DVR checks a token on every segment request, the DVR serves the segments itself.

### Check an S3 volume

Use the [S3 volume](user-manual/index.en.html#s3-archive) ID from `storage.s3Volumes`. Send an empty JSON object in the check request. Success returns HTTP 200 and `ok: true`. For HTTP 422, inspect `error` and the individual results in `checks.basic`, `checks.multipart` and `checks.deleteObjects`.

For upload monitoring, request `s3Only=true`. In `storage`, `s3Status` shows the queue by volume. The `s3Direct` and `s3Buffers` fields show direct write acknowledgments and local buffer status by stream.

### Disk maintenance

Before servicing a disk, confirm that other volumes accept recordings. Disabling a volume temporarily makes its recordings unavailable. See the [storage setup and checks in Russian](dvr-storage-configuration.ru.md).

Use `audit` to check the whole volume catalog. To rebuild the catalog for an individual stream, request `POST /api/streams/{name}/rebuild-catalog`. A `202 Accepted` response means the job was accepted. Monitor progress through `GET /api/storage/catalog-jobs` and the individual job status. To adjust concurrency on a running job, send `POST /api/storage/catalog-jobs/{job_id}/concurrency`, for example with `{"concurrency":2}`. To cancel the job, send `POST /api/storage/catalog-jobs/{job_id}/cancel`.

If either operation returns `409 storage_catalog_job_not_running`, the job is no longer running. Check its status with `GET /api/storage/catalog-jobs/{job_id}`.

To rebuild the list of available time-lapse segments for one stream, use `POST /api/streams/{name}/rebuild-timelapse-manifest`. Check the available intervals afterwards. Rebuilding cannot recover lost video files.

### Move camera metadata while recording

1. Request `GET /api/system/metadata/cameras/status`. Check `liveMetadataSupported`, `running` and `placement`. Choose a directory on a prepared disk accessible to the DVR and confirm the stream names.
2. Send the destination and an explicit stream list to `POST /api/system/metadata/cameras/start`. The path below is an example.

```json
{
  "mode": "live_metadata",
  "metadataRoot": "/mnt/example-ssd/metadata",
  "cameras": ["entrance-01"],
  "confirmOnline": true
}
```

3. After `202 Accepted`, poll `GET /api/system/metadata/cameras/status`. Check `phase`, `currentCamera`, `completedCameras` and `totalCameras`. On `409`, read `error` and the current status before retrying.
4. Use `POST /api/system/metadata/cameras/pause` to pause and `POST /api/system/metadata/cameras/resume` to continue. After resolving a failure, use `POST /api/system/metadata/cameras/retry`. Once the move finishes, verify `placement` and check playback of recordings.

### Find recordings from removed streams

Start `POST /api/system/orphan-archives/scan`. Poll `GET /api/system/orphan-archives` until `archiveOrphans.status` is `ready` and `refreshing` is `false`. Check `scannedAt`, `archiveNames` and `totalBytes`. A scan does not delete files. Review the results against the current configuration and retention requirements.

### Failover between DVRs

The following operations require `dvr_failover`. Use the management token of the DVR handling each request.

| Method and path | Purpose |
| --- | --- |
| `GET /api/failover/streams/{name}/health` | Check ingest and recording health. |
| `GET /api/failover/nodes/local/resources` | Check available node resources. |
| `POST /api/failover/placement/plan` | Calculate backup stream placement without applying changes. |
| `POST /api/failover/placement/apply` | Apply a placement plan to the selected node. |
| `POST /api/failover/streams/{name}/backup/start` | Start backup recording. |
| `POST /api/failover/streams/{name}/backup/stop` | Stop backup recording. |
| `POST /api/failover/streams/{name}/repair/run` | Restore missing recording intervals on the primary server. |

After recovery, check recording intervals on the primary server. See the [failover and recovery checks in Russian](dvr-cluster-failover-runbook.ru.md).

## Errors

Check the HTTP status before parsing the body. The management API normally returns a JSON object with an `error` field, for example `{"error":"stream_not_found"}`. A media request may return an error in plain text.

| HTTP | Client action |
| --- | --- |
| `400` | Check the request format and required fields. |
| `401` | Check the authorization header and validity of the management token. |
| `403` | For management, check whether remote access is enabled. For playback, check stream, archive and PTZ permissions. For `Playback output disabled`, enable the required output on the stream. For optional features, check the license. |
| `404` | Check the stream name, object ID and whether data exists in the requested interval. |
| `409` | Read the current object state. For example, `stream_already_exists` means the stream name is taken. |
| `422` | Correct the field values or combination indicated by the error code. |
| `503` | The source or service is temporarily unavailable. Check its state before retrying. |

If a connection drops during a configuration change, check the object state first. For an asynchronous operation, use the job ID returned by the DVR.

## Endpoint index

Use the section links for permissions, parameters and response examples. Media URLs in playlists may include additional parameters.

| Path | Methods | Section |
| --- | --- | --- |
| `/{name}/{timestamp}-preview.jpg` | GET | [Get a single frame from the archive](#get-a-single-frame-from-the-archive) |
| `/{name}/{timestamp}-preview.mp4` | GET | [Get a single frame from the archive](#get-a-single-frame-from-the-archive) |
| `/{name}/{year}/{month}/{day}/{hour}/{minute}/{second}-preview.mp4` | GET | [Get a single frame from the archive](#get-a-single-frame-from-the-archive) |
| `/{name}/archive-{from}-{duration}.mp4` | GET | [Export MP4](#export-mp4) |
| `/{name}/dvr.fmp4.m3u8` | GET | [HLS archive](#hls-archive) |
| `/{name}/dvr.m3u8` | GET | [HLS archive](#hls-archive) |
| `/{name}/dvr.ts.m3u8` | GET | [HLS archive](#hls-archive) |
| `/{name}/embed.html` | GET | [First request](#first-request) |
| `/{name}/idr.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/index-{from}-{duration}.m3u8` | GET | [HLS archive](#hls-archive) |
| `/{name}/index.fmp4.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/index.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/index.ts.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/live.fmp4.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/live.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/live.ts.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/llhls.m3u8` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/motion_dvr_map.json` | GET | [Play motion only](#play-motion-only) |
| `/{name}/motion_dvr.m3u8` | GET | [Play motion only](#play-motion-only) |
| `/{name}/motion_events.json` | GET | [From an event to a recording](#from-an-event-to-a-recording) |
| `/{name}/mpegts` | GET | [Choose a playback method](#choose-a-playback-method) |
| `/{name}/playback_info.json` | GET | [Monitoring](#monitoring) |
| `/{name}/preview.jpg` | GET | [Get a single frame from the archive](#get-a-single-frame-from-the-archive) |
| `/{name}/preview.mp4` | GET | [Get a single frame from the archive](#get-a-single-frame-from-the-archive) |
| `/{name}/ptz.json` | GET | [Control a PTZ camera](#control-a-ptz-camera) |
| `/{name}/ptz/{action}` | POST | [Control a PTZ camera](#control-a-ptz-camera) |
| `/{name}/ranges.json` | GET | [Check a time interval](#check-a-time-interval) |
| `/{name}/recording_status.json` | GET | [Check a time interval](#check-a-time-interval) |
| `/{name}/timelapse_segments.json` | GET | [Get a time-lapse](#get-a-time-lapse) |
| `/{name}/timelapse-{from}-{duration}.mp4` | GET | [Get a time-lapse](#get-a-time-lapse) |
| `/{name}/timelapse.m3u8` | GET | [Get a time-lapse](#get-a-time-lapse) |
| `/{name}/timeline_ranges.json` | GET | [Check a time interval](#check-a-time-interval) |
| `/{name}/whep/` | POST | [WebRTC via WHEP](#webrtc-via-whep) |
| `/{name}/whep/{session_id}` | PATCH, DELETE | [WebRTC via WHEP](#webrtc-via-whep) |
| `/api/agent-ingress/dahua/agents` | GET, POST | [Dahua Auto Register](#dahua-auto-register) |
| `/api/agent-ingress/dahua/agents/{id}` | PATCH, DELETE | [Dahua Auto Register](#dahua-auto-register) |
| `/api/agent-ingress/dahua/agents/{id}/streams` | GET, POST | [Dahua Auto Register](#dahua-auto-register) |
| `/api/agent-ingress/dahua/settings` | PATCH | [Dahua Auto Register](#dahua-auto-register) |
| `/api/agent-ingress/flussonic/agents` | GET | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/flussonic/agents/{id}/streams` | GET, POST | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/ipeye/cameras` | GET | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/ipeye/streams` | GET | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/ipeye/streams/{stream_id}` | POST | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/sesame/cameras` | GET | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/sesame/cameras/{id}/streams` | GET, POST | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/umeye/agents` | GET | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agent-ingress/umeye/agents/{id}/streams` | GET, POST | [Cameras that connect to the DVR](#cameras-that-connect-to-the-dvr) |
| `/api/agents` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}` | GET, PATCH, PUT, DELETE | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/bindings` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/bindings/{stream_id}` | PUT, GET, DELETE | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/diagnostics` | POST | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/logs` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/revoke` | POST | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/streams` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/streams/{stream_id}/onvif/events` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/{id}/streams/{stream_id}/snapshot.jpg` | GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/pairing-invitations` | POST, GET | [SesameAgent v2](#sesameagent-v2) |
| `/api/agents/pairing-invitations/{id}` | GET, DELETE | [SesameAgent v2](#sesameagent-v2) |
| `/api/config` | GET, PATCH | [Storage](#storage) |
| `/api/config/multi-bitrate-streams` | GET | [Storage](#storage) |
| `/api/failover/nodes/local/resources` | GET | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/placement/apply` | POST | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/placement/plan` | POST | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/streams/{name}/backup/start` | POST | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/streams/{name}/backup/stop` | POST | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/streams/{name}/health` | GET | [Failover between DVRs](#failover-between-dvrs) |
| `/api/failover/streams/{name}/repair/run` | POST | [Failover between DVRs](#failover-between-dvrs) |
| `/api/logs` | GET | [Monitoring](#monitoring) |
| `/api/onvif/devices` | GET, POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/{id}` | PATCH, PUT, DELETE | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/{id}/check` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/{id}/events` | GET, DELETE | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/devices/{id}/events/status` | GET | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/devices/{id}/events/subscribe` | POST | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/devices/{id}/events/unsubscribe` | POST | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/devices/{id}/motion` | GET, PUT | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/devices/bulk` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/capabilities/check` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/ensure-stream` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/scan` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/devices/scan-stream` | POST | [Find and link a device](#find-and-link-a-device) |
| `/api/onvif/events/subscriptions` | GET | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/onvif/events/subscriptions/bulk` | POST | [Motion events and subscriptions](#motion-events-and-subscriptions) |
| `/api/push-ingest/sessions` | GET | [Monitoring](#monitoring) |
| `/api/sessions` | GET | [Monitoring](#monitoring) |
| `/api/storage/catalog-jobs` | GET | [Storage](#storage) |
| `/api/storage/catalog-jobs/{job_id}` | GET | [Storage](#storage) |
| `/api/storage/catalog-jobs/{job_id}/cancel` | POST | [Storage](#storage) |
| `/api/storage/catalog-jobs/{job_id}/concurrency` | POST | [Disk maintenance](#disk-maintenance) |
| `/api/storage/s3/{volume_id}/check` | POST | [Storage](#storage) |
| `/api/storage/volumes` | GET | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/audit` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/disable` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/drain` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/enable` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/rebuild-catalog` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/writable-off` | POST | [Storage](#storage) |
| `/api/storage/volumes/{volume_id}/writable-on` | POST | [Storage](#storage) |
| `/api/stream-templates` | GET | [Templates](#templates) |
| `/api/stream-templates/{name}` | GET, PUT, DELETE | [Templates](#templates) |
| `/api/stream-templates/{name}/preview` | POST | [Templates](#templates) |
| `/api/streams` | GET, POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}` | GET, PATCH, PUT, DELETE | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/archive-import` | GET | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/archive-import/pause` | POST | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/archive-import/probe` | POST | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/archive-import/resume` | POST | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/archive-import/start` | POST | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/archive-import/stop` | POST | [Import recordings from Flussonic](#import-recordings-from-flussonic) |
| `/api/streams/{name}/disable` | POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/enable` | POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/ffprobe` | GET, POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/logs` | GET | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/ptz_devices` | GET | [Control a PTZ camera](#control-a-ptz-camera) |
| `/api/streams/{name}/push-token/rotate` | POST | [Ingest from an external publisher](#ingest-from-an-external-publisher) |
| `/api/streams/{name}/rebuild-catalog` | POST | [Disk maintenance](#disk-maintenance) |
| `/api/streams/{name}/rebuild-timelapse-manifest` | POST | [Disk maintenance](#disk-maintenance) |
| `/api/streams/{name}/restart` | POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/source-fallbacks/{index}/push-token/rotate` | POST | [Ingest from an external publisher](#ingest-from-an-external-publisher) |
| `/api/streams/{name}/start` | POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/static-image` | PUT | [Source types](#source-types) |
| `/api/streams/{name}/static-video` | PUT | [Source types](#source-types) |
| `/api/streams/{name}/stop` | POST | [Manage a stream](#manage-a-stream) |
| `/api/streams/{name}/transcode-overlay/{overlay_id}` | PUT | [Source types](#source-types) |
| `/api/streams/bulk` | POST | [Bulk operations](#bulk-operations) |
| `/api/streams/bulk/{id}` | GET | [Bulk operations](#bulk-operations) |
| `/api/system/features` | GET | [Monitoring](#monitoring) |
| `/api/system/history` | GET | [Monitoring](#monitoring) |
| `/api/system/metadata/cameras/pause` | POST | [Move camera metadata while recording](#move-camera-metadata-while-recording) |
| `/api/system/metadata/cameras/resume` | POST | [Move camera metadata while recording](#move-camera-metadata-while-recording) |
| `/api/system/metadata/cameras/retry` | POST | [Move camera metadata while recording](#move-camera-metadata-while-recording) |
| `/api/system/metadata/cameras/start` | POST | [Move camera metadata while recording](#move-camera-metadata-while-recording) |
| `/api/system/metadata/cameras/status` | GET | [Storage](#storage) |
| `/api/system/metadata/status` | GET | [Storage](#storage) |
| `/api/system/orphan-archives` | GET | [Find recordings from removed streams](#find-recordings-from-removed-streams) |
| `/api/system/orphan-archives/scan` | POST | [Find recordings from removed streams](#find-recordings-from-removed-streams) |
| `/api/system/status` | GET | [Monitoring](#monitoring) |
| `/api/system/stream-bitrate-history` | GET | [Monitoring](#monitoring) |
| `/api/system/transcoding` | GET | [Monitoring](#monitoring) |
| `/api/system/version` | GET | [Monitoring](#monitoring) |
| `/metrics` | GET | [Monitoring](#monitoring) |
| `/streamer/api/v3/config/stats` | GET | [Flussonic API](#flussonic-api) |
| `/streamer/api/v3/streams` | GET | [Flussonic API](#flussonic-api) |
| `/streamer/api/v3/streams/{name}` | GET, PUT, DELETE | [Flussonic API](#flussonic-api) |
| `/streamer/api/v3/streams/{name}/dvr/export` | POST | [Flussonic API](#flussonic-api) |
| `/streamer/api/v3/streams/{name}/dvr/ranges` | DELETE | [Flussonic API](#flussonic-api) |
