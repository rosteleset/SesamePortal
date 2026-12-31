# Sesame DVR: User Guide

This document describes how to operate Sesame DVR after installation: initial
sign-in, adding cameras, live and archive playback, ONVIF events, storage
management, updates, diagnostics, and common failures.

The guide is intended for server administrators and system operators.

## Table of Contents

1. [Purpose of Sesame DVR](#purpose-of-sesame-dvr)
2. [Server Requirements](#server-requirements)
3. [Installation](#installation)
4. [Initial Sign-In and Access](#initial-sign-in-and-access)
5. [Web Interface Overview](#web-interface-overview)
6. [Streams and Cameras](#streams-and-cameras)
7. [Live and Archive Playback](#live-and-archive-playback)
8. [ONVIF and Motion Events](#onvif-and-motion-events)
9. [Agents](#agents)
10. [Clients](#clients)
11. [Monitoring and Logs](#monitoring-and-logs)
12. [License and Updates](#license-and-updates)
13. [Archive Storage](#archive-storage)
14. [Global Settings](#global-settings)
15. [Service Commands](#service-commands)
16. [Files and Directories](#files-and-directories)
17. [Security](#security)
18. [Common Workflows](#common-workflows)
19. [Troubleshooting](#troubleshooting)
20. [HTTP Endpoints for Integrations](#http-endpoints-for-integrations)

## Purpose of Sesame DVR

SesameDVR connects to cameras over RTSP or HTTP, receives UDP multicast
and HLS playlists, and accepts RTMP, SRT or RTSP publishers.
It can also display a JPEG or play a video file in a loop.

Administrators can add cameras in the web interface, set retention periods
and distribute recordings across disks using SingleVolume or MultiVolume.
Live viewing options include the embedded player, HLS and WebRTC/WHEP.
Multiple renditions can share an adaptive HLS playlist.

Find recordings by date and time or by ONVIF motion event. Export selected
intervals to MP4. Use the monitoring panel to check streams, disks,
viewer connections and logs. Check recording status and back up your data
before an update. [Illustrated backup instructions](https://rosteleset.github.io/SesamePortal/user-manual/en/#dvr-backup).

## Server Requirements

Supported production environments:

- Ubuntu 22.04 / 24.04 / 26.04 or Debian 12 / 13;
- `amd64 / x86_64` architecture;
- `systemd`;
- `sudo` or root access for installation;
- outbound HTTPS access to `https://license.sesameware.com` and
  `https://license-2.sesameware.com`;
- sufficient network bandwidth to the cameras;
- an archive directory that the SesameDVR service can read and write to.
  The server administrator chooses the mount point for the archive disk.

For public access through a domain:

- the domain's DNS A/AAAA record must point to the server;
- inbound TCP port `80` must be open;
- inbound TCP port `443` must also be open for HTTPS and Let's Encrypt;
- if the environment uses a cloud firewall or security group, these ports must
  be opened there as well.

Performance depends on the camera count, codecs, bitrate, retention period,
disk speed, CPU, and enabled features. WebRTC does not transcode video, so it
also depends on browser codec support.

## Installation

Installation is normally performed with a single command obtained by the
administrator from the license panel. The command contains the activation key
and publishing parameters.

### Installation with Public HTTPS

```bash
curl -fsSL https://license.sesameware.com/sesame-dvr-artifacts/bootstrap-protected-install.sh \
  | sudo bash -s -- \
      --license-key '<activation-key>' \
      --server-name "$(hostname -f)" \
      --publish-service \
      --publish-server-name dvr.example.com \
      --publish-acme \
      --acme-email admin@example.com
```

Replace:

- `<activation-key>` with the issued key;
- `dvr.example.com` with the server domain;
- `admin@example.com` with the email address for Let's Encrypt.

### Installation with Public HTTP

```bash
curl -fsSL https://license.sesameware.com/sesame-dvr-artifacts/bootstrap-protected-install.sh \
  | sudo bash -s -- \
      --license-key '<activation-key>' \
      --server-name "$(hostname -f)" \
      --publish-service \
      --publish-server-name dvr.example.com
```

### What the Installer Does

The installer:

- detects the operating system and architecture;
- downloads the appropriate protected artifact;
- activates the license through the license server;
- installs the application in `/opt/sesame-dvr`;
- creates the state directory `/var/lib/sesame-dvr`;
- creates the archive root directory (default `/var/dvr`);
- installs the `sesame-dvr` systemd service;
- installs support tools in `/usr/local/sbin`;
- configures nginx when `--publish-service` is used;
- issues a Let's Encrypt certificate when `--publish-acme` is used;
- prints the initial sign-in URL if a management token was generated.

## Initial Sign-In and Access

The admin UI is available at:

```text
https://<domain>/admin
```

or, when HTTPS is not configured:

```text
http://<domain>/admin
```

On a clean installation, the UI may request:

```text
login: admin
password: admin
```

Change the default administrator password after the first sign-in.

If the installer printed a URL such as:

```text
https://<domain>/admin?token=...
```

open it in a browser. The management token is stored by the browser and used
for management API requests. In `Settings`, you can:

- apply an existing management token;
- generate a new token;
- clear the token in the current browser;
- change the admin UI password;
- sign out of the admin UI.

## Web Interface Overview

The main sections are:

- `Streams` - camera list, stream management, live/archive playback, ffprobe,
  and logs for the selected stream.
- `Monitoring` - current metrics and charts for CPU, memory, disks, network,
  ingest, and processes.
- `Logs` - the Sesame DVR event log with level and source filters.
- `Clients` - active playback client users, WebRTC sessions, and recent HLS
  clients.
- `ONVIF` - ONVIF device list, capability checks, and event subscriptions.
- `Agents` - pairing invitations, connection status, advertised streams,
  explicit bindings and authorized remote management.
- `Settings` - license, updates, storage, tokens, orphan cleanup, and global
  configuration.

## Streams and Cameras

A stream represents a camera or another video source. Its primary fields are:

- `Name` - the stable camera identifier used in URLs and archive paths. Use
  Latin letters, digits, a hyphen, or an underscore.
- `Source type` - `direct` for RTSP/HTTP, including HLS with fMP4 segments,
  `udp_multicast` for multicast MPEG-TS, `udp_multicast_passthrough` for
  multicast without re-encoding, `hls_passthrough` for HLS with MPEG-TS
  segments, `push` for RTMP, SRT or RTSP publishing, `image` for JPEG or `video_file` for looped
  MP4/WebM. Both multicast modes accept `udp://` for raw TS and `rtp://` for
  MPEG-TS in RTP packets.
- `Source` - the source address or path. For `direct`, this is an RTSP/HTTP URL,
  for example `rtsp://user:password@10.0.0.10:554/stream1`. For
  `udp_multicast`, use a URL such as
  `udp://@239.10.10.10:5000?localaddr=192.168.0.1&overrun_nonfatal=1&fifo_size=5000000`.
  For `push`, this is the ingest endpoint. For `image` and `video_file`, upload
  the file in the web interface. Replacing the file restarts the stream.
- `JPEG file` - the file uploaded by the web UI for `sourceType=image`.
  SesameDVR turns it into a static H.264/fMP4 video stream for live HLS,
  WHEP/WebRTC, previews, and the embedded player.
- **Write archive** enables long-term recording. Turning it off leaves live
  playback available and hides the recording history. Local retention cleanup
  skips this stream until you turn recording back on. Export important clips
  to MP4 first. JPEG and looped video sources do not support long-term recording.
- **Start on demand** is available for `direct` and `udp_multicast` sources with
  recording disabled. An authorized HLS, LL-HLS or WebRTC viewer starts
  reception. It stops 60 seconds after the last viewer leaves. Preview
  requests do not start reception.
- **Archive retention** sets the recording period. It can be a number of days or a string
  such as `7d`, `6h`, or `180m`. A string is preserved in the configuration and
  displayed exactly as entered; a numeric value is interpreted as days for
  compatibility with older configurations.
- `Authorization`:
  - `none` - playback endpoints are accessible without a token;
  - `static` - playback requires the `?token=<token>` query parameter;
  - `auth backend` - an external service checks access.
- `Disable audio` - disables audio during ingest and playback for this stream.
- `Enabled` - the stream is enabled in the configuration and must start when
  the service starts.

The protected edition selects the ingest method automatically.

### DVR-Side Stream Failover

The stream's `Failover` section can enable application-level redundancy between
two Sesame DVR nodes without involving Portal:

- `none` - a regular stream without failover;
- `master` - the primary stream, which records the archive and can retrieve
  missing intervals from Backup after recovery;
- `backup` - the standby stream, which monitors Master health and starts
  recording only after a sustained failure.

`Peer URL` must point to the related stream on the other DVR node in this form:

```text
https://peer.example/api/failover/streams/<peer-stream>?token=<playback-token>
```

Here, `token` is the regular playback token of the peer stream. It is used for
health/read-side failover requests and archive reads through standard playback
endpoints. Control actions `backup/start`, `backup/stop`, `repair/run`,
`cleanup/run`, and `repair-ack` require management/failover authorization.

In a protected build, failover is controlled by the separate `dvr_failover`
license feature. If the feature is absent from the license or lease, the server
rejects `failover.mode=master|backup`, returns `403 license_feature_disabled`
for `/api/failover/...`, and stops active Backup or hot-buffer runtimes.

`Hot-buffer` can be enabled for Backup. The standby runtime then continuously
records a short buffer even while Master is healthy. The buffer is limited by
`Hot-buffer duration` and an optional `Hot-buffer quota`. During an actual
failover, the final seconds of the hot buffer before Backup starts are retained
as a repair window to close the gap between the real Master failure and its
detection. A hot buffer creates a second permanent camera connection, so it
should remain disabled for single-client RTSP cameras.

A DVR-side placement planner API is available for manual or external automation
of Backup stream placement. `GET /api/failover/nodes/local/resources` returns a
resource snapshot for the local node. `POST /api/failover/placement/plan`
accepts a node and stream list, estimates bitrate and required backup storage
for the specified downtime, selects a Backup node according to capacity and
weights, and returns dry-run warnings. This is not a Portal cluster planner:
Sesame DVR only calculates the plan and can apply patches to its local node
through `POST /api/failover/placement/apply`.

Operational checks, manual Backup start, repair, and cleanup are described in
the [DVR-side failover runbook](dvr-cluster-failover-runbook.ru.md) (Russian).

### JPEG Source

`sourceType=image` represents a static image that Sesame DVR exposes as a normal
stream. Common use cases include a test source, a camera placeholder, a demo
screen, or an integration that periodically replaces one JPEG.

To configure it in the UI:

1. Create or open a stream in `Streams`.
2. Set `Source type` to `image`.
3. Upload a JPEG in the `JPEG file` field.
4. Save and enable the stream.

To change the image, upload a new JPEG. The stream restarts and viewers see
the new image.

### UDP Multicast Source

Use `sourceType=udp_multicast` when Sesame DVR must receive a local multicast
MPEG-TS stream directly from the network. Such streams are commonly published
by network equipment, an IPTV headend, or another media server on the LAN.

Example source:

```text
udp://@239.10.10.10:5000?localaddr=192.168.0.1&overrun_nonfatal=1&fifo_size=5000000
```

`localaddr` identifies the local interface address through which the server must
join the multicast group. This is important on servers with several network
interfaces or VLANs. The `overrun_nonfatal` and `fifo_size` parameters reduce
the risk of ingest stopping during brief bursts in the input stream.

### SRT Delivery for Push Streams

SRT is supported as a delivery transport for `sourceType=push` streams. A
typical case is a camera behind NAT or on an unstable network: a local Edge
Agent reads it over RTSP/ONVIF and publishes media to Sesame DVR over
SRT/MPEG-TS. An external publisher can also use SRT if it sends MPEG-TS and
provides the correct stream ID.

All SRT streams share a single public UDP port. Set the stream name in
`streamid=sesame:stream=<streamName>`. SesameAgent normally receives the URL
from the DVR automatically. The example below uses `caller` mode.

```text
srt://dvr.example.com:10080?mode=caller&transtype=live&pkt_size=1316&streamid=sesame%3Astream%3Dgate
```

Primary Sesame DVR SRT settings:

- `SESAME_DVR_SRT_PUBLISH_HOST` - the public host included in caller URLs;
- `SESAME_DVR_SRT_BIND_HOST` - the address to listen on, `0.0.0.0` by default;
- `SESAME_DVR_SRT_BASE_PORT` - the shared public UDP port, `10080` by default;
- `SESAME_DVR_SRT_LATENCY_MS` - SRT latency, `120` by default;
- `SESAME_DVR_SRT_PASSPHRASE` - an optional shared passphrase for protecting
  the SRT port.

Open inbound UDP port `SESAME_DVR_SRT_BASE_PORT` in the firewall or security
group. SRT protects delivery from publisher/agent to Sesame DVR, but it is not a
local store-and-forward buffer and does not fix problems on the RTSP path from
camera to agent.

### Outputs and Authorization

Select a template when creating a camera, before saving it. In the camera
settings, open Outputs. For embedded playback, enable the player, playback
API and HLS. WebRTC and LL-HLS provide additional live options. MP4 enables
downloads and video previews. JPEG enables snapshots. Configure RTSP separately.

In `authBackend` mode, the DVR looks for the URL on the stream, then the
template, then the server. To check HLS segment tokens, enable
`segmentTokenAuthEnabled` on the server and verify nginx `auth_request` support.
`authBackendCacheTtlSeconds` controls the lifetime of cached approvals
(default 60 seconds). The player may still have buffered video after an
operator signs out of Portal. For session-bound WebRTC or RTSP, the DVR
closes the connection if the next check denies access. The player may try
another playback method.

### Transcoding and MPEG-TS Output

Choose H.264 or HEVC, profile, level, output resolution, frame rate, CBR or VBR
and bitrate on a stream or template. Interlaced video supports single- or
double-rate deinterlacing, including NVIDIA processing. Use IP mode without
B-frames for WebRTC. Multicast video transcoding can preserve MP2 audio.
AAC encoding supports 8, 16, 24 and 48 kHz. `copy_aac_webrtc_g711` preserves
AAC for HLS and recording and supplies G.711 when a WebRTC viewer connects.

For VLC or a set-top box, open `https://video.example.org/demo/mpegts`,
replacing `demo` with the stream name. Continuous output supports multicast
passthrough and `direct`, `udp_multicast`, `push` or `video_file` sources
with video transcoding or AAC encoding. Enable HLS and check that video
is unencrypted. Archive recording is optional.

### Stream Actions

- **Save** updates stream settings.
- **Start** and **Stop** control reception without changing `enabled`.
- **Restart** reconnects to the source.
- **On** and **Off** save the stream state across DVR restarts.
- **Delete** removes the stream configuration. The second checkbox also
  requests permanent removal of archive data. Local cleanup runs in the
  background. For an S3 archive, the stream remains disabled in the list
  until cleanup finishes. Keep the bucket accessible throughout the operation.

**Before a bulk action**, click **Clear**, select the streams and check
the count. Changing the filter preserves previous selections. The confirmation
dialog lists up to 12 names. Use smaller batches to verify every name.
The archive deletion option applies to every selected stream.

In on-demand mode, **Start** keeps the stream running without viewers and
**Stop** prevents viewers from starting it. **On** restores automatic
startup on the next viewer request.

### Stream Status

The selected stream card and header display:

- runtime state: running, stopped, or failed;
- ingest producer;
- video and audio codecs;
- WebRTC readiness;
- ONVIF status;
- archive state and latest-segment delay;
- retention period.

If a stream is enabled but not recording, open the stream and check
`Stream log` and `Diagnostics → ffprobe info`. Check storage under
`Monitoring`. For RTSP, also verify that the server can reach the camera URL.

## Live and Archive Playback

### Embedded Player

Under `Streams`, select a camera and open the `HLS` tab.
Use the embedded player to watch live or recorded video.

- Select a time on the timeline or jump to an ONVIF event marker. Zoom in or out to adjust the time scale.
- To review footage quickly, use motion playback or select timelapse if it is enabled for the stream.
- To save a clip, select an interval and download the recording as MP4.

By default, archive HLS in the embedded player remains a finite VOD playlist to
preserve the behavior of existing external embeds. New integrations can enable
the separate `archive_playlist=sliding` mode:

```text
https://dvr.example.com/cam1/embed.html?dvr=true&archive_playlist=sliding
```

In this mode, the player requests a growing HLS `EVENT` archive playlist without
`#EXT-X-ENDLIST`. The server initially returns a short archive window and then
extends it on subsequent hls.js requests according to the current playback
speed. This reduces visible restarts during long archive sessions, especially
at `8x` and `16x`. Browsers with native HLS do not use this mode automatically
and continue to use a normal VOD playlist.

Use motion mode to play intervals where ONVIF reports `motion=true`, including
a short period before and after each event. Playback skips long gaps.
Short pauses between events can remain. The timeline shows the actual recording time.

Enable `Record timelapse` in the stream settings. Select `Timelapse` next to
the regular archive and use the timeline to seek by recording time. The player
displays the playback position and duration of the accelerated video separately.
`Frames per hour` controls capture frequency and `Playback FPS` sets playback
speed. Enter the retention period in `d`/`h`/`m` format.

When `Write archive` is disabled, the embedded player is live-only. It does not
show `Archive`, draw an archive timeline, or offer MP4 export even if the URL is
opened with `dvr=true`.

Embedded player URL:

```text
/<camera>/embed.html
```

Example:

```text
https://dvr.example.com/cam1/embed.html
```

### WebRTC/WHEP

The `WebRTC` tab starts live WebRTC playback. WebRTC support depends on the
codec:

- H.264 generally has the broadest browser support;
- HEVC depends on the browser, operating system, and hardware support;
- use the HLS/embedded-player fallback when WebRTC is unavailable.

The viewer limit applies to HLS, WebRTC and MPEG-TS over HTTP. If
the limit is reached, a new client receives `max_client_users_exceeded`, while
already active clients continue to work.

### Archive HLS

Archive intervals are displayed on the timeline. For manual playback, specify
the beginning and end of a period and click `Archive HLS`.

Possible reasons for archive gaps include:

- the camera was not recording during that period;
- the volume was offline, read-only, or full;
- retention removed older segments;
- the stream restarted or lost its RTSP connection;
- a catalog audit or rebuild is required after files were moved manually.

### MP4 Export

For a specific event, use **↔** and allow extra time on both sides.
Use **Tab** to focus a handle. The left and right arrow keys move the
handle by 30 seconds. Hold **Shift** to move it by five minutes.
Without a selection, **↓** requests up to 15 minutes from the end of
the last recording range on the timeline.

For regular recordings the player downloads up to one hour as a single
MP4. It splits longer intervals at clock-hour boundaries in the browser's
time zone. After **Download all**, compare the browser's completed files
with the list of parts. Each new MP4 request through Auth Backend needs a
separate export approval.

Check the first and last frames of the event and listen to the audio.
An export starting inside a segment can begin early and miss the end of
the event even when the file duration matches the request. Recording gaps
can shorten an export. In the DVR logs, look for `MP4 export skipped segments`.
The warning gives the requested UTC interval and the number of missing or
damaged segments. A period with no recording may produce no warning.

In **Timelapse** mode, **↓** requests the entire loaded timelapse as one file.
Switch to the regular archive to select an individual event.

To identify exported copies, enable watermarking for the camera in Portal.
When Portal authorizes the export, compatible DVRs embed the viewer's login
in the archive or timelapse MP4. A [per-user exemption](https://rosteleset.github.io/SesamePortal/user-manual/en/#watermark-exemption)
applies to downloads from all cameras the user can access. The login remains
visible in the player and on video walls. Open the downloaded file in a separate
player to check the mark. Portal logs `archive.download` when it authorizes
a regular archive request, even if the transfer fails. Timelapse exports
do not produce this event. See the [illustrated example](https://rosteleset.github.io/SesamePortal/user-manual/en/#export-watermark).

### Encrypted recordings

With server-side encryption, add the recipient's public key in the stream's
access settings and save. To share older recordings, select the new recipient
and ask a current key holder with access to those dates to grant access.

If the DVR has already recorded footage for the new recipient, granting access
to older recordings may fail. Check an older date with the new recipient's key
before removing the previous recipient. Saving a removal can leave access to
older recordings in place. Before deleting key envelopes permanently, check
[access with another key](https://rosteleset.github.io/SesamePortal/user-manual/en/#archive-recipients).

When the DVR encrypts recordings, standard WebRTC live video in Portal may
start without an archive key. Select **Archive** in the player menu to test
playback. [Check playback and MP4 export as a user](https://rosteleset.github.io/SesamePortal/user-manual/en/#protected-portal).

In the player, select the PKCS#8 PEM private key file. Server-side HLS
decryption requires consent to send the relevant content keys temporarily.
MP4 export requires permission on the DVR. Starting a download sends the
necessary content keys without a separate consent prompt. Protect the file
because it plays without the archive key. Timelapse is unavailable.

On a shared workstation, click the key icon and select **Forget key**.
Close other video tabs and sign out of Portal.
[Illustrated instructions](https://rosteleset.github.io/SesamePortal/user-manual/en/#encrypted-playback).

### Preview

Sesame DVR can generate short MP4 previews and JPG frames when enabled in the
settings. Preview data is a cache and can be deleted and rebuilt from segments.

When `previewMp4CacheEnabled=false`, separate MP4 preview files are not created.
MP4 preview endpoints use the nearest archive segment, and `previewDuration`
applies only to the separate MP4 cache mode.

## ONVIF and Motion Events

The `ONVIF` section is used for devices with an ONVIF endpoint.

Primary operations:

- `Scan RTSP` - try to discover ONVIF devices from RTSP cameras;
- `New device` - add an ONVIF endpoint manually;
- `ONVIF camera` on the selected stream card - open the linked ONVIF device or
  try to add one using that stream's RTSP URL;
- `Check capabilities` - retrieve device capabilities;
- `Start events` - subscribe to PullPoint events;
- `Stop events` - stop event collection;
- `Clear log` - delete saved events for the selected device.

When an ONVIF device is added from a selected RTSP stream, Sesame DVR first
tries to discover an endpoint for that camera only. If discovery fails, the UI
opens the add form and pre-fills `Host`, `Username`/`Password`, stream name, and
retention from the RTSP settings. Check the ONVIF `Port` and `Path` manually,
because the RTSP port is normally different from the ONVIF port. If discovery
finds an endpoint, Sesame DVR asks for confirmation before adding or linking the
device in the configuration.

ONVIF device fields:

- `Name` - device name;
- `Host` - camera IP address or hostname;
- `Port` - ONVIF port, often `80`, `8080`, or a vendor-specific port;
- `Path` - normally `/onvif/device_service`;
- `Username` and `Password` - camera credentials;
- `Events retention days` - ONVIF event retention period;
- `Pull interval seconds` - PullPoint event polling interval.

When you change the camera IP address in the stream settings, the DVR offers to
[update the linked ONVIF device](https://rosteleset.github.io/SesamePortal/user-manual/en/#onvif-host-change)
if it receives events at the old address. Choose **Update both addresses** if
both video and events have moved. Check the other streams listed in the dialog.
They will receive events from the new address and keep their current video URLs.
If only the video source has changed, choose **Stream only**.

The DVR stores events separately from video. The player timeline shows motion
as it happens. The marker grows as the timeline refreshes. After a restart,
the DVR restores the saved part of the event up to the last confirmation
and excludes downtime.

## Agents

Find the device in the [list of compatible cameras and video recorders](https://rosteleset.github.io/SesamePortal/user-manual/en/#cameras).
In Agents, select the [connection type](https://rosteleset.github.io/SesamePortal/user-manual/en/#agent-families) your device supports.
If you need firmware with an agent, ask your supplier to confirm support for your hardware revision.

For Dahua cameras and recorders with Auto Register, configure the NetSDK gateway on Linux x86-64
with the `vendor-agent` option. Enter the Device ID and credentials, then set the registration
host and port on the camera or recorder. Once connected, create a stream.
Channel 1 is the default. For multichannel recorders, select the
[channel number](sesame-dvr-api.en.md#dahua-auto-register) and create a
separate stream for each input you need. The device uses its original firmware.

### Connecting SesameAgent

Install SesameAgent on the camera network. The DVR requires the `edge_agent`
feature.

1. In Agents, create a single-use pairing invitation. Use a DVR address that
   the agent can reach and send the invitation to the site administrator.
2. The administrator enters the invitation in the agent's local interface.
   Check the agent's connection and its list of advertised streams on the DVR.
3. Create a `push` stream for the agent on the DVR. Bind it to the local
   stream and verify that the transport and encryption settings match.
4. Enable publishing on the agent. Check live playback and recent recordings.

The site administrator must enable remote management separately. After a
reconnection, authorize the new management session. See the [SesameAgent v2
API example](sesame-dvr-api.en.md#sesameagent-v2).

## Clients

The `Clients` section displays:

- a summary of active playback client users and the licensed limit;
- active WebRTC sessions;
- recent HLS clients based on playlist and segment requests.

This helps identify who is currently watching cameras and contributing to
server load.

A playback client user is identified by the combination of client IP address
and `User-Agent`. HLS activity remains active for a short TTL after the latest
playlist or segment request, while WebRTC uses the live registry of active WHEP
sessions. The license can define `maxClientUsers`; legacy licenses may instead
use `maxClientConnections`.

## Monitoring and Logs

### Monitoring

Open Monitoring → Overview. Compare the numbers of streams receiving video
and recording with the expected counts. Open the missing recording alert,
check the affected camera's input bitrate and inspect volumes under Storage.

Check frame rate and lag for each transcoded stream. SesameDVR measures GPU,
NVENC and NVDEC load while at least one stream uses NVENC to encode video.
After the last NVENC encoder stops, these readings disappear at the next sample.
This is expected. You can configure NVENC to select the least busy GPU.
In Debug, distinguish
bytes queued for deletion in the latest cycle from cumulative deleted bytes.

Compare CPU, memory, disk, and network load with typical values for the same
time of day. On-demand diagnostics show which processes are busy, how quickly
disk space is being freed, and how far archive index updates have fallen behind.

When CPU usage increases, first check:

- how many cameras are actively recording;
- whether bulk playback or API requests are running;
- whether logs contain frequent errors;
- whether a catalog rebuild or audit is in progress;
- whether disk throughput is saturated.

### Prometheus and Grafana

Sesame DVR exposes an OpenMetrics snapshot for Prometheus at:

```text
GET /metrics
```

The endpoint is intended for regular Prometheus scraping. It includes
per-stream metrics with `server_id` and `name` labels: `ts_delay`,
`stream_bitrate`, `stream_bytes_in`, `stream_input_retries`, and
`stream_online_clients`, together with additional `sesame_dvr_stream_*` states
and ingest counters. The `play_bytes` metric is retained for compatibility with
Flussonic-style dashboards; Sesame DVR does not currently count playback bytes
and reports `0` for it.

Configure `/metrics` authorization separately from the admin UI and playback
tokens in `Settings -> Global config`:

- `Metrics auth mode`: `disabled`, `none`, `bearer`, or `basic`;
- `Metrics bearer token`: write-only token for `Authorization: Bearer ...`;
- `Metrics basic username`;
- `Metrics basic password`: write-only Basic authentication password.

`disabled` turns metric delivery off completely and makes `GET /metrics`
return `404`. `none` leaves the endpoint open without authentication.

The DVR does not display saved metrics tokens or passwords. Leave these fields
blank to keep the current values.

Example Prometheus scrape configuration with a Bearer token:

```yaml
scrape_configs:
  - job_name: sesame-dvr
    scheme: https
    metrics_path: /metrics
    bearer_token: <metrics-token>
    static_configs:
      - targets: ["dvr.example.com"]
```

Example with Basic authentication:

```yaml
scrape_configs:
  - job_name: sesame-dvr
    scheme: https
    metrics_path: /metrics
    basic_auth:
      username: prometheus
      password: <metrics-password>
    static_configs:
      - targets: ["dvr.example.com"]
```

For API examples, PromQL, and alert rules, see the
[Prometheus metrics endpoint guide](./prometheus-metrics-endpoint.ru.md)
(Russian).

### Logs

The `Logs` section shows server events. To see ingest and FFmpeg messages
for one camera, select the stream and open the `Stream log` tab.

Common problem indicators:

- `rtsp` or `connection refused` - the camera is unavailable or its URL is
  incorrect;
- `401/403` - invalid camera credentials or playback token;
- `archive stale` - the archive is not advancing;
- `license` - a license or lease problem;
- `storage` - a volume is offline, read-only, full, or has a catalog error.

## License and Updates

`Settings -> License` displays:

- license status;
- expiration date;
- stream, retention, and playback client user limits;
- fingerprint;
- lease status and expiration date.

`Renew` forces a lease refresh from the license server. The runtime normally
renews the lease automatically on schedule.

`Settings -> Updates` displays:

- the current server version;
- the available version;
- the latest check status;
- update launcher state;
- update service log.

Available actions:

- `Check` - request the current available version;
- `Update` - start a standard full release update through
  `sesame-dvr-update.service`;
- `Update without restart` - apply a compatible update when available for
  the installed version.

Follow the update log. After a service restart, wait for the panel to reconnect
and check the installed version and recording status.

If the server identifier changes, wait for support to confirm the license
rebind and use the panel to restore service. An RTMP module warning links
to recovery instructions. A full update selects or builds a compatible nginx
module before stopping streams. Protected installations and updates also
check archive access through public nginx.

## Archive Storage

Before connecting cameras, [choose a server and disks](https://rosteleset.github.io/SesamePortal/user-manual/en/#sizing)
and [estimate archive capacity](https://rosteleset.github.io/SesamePortal/user-manual/en/#capacity).

For a local archive, we recommend independent HDDs without RAID. Select
`SingleVolume` for one disk. For multiple disks, select `MultiVolume` and add
each HDD as a separate volume. The DVR distributes recordings across volumes
without duplicating them. If a disk fails, recordings on the other disks remain
available.

Select the S3 volume in each stream’s archive settings.
Automatic disk placement excludes S3.
Choose direct recording or buffer video on a local disk before upload.
Back up local indexes and any encryption keys. The bucket alone is insufficient
for recovery. Check uploads in **Monitoring → Storage → S3**.
[Illustrated S3 setup](https://rosteleset.github.io/SesamePortal/user-manual/en/#s3-archive).

To save a single clip to a configured S3 volume, use the
[MP4 export API](sesame-dvr-api.en.md#flussonic-api). The source recordings
can stay on a local disk. Set a separate retention policy for the exported
copies in your object store.

A legacy configuration without a `storage` block automatically operates as
`SingleVolume` with the `default` volume whose root is `dvrRoot`.

Under Settings → Storage → Indexes and Events, choose a directory on the
server-grade NVMe SSD that holds the operating system and SesameDVR. A separate
SSD for metadata is optional. Keep the directory outside all archive volume
roots. This setting applies to new streams and volumes by default. For existing
streams and volumes, start a separate metadata move. Camera recording continues
while indexes move. Video and previews stay on the HDDs.

### Grouping archive segments

To reduce file count, open the stream's archive settings and enable **Group segments
in one file** for a stream that records to disk. Set **Target file duration, min** to
1–60 minutes. The default is 5 minutes. Each completed segment is available
before the file closes. HLS and LL-HLS URLs stay the same. Check live playback
and a new archive interval. [Stream and template examples](https://rosteleset.github.io/SesamePortal/user-manual/en/#archive-packs).

Back up the indexes together with the video. Turning off grouping leaves
existing files in their original format.

### Keeping motion events longer

Enable event retention in the stream's archive settings or its template.
This requires motion events and a licence that supports event retention.
The event retention period extends continuous recording retention. With
`14d` of continuous video and `7d` of extra retention, motion clips can remain
available for up to 21 days. A storage quota can shorten that period.
For ONVIF, keep the event history for at least 21 days in this example.
[Event retention examples](https://rosteleset.github.io/SesamePortal/user-manual/en/#events).

### Checking Recording After Switching Volumes

Before disabling recording on a volume, check that another volume is writable.
The DVR finishes the current segment on the original volume and writes new
segments to the next available volume. Play an archive interval spanning
the switch and check that video is available on both sides of the transition.

The retention period determines when a recording is due for deletion.
Disk space is freed gradually. If free space does not increase, check the
deletion queue and disk load in Monitoring.

### Write Policies

- `single` - new segments are written to the selected primary volume.
- `round_robin` assigns cameras or segments to writable volumes in turn,
  depending on `Scope`.
- `weighted_round_robin` - round-robin with `Weight` taken into account.
- `least_used` - selects the volume with the lower `usedPercent`, then the one
  with more `freeBytes`.

`Scope`:

- `camera` assigns each camera to a volume while the set of writable volumes
  stays the same.
- `camera_segment` rotates each camera's segments across writable volumes
  using a separate cursor per camera.
- `global` uses one cursor for all cameras.

`Fallback`:

- empty - the first writable volume in configuration order;
- `least_used` - selects the least full writable volume.

`Require mountpoint` applies to all volumes. It prevents archive writes to the
system disk if a dedicated disk fails to mount. Enable it when the path under
each volume name matches the `Mount` field on its card. If a disk is mounted
at `/data` and a volume uses an ordinary subdirectory such as `/data/video`,
leave the option off. With the check enabled, the DVR marks that volume
offline and makes it unavailable for reading and writing.

### Volume Fields

- `ID` - the stable volume identifier used in archive URLs such as
  `/dvr/v/<volume_id>/...`.
- `Root` - absolute path to the volume root.
- `Weight` - weight used by `weighted_round_robin`.
- `Max usage %` - usage threshold after which the volume is considered full for
  recording.
- `Min free bytes` - required free-space reserve.
- `Enabled` - the volume is available as an archive source.
- `Writable` - the writer may record new segments on the volume.

### Volume Actions

- **Edit** opens the volume settings.
- **Audit** inspects the catalog without modifying it.
- **Disable** takes the volume offline for reading and writing. To resume,
  click **Enable**, then **Enable writes**.
- **Disable writes** keeps recordings readable. Wait for active writes to
  finish. Retention rules still apply.
- **Rebuild catalog** changes indexes. Back them up first. Video files alone
  cannot restore lost indexes for packed segments.
- **Delete** removes the volume from the configuration and leaves its files on disk.

### Orphan Archives

Open **Settings → Storage → Orphan archives** and click **Calculate size**.
DVR checks local data from removed streams, stale service files and empty
directories belonging to configured cameras. This scan leaves the data intact.

**Delete archives and previews** scans accessible local volumes again. If a
stream was added back under the same name, its archive is excluded from the
removed streams. Cleanup applies to all eligible entries. Before confirming,
check that the camera list is complete and back up any material you need.

## Global Settings

`Settings -> Global config` includes:

- `Interface language` - UI language;
- `DVR root` - archive root for legacy or SingleVolume mode;
- `Ingest producer` — keep the default in the protected edition.
- `Segment duration` - archive segment duration, 4 seconds by default;
- `Live window` - number of live segments in the HLS window;
- `External WHEP base URL` - external base URL used for WHEP `Location` when
  the DVR is behind NAT or a reverse proxy and the public host or port differs
  from the internal address;
- `FFmpeg restart delay ms` - delay before ingest restarts;
- `Camera stop timeout ms` - camera stop timeout;
- `Preview duration`, `Preview check interval ms`, `Preview max concurrency`,
  and `Preview min interval ms`;
- `FFprobe max concurrency`;
- `ONVIF events poll interval default, sec`;
- `Cleanup interval minutes`;
- `Archive stale restart after seconds`;
- `Generate separate MP4 preview files`;
- `Also generate JPG frames`;
- `Metrics auth mode`, `Metrics bearer token`, `Metrics basic username`, and
  `Metrics basic password` - independent authorization for the Prometheus
  `/metrics` endpoint; `disabled` turns the endpoint off;
- `Archive stale restart`.

Change these values carefully because they affect all cameras and runtime load.

## Service Commands

After editing the JSON configuration, run `sudo sesame-dvr-reload`.
The command validates the file and lists changes. A source or codec change
restarts ingest for affected streams. Changing a display name leaves ingest
running. The command reports settings that require a full service restart.

### Systemd

```bash
sudo systemctl status sesame-dvr --no-pager
sudo systemctl restart sesame-dvr
sudo systemctl stop sesame-dvr
sudo systemctl start sesame-dvr
```

Service journal:

```bash
sudo journalctl -u sesame-dvr -n 200 --no-pager
sudo journalctl -u sesame-dvr -f
```

If a separate ONVIF service is enabled:

```bash
sudo systemctl status sesame-dvr-onvif --no-pager
sudo journalctl -u sesame-dvr-onvif -n 200 --no-pager
```

### License

```bash
sudo sesame-dvr-license status
sudo sesame-dvr-license status --json
sudo sesame-dvr-license renew
sudo sesame-dvr-license fingerprint
```

### Update and Repair

```bash
sudo sesame-dvr-update
sudo sesame-dvr-update --preflight-only
sudo sesame-dvr-update --force
sudo sesame-dvr-repair
```

`sesame-dvr-repair` reinstalls the current build. If public access was configured with
`--publish-service`, a regular `sesame-dvr-update` also updates the
installer-managed nginx site and checks a public HLS/DVR segment during its
smoke test.

### Storage Check

```bash
sudo sesame-dvr-storage smoke
sudo sesame-dvr-storage smoke --json
```

### Support Diagnostics

```bash
sudo sesame-dvr-support-diagnostics
```

This command creates a sanitized bundle. The bundle must not include raw
`license.json`, `license-lease.json`, `config.json`, private keys, or archive
data.

## Files and Directories

A typical protected installation uses:

- `/opt/sesame-dvr/current` - current release;
- `/opt/sesame-dvr/releases/<build>` - installed releases;
- `/var/lib/sesame-dvr/config.json` - server configuration;
- `/var/lib/sesame-dvr/sesame-dvr.env` - environment and tokens;
- `/var/lib/sesame-dvr/license.json` - license;
- `/var/dvr/segments` - legacy/default video archive layout;
- `/var/dvr/previews` - preview cache;
- `/var/dvr/onvif-events` - typical ONVIF event directory. If you moved
  events, check the selected metadata directory.
- `/var/dvr/tmp` - installer, update, and debug temporary files;
- `/etc/systemd/system/sesame-dvr.service` - service unit;
- `/etc/nginx/sites-available/sesame-dvr.conf` - nginx site when published.

In MultiVolume mode, archive data can be located under several volume roots.
The URL contains `volume_id`, so after a volume is moved the server can use its
new path once the data is visible to the catalog or audit.

## Security

Recommendations:

- change the default `admin / admin` password immediately;
- treat activation keys and the management token as secrets;
- use HTTPS for public access;
- do not expose `/admin` without a password and token;
- use `authMode=static` or `auth backend` for external playback;
- do not put RTSP passwords in public documents or screenshots;
- restrict SSH access to the server;
- update Sesame DVR and the operating system regularly;
- send only the sanitized support bundle when providing diagnostics.

Pass the playback token for `authMode=static` as follows:

```text
https://dvr.example.com/cam1/live.m3u8?token=<token>
```

## Common Workflows

### Add an RTSP Camera

1. Open `Streams`.
2. Click `New stream`.
3. Set `Name`, `Source`, and `Retention`.
4. Enable `Enabled`.
5. Click `Save`.
6. Click `Enable` or `Start`.
7. Check live playback in the embedded player.
8. After several seconds, check the archive timeline.

### Add ONVIF Events to a Camera

1. Open `ONVIF`.
2. Click `New device` or `Scan RTSP`.
3. Set host, port, path, username, and password.
4. Click `Check`.
5. Click `Check capabilities`.
6. Click `Subscribe` or `Start events`.
7. Confirm that events appear on the device tab and timeline.

If the camera already exists as an RTSP stream, use the shorter workflow: open
the stream in `Streams`, click `ONVIF camera`, wait for automatic discovery or
check the pre-filled form, and then save the device.

### Switch to MultiVolume

1. Connect a new disk and create its root directory.
2. Open `Settings → Storage → Storage volumes` and click Add volume.
3. Enter a name and an absolute path. Save the volume. The DVR assigns its ID.
4. Confirm that the volume is online and writable.
5. Choose `MultiVolume` and a policy such as `round_robin` or `weighted_round_robin`.
6. Select `camera_segment` to distribute each camera's segments across disks,
   or `camera` to assign cameras to disks.
7. Click `Save storage`.
8. Run `Audit` for migrated data. Back up the indexes before any catalog rebuild.
9. Confirm that new segments are written to the expected volumes.

### Remove a Volume from the Write Set

1. Open `Settings → Storage → Storage volumes`.
2. Click `Disable writes` for the volume.
3. Wait for active writes to finish.
4. Confirm that new segments are being written to other writable volumes.
5. Before disconnecting a disk, check whether DVR still uses it for indexes,
   events or S3 buffering. Keep it online while those dependencies remain.
   Disable the volume and unmount the file system before disconnecting it.

### Update the Server

1. Open `Settings -> Updates`.
2. Click `Check`.
3. If a new version is available, click `Update`.
4. Follow the update log.
5. After restart, check the server version, license status, and stream state.

CLI alternative:

```bash
sudo sesame-dvr-update
```

### Collect Diagnostics for Support

```bash
sudo sesame-dvr-support-diagnostics
```

[Inspect the bundle](https://rosteleset.github.io/SesamePortal/user-manual/en/#troubleshooting) before sharing it with support.
Remove passwords, tokens and personal data from logs and process arguments.
Keep the server configuration, license, private keys and footage out of the ticket.

## Troubleshooting

### The Web UI Does Not Open

Check:

```bash
sudo systemctl status sesame-dvr --no-pager
sudo systemctl status nginx --no-pager
sudo nginx -t
curl -sS http://127.0.0.1:3000/api/system/status
```

Also check DNS, the firewall, and open ports `80/443`.

### A Camera Does Not Record an Archive

Check that:

- the stream is enabled and running;
- the RTSP URL is accessible from the server;
- the `Stream log` tab for the selected stream shows no errors;
- the check under `Diagnostics → ffprobe info` succeeds;
- the licensed stream limit is not exceeded;
- the storage volume has free space and is online;
- the journal does not report `archive stale`;
- writing is enabled on the volume.

### Live Works but No Archive Appears

Possible reasons:

- the camera does not send keyframes frequently enough;
- ingest receives the stream, but the writer cannot write to disk;
- the volume is offline, read-only, or full;
- archive root directory permissions are incorrect;
- a catalog or index rebuild is required after files were moved manually.

Actions:

```bash
sudo sesame-dvr-storage smoke
sudo journalctl -u sesame-dvr -n 200 --no-pager
```

Run `Audit` for the affected volume. Review the findings and back up the indexes before any catalog rebuild.

### WebRTC Does Not Work

Check that:

- the browser supports the camera codec;
- the stream card reports WebRTC readiness;
- no license capability errors are present;
- HLS fallback works;
- the proxy is not blocking the required WHEP endpoint.

HEVC browser support may depend on the operating system and browser. In such a
case, HLS may work even when WebRTC does not.

### HLS Reports `The element has no supported sources`

Check that:

- the playlist opens by URL;
- segment URLs from the playlist return `200 OK` rather than `404`;
- the nginx `/dvr/` alias points to the current archive root;
- `/dvr/v/<volume_id>/...` is available for MultiVolume data;
- segment files actually exist on the volume;
- the catalog was rebuilt after data was moved.

### ONVIF Does Not Work

Check:

- the correct ONVIF host and port;
- `/onvif/device_service` or the vendor-specific path;
- camera username and password;
- camera reachability from the server;
- the capability check;
- whether the camera supports PullPoint events.

Some cameras return an inaccessible address in ONVIF XAddr. In this case, the
server should use the device's actual host and port if that fallback is
supported by the installed version.

### License Is Invalid or the Lease Does Not Renew

Check:

```bash
sudo sesame-dvr-license status
sudo sesame-dvr-license renew
sudo journalctl -u sesame-dvr -n 200 --no-pager | grep -i license
```

Also verify outbound HTTPS access to:

```text
https://license.sesameware.com
https://license-2.sesameware.com
```

### An Update Failed

Check the UI log or run:

```bash
sudo systemctl status sesame-dvr-update --no-pager
sudo journalctl -u sesame-dvr-update -n 300 --no-pager
```

To validate an update without switching versions:

```bash
sudo sesame-dvr-update --preflight-only
```

To reinstall the current build:

```bash
sudo sesame-dvr-repair
```

### A Disk Is Full

Check free space in **Monitoring → Storage → Disks**. Compare these readings
with the thresholds in **Settings → Storage → Storage volumes**. When a disk
reaches its limit, the DVR excludes it from new recordings. Make sure other
volumes can accept recordings.

Check camera retention settings, automatic cleanup and the deletion queue.
For S3 streams, [inspect the local buffer](https://rosteleset.github.io/SesamePortal/user-manual/en/#s3-archive).
After freeing space, play a recent recording to confirm recovery.

## HTTP Endpoints for Integrations

The [HTTP API guide](sesame-dvr-api.en.md) covers integration
requests, authentication, parameters and errors.

Primary playback endpoints:

```text
GET /<camera>/embed.html
GET /<camera>/live.m3u8
GET /<camera>/dvr.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z
GET /<camera>/dvr.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z&sliding=1
GET /<camera>/motion_dvr.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z
GET /<camera>/motion_dvr_map.json?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z
GET /<camera>/timelapse.m3u8
GET /<camera>/timelapse.m3u8?start=2026-06-01T08:00:00Z&end=2026-06-01T08:10:00Z
GET /<camera>/recording_status.json
GET /<camera>/timeline_ranges.json
GET /<camera>/motion_events.json
GET /<camera>/preview.mp4
GET /<camera>/preview.jpg
GET /<camera>/archive-<from_unix>-<duration_seconds>.mp4
POST /<camera>/whep/
DELETE /<camera>/whep/<session_id>
```

`/<camera>/motion_events.json` accepts `from` and `to` as Unix seconds and
returns only the requested motion-event interval. For ongoing motion, the event
end time `to` and `duration` may change between requests. On initial load, the embedded
player shows a 12-hour window around the live point and loads events only for
the visible timeline range, avoiding a full scan of ONVIF history.

`/<camera>/recording_status.json` returns Flussonic-compatible archive ranges.
The `from` and `duration` fields in every range are integer Unix seconds. For a
stream where `Write archive` is disabled, the endpoint returns an empty range
list and `archiveEnabled=false`.

`/<camera>/timeline_ranges.json` is used by the embedded player for the archive
timeline. It accepts `from` and `to` in Unix seconds and `bucket` in seconds,
returns only the requested range window, and can aggregate adjacent ranges at a
large scale. For live-only streams, it returns an empty range list and
`archiveEnabled=false`. External integrations should continue to use
`recording_status.json`.

Use ISO 8601 dates and times with a time zone for `start` and `end`.
The examples above cover June 1, 2026 from 08:00 to 08:10 UTC.
By default, `/<camera>/dvr.m3u8` returns a finite VOD playlist. For a growing
playlist, pass `sliding=1` or use `archive_playlist=sliding` in the embedded player.

The `/<camera>/motion_dvr.m3u8` playlist includes a little footage before
and after motion. Nearby events may play as one clip including a short pause.
In `/<camera>/motion_dvr_map.json`, `windows` lists the selected intervals
and `segments` maps playback positions to the recording times of available
footage. For the event times themselves, use `motion_events.json`.

When timelapse recording is enabled, `/<camera>/timelapse.m3u8` returns an HLS
VOD playlist for the entire available period. Use `start` and `end` to limit
the playlist by recording time. Timelapse has its own retention setting.

For the administrative `GET /api/onvif/devices/:id/events` API, `page` and
`pageSize` or `before` and `after` load the event list in chunks.
`timelineFrom` and `timelineTo` select a separate `timelineEvents` window,
`timelineCarry=true` includes the final event before the window to restore
state, and `events=false` disables the list page for lightweight timeline-only
requests.

Use segment URLs exactly as supplied in HLS playlists, including query
parameters. See [segment authorization](sesame-dvr-api.en.md#hls-segment-access).

For administration, use the DVR management token and start with the
[stream list](sesame-dvr-api.en.md#first-request). The reference also covers
[templates](sesame-dvr-api.en.md#templates), [ONVIF and PTZ](sesame-dvr-api.en.md#onvif-and-ptz),
[storage](sesame-dvr-api.en.md#storage) and [monitoring](sesame-dvr-api.en.md#monitoring).

The Flussonic-compatible `/streamer/api/v3/streams` layer uses the same
management token. Accepted authorization headers are
`Authorization: Bearer <token>`, `Authorization: <token>`, and
`X-Management-Token: <token>`. `PUT /streamer/api/v3/streams/<name>` accepts a
Flussonic request body in which `inputs[0].url` becomes `source`, `disabled`
becomes the inverse of `enabled`, `dvr.expiration` in seconds becomes
`retentionDays`. The `on_play.url` field sets `authBackendUrl` and
`authMode=authBackend` for this stream only. The `protocols` object controls
seven outputs. `PUT` with `disabled=true` stops the stream and keeps its
settings. `DELETE /streamer/api/v3/streams/<name>` stops the stream and
removes its configuration. Both operations preserve the archive.

`stats.bytes_in` reports incoming traffic in bytes. The value becomes `0` if the stream is stopped or no input packets
arrived during the last 30 seconds. The filter
`stats.alive=false&stats.running=true&stats.bytes_in=0` therefore finds running
streams without current camera input traffic. The cumulative counter for the
current process is available as `stats.bytes_in_total`.

For playback with `authMode=static`, add the query token:

```text
?token=<playback-token>
```

Production integrations should use documented UI and API flows and preserve
camera URL, `volume_id`, and management token compatibility.
